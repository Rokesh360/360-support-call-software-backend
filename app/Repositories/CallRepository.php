<?php

namespace App\Repositories;

use App\Models\Call;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class CallRepository
{
    public const UNSUCCESSFUL = ['failed', 'busy', 'no-answer', 'canceled'];

    public function paginate(array $filters): LengthAwarePaginator
    {
        return $this->filteredQuery($filters)->paginate($filters['per_page'] ?? 20);
    }

    public function ownedBy(User $user): \Closure
    {
        $tail = substr(preg_replace('/\D/', '', (string) $user->phone), -10);

        return function (Builder $query) use ($user, $tail) {
            $query->where(function ($q) use ($user, $tail) {
                $q->where('agent_id', $user->id);
                if ($tail !== '') {
                    $q->orWhere('agent_number', 'like', "%{$tail}");
                }
            });
        };
    }

    public function paginateForEmployee(User $user, array $filters): LengthAwarePaginator
    {
        return $this->paginate($filters, $this->ownedBy($user));
    }

    public function paginateFailedForEmployee(User $user): LengthAwarePaginator
    {
        return $this->paginate(['status' => 'failed'], $this->ownedBy($user));
    }

    public function findForEmployee(User $user, Call $call): ?Call
    {
        return Call::query()
            ->whereKey($call->getKey())
            ->tap($this->ownedBy($user))
            ->first();
    }

    private function employeeQuery(User $employee, array $filters): Builder
    {
        $query = $this->filteredQuery($filters);

        return $query->where(function (Builder $builder) use ($employee) {
            $builder->where('agent_id', $employee->id);
            if ($employee->phone) {
                $builder->orWhere('agent_number', $employee->phone);
            }
        });
    }

    private function filteredQuery(array $filters): Builder
    {
        $query = Call::query()
            ->orderByRaw('COALESCE(started_at, created_at) DESC')
            ->orderByDesc('id');

        $status = $filters['status'] ?? null;
        if ($status === 'failed') {
            $query->whereIn('status', self::UNSUCCESSFUL);
        } elseif (! empty($status)) {
            $query->where('status', $status);
        }

        if (! empty($filters['query_status'])) {
            $query->where('query_status', $filters['query_status']);
        }

        if (! empty($filters['direction'])) {
            $query->where('direction', $filters['direction']);
        }

        if (! empty($filters['disposition'])) {
            if ($filters['disposition'] === 'pending') {
                $query->where('status', 'completed')->whereNull('disposition');
            } else {
                $query->where('disposition', $filters['disposition']);
            }
        }

        if (! empty($filters['date'])) {
            // the date is an IST calendar day; timestamps are stored in UTC
            $start = \Carbon\Carbon::parse($filters['date'], 'Asia/Kolkata')->startOfDay()->utc();
            $end   = $start->copy()->addDay();
            $query->whereRaw('COALESCE(started_at, created_at) >= ? AND COALESCE(started_at, created_at) < ?', [$start, $end]);
        }

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(fn($builder) => $builder
                ->where('customer_number', 'like', "%{$search}%")
                ->orWhere('customer_name', 'like', "%{$search}%")
                ->orWhere('agent_number', 'like', "%{$search}%")
                ->orWhere('call_sid', 'like', "%{$search}%"));
        }

        return $query;
    }

    public function paginateFailed(): LengthAwarePaginator
    {
        return $this->paginate(['status' => 'failed']);
    }

    public function syncFromExotel(array $payloads): int
    {
        $synced = 0;

        foreach ($payloads as $payload) {
            if (! is_array($payload)) {
                throw new \UnexpectedValueException('Exotel returned a call record with an invalid shape.');
            }

            $callSid = $this->callSid($payload);
            if ($callSid === null) {
                throw new \UnexpectedValueException('Exotel returned a call record without a call SID.');
            }

            $call = Call::query()->firstOrNew(['call_sid' => $callSid]);
            if (! $call->exists) {
                $call->fill([
                    'direction' => $this->direction($payload),
                    'customer_number' => 'unknown',
                    'status' => 'queued',
                ]);
            }

            $saved = $this->updateFromExotel($call, $payload, keepExistingDuration: true);
            if ($saved->exists) {
                $synced++;
            }
        }

        return $synced;
    }

    public function createOutgoing(int $agentId, array $data): Call
    {
        return Call::create([
            'agent_id' => $agentId,
            'direction' => 'outbound',
            'agent_number' => $data['agent_number'],
            'customer_number' => $data['customer_number'],
            'customer_name' => $data['customer_name'] ?? null,
            'status' => 'queued',
        ]);
    }

    public function update(Call $call, array $data): Call
    {
        $call->update($data);

        return $call->refresh();
    }

    public function findFromWebhook(array $payload): ?Call
    {
        $customCallId = $this->customCallId($payload);
        $callSid = $this->callSid($payload);
        $query = Call::query();

        if ($callSid === null && $customCallId === null) {
            return null;
        }

        return $query->where(function ($builder) use ($callSid, $customCallId) {
            if ($callSid !== null) {
                $builder->where('call_sid', $callSid);
            }
            if ($customCallId !== null) {
                $builder->when(
                    $callSid !== null,
                    fn($nested) => $nested->orWhere('id', $customCallId),
                    fn($nested) => $nested->where('id', $customCallId)
                );
            }
        })->first();
    }

    private function time(array $payload, array $keys): ?string
    {
        $v = $this->firstValue($payload, $keys);

        return $v ? Carbon::parse($v, 'Asia/Kolkata')->utc()->toDateTimeString() : null;
    }

    public function createFromWebhook(array $payload): Call
    {
        $direction = $this->direction($payload);
        $from = $payload['From'] ?? $payload['CallFrom'] ?? $payload['Caller'] ?? null;
        $to = $payload['To'] ?? $payload['CallTo'] ?? $payload['DialledTo'] ?? null;

        return Call::create([
            'call_sid' => $this->callSid($payload),
            'direction' => $direction,
            'customer_number' => $direction === 'outbound' ? ($to ?: 'unknown') : ($from ?: 'unknown'),
            'agent_number' => $direction === 'outbound' ? ($from ?: null) : ($to ?: null),
            'status' => $this->status($payload) ?? 'queued',
            'duration' => $this->duration($payload),
            'recording_url' => $this->recordingUrl($payload),
            'started_at' => $this->firstValue($payload, ['StartTime', 'StartTimeUTC', 'DateCreated']) ?: null,
            'ended_at' => $this->firstValue($payload, ['EndTime', 'EndTimeUTC']) ?: null,
            'raw_payload' => $payload,
        ]);
    }

    public function updateFromExotel(Call $call, array $payload, bool $keepExistingDuration = false): Call
    {
        $direction = $this->hasDirection($payload) ? $this->direction($payload) : $call->direction;
        $from = $this->firstValue($payload, ['From', 'CallFrom', 'Caller']);
        $to = $this->firstValue($payload, ['To', 'CallTo', 'DialledTo']);

        $call->fill(array_filter([
            'call_sid' => $this->callSid($payload) ?? $call->call_sid,
            'direction' => $this->hasDirection($payload) ? $direction : null,
            'agent_number' => $direction === 'outbound' ? ($from ?: null) : ($to ?: null),
            'customer_number' => $direction === 'outbound' ? ($to ?: null) : ($from ?: null),
            'status' => $this->status($payload),
            'duration' => ($keepExistingDuration && $call->duration !== null && ! isset($payload['ConversationDuration']))
                ? null
                : $this->duration($payload),
            'conversation_duration' => $this->conversationDuration($payload),
            'disconnected_by' => data_get($payload, 'Details.DisconnectedBy') ?: ($payload['DisconnectedBy'] ?? null),
            'recording_url' => $this->recordingUrl($payload),
            'started_at' => $this->firstValue($payload, ['StartTime', 'StartTimeUTC', 'DateCreated']) ?: null,
            'ended_at' => $this->firstValue($payload, ['EndTime', 'EndTimeUTC']) ?: null,
            'raw_payload' => $payload,
        ], fn($value) => $value !== null));

        $call->save();

        return $call->refresh();
    }

    public function stats(): array
    {
        $live = ['queued', 'ringing', 'in-progress'];

        return [
            'total' => Call::count(),
            'inbound' => Call::where('direction', 'inbound')->count(),
            // ignore rows stuck in a live status because a terminal webhook was missed
            'active' => Call::whereIn('status', $live)
                ->whereNull('ended_at')
                ->where('updated_at', '>=', now()->subHours(2))
                ->count(),
            'failed' => Call::whereIn('status', ['failed', 'busy', 'no-answer', 'canceled'])->count(),
        ];
    }

    private function callSid(array $payload): ?string
    {
        $sid = $this->firstValue($payload, ['CallSid', 'Sid', 'CallSidExternal']);

        return $sid !== null && $sid !== '' ? (string) $sid : null;
    }

    private function customCallId(array $payload): ?int
    {
        $value = $payload['CustomField'] ?? $payload['custom_field'] ?? null;

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $value = $decoded['call_id'] ?? $decoded['id'] ?? null;
            }
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    private function hasDirection(array $payload): bool
    {
        return $this->firstValue($payload, ['Direction', 'CallDirection']) !== null;
    }

    private function conversationDuration(array $payload): ?int
    {
        $value = $payload['ConversationDuration'] ?? data_get($payload, 'Details.ConversationDuration');

        return is_numeric($value) ? max(0, (int) $value) : null;
    }

    private function direction(array $payload): string
    {
        $value = strtolower((string) ($this->firstValue($payload, ['Direction', 'CallDirection']) ?? ''));

        if (str_contains($value, 'outbound') || str_contains($value, 'dial')) {
            return 'outbound';
        }

        return 'inbound';
    }

    private function normalizeStatus(?string $status): ?string
    {
        if ($status === null) {
            return null;
        }

        $status = strtolower(trim(str_replace(['_', ' '], '-', $status)));

        return match ($status) {
            'queued', 'initiated', 'pending', 'processing' => 'queued',
            'ringing', 'ring' => 'ringing',
            'in-progress', 'inprogress', 'answered', 'active', 'connected' => 'in-progress',
            'completed', 'complete', 'success', 'successful' => 'completed',
            'busy', 'congestion', 'user-busy' => 'busy',
            'no-answer', 'noanswer', 'not-answered', 'notanswered', 'unanswered', 'missed' => 'no-answer',
            'failed', 'failure', 'error', 'incomplete' => 'failed',
            'canceled', 'cancelled', 'cancellation' => 'canceled',
            default => $status ?: null,
        };
    }

    private function status(array $payload): ?string
    {
        $eventType = strtolower((string) ($payload['EventType'] ?? ''));
        if ($eventType === 'answered') {
            return 'in-progress';
        }

        return $this->normalizeStatus($payload['Status'] ?? $payload['CallStatus'] ?? null);
    }

    private function duration(array $payload): ?int
    {
        $value = $this->firstValue($payload, [
            'Duration',
            'CallDuration',
            'BillDuration',
        ]);

        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return max(0, (int) $value);
        }

        $parts = array_map('intval', explode(':', (string) $value));
        if (count($parts) === 3) {
            return ($parts[0] * 3600) + ($parts[1] * 60) + $parts[2];
        }
        if (count($parts) === 2) {
            return ($parts[0] * 60) + $parts[1];
        }

        return null;
    }

    private function recordingUrl(array $payload): ?string
    {
        $url = $this->firstValue($payload, ['RecordingUrl', 'RecordUrl', 'RecordingURL']);

        return $url !== null && $url !== '' ? (string) $url : null;
    }

    private function firstValue(array $payload, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload) && $payload[$key] !== null && $payload[$key] !== '') {
                return $payload[$key];
            }
        }

        return null;
    }
}
