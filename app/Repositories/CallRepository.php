<?php

namespace App\Repositories;

use App\Models\Call;
use App\Models\CallLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CallRepository
{
    public const UNSUCCESSFUL = [
        'failed',
        'busy',
        'no-answer',
        'canceled',
    ];

    public function paginate(array $filters): LengthAwarePaginator
    {
        return $this->filteredQuery($filters)
            ->paginate($filters['per_page'] ?? 20);
    }

    public function ownedBy(User $user): \Closure
    {
        return function (Builder $query) use ($user) {
            $query->where('agent_id', $user->id);
        };
    }

    public function paginateForEmployee(
        User $user,
        array $filters
    ): LengthAwarePaginator {
        return $this->filteredQuery($filters)
            ->where('agent_id', $user->id)
            ->paginate($filters['per_page'] ?? 20);
    }

    public function paginateFailedForEmployee(
        User $user
    ): LengthAwarePaginator {
        return $this->filteredQuery(['status' => 'failed'])
            ->where('agent_id', $user->id)
            ->paginate(20);
    }

    public function findForEmployee(User $user, Call $call): ?Call
    {
        return Call::query()
            ->with([
                'agent',
                'latestLog',
                'logs' => fn($query) => $query->orderBy('id'),
            ])
            ->whereKey($call->getKey())
            ->where('agent_id', $user->id)
            ->first();
    }

    private function filteredQuery(array $filters): Builder
    {
        $query = Call::query()
            ->with([
                'agent',
                'latestLog',
                'logs' => fn($logQuery) => $logQuery->orderBy('id'),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        /*
         * Status filter
         * Status is stored in call_logs.
         */
        $status = $filters['status'] ?? null;

        if ($status === 'failed') {
            $query->whereHas('latestLog', function (Builder $logQuery) {
                $logQuery->whereIn('status', self::UNSUCCESSFUL);
            });
        } elseif (! empty($status)) {
            $query->whereHas('latestLog', function (Builder $logQuery) use ($status) {
                $logQuery->where('status', $status);
            });
        }

        /*
         * Direction filter
         */
        if (! empty($filters['direction'])) {
            $direction = $filters['direction'];

            $query->whereHas('latestLog', function (Builder $logQuery) use ($direction) {
                $logQuery->where('direction', $direction);
            });
        }

        /*
         * Disposition filter
         */
        if (! empty($filters['disposition'])) {
            $disposition = $filters['disposition'];

            $query->whereHas('latestLog', function (Builder $logQuery) use ($disposition) {
                if ($disposition === 'pending') {
                    $logQuery->where('status', 'completed')
                        ->whereNull('disposition');
                } else {
                    $logQuery->where('disposition', $disposition);
                }
            });
        }

        /*
         * Date filter
         * User selects an IST calendar date.
         * Convert the date range to UTC for database comparison.
         */
        if (! empty($filters['date'])) {
            $start = Carbon::parse(
                $filters['date'],
                'Asia/Kolkata'
            )->startOfDay()->utc();

            $end = $start->copy()->addDay();

            $query->whereHas('latestLog', function (Builder $logQuery) use ($start, $end) {
                $logQuery->whereNotNull('started_at')
                    ->where('started_at', '>=', $start)
                    ->where('started_at', '<', $end);
            });
        }

        /*
         * Search
         * customer_number belongs to calls.
         * call_sid belongs to call_logs.
         */
        if (! empty($filters['search'])) {
            $search = $filters['search'];

            $query->where(function (Builder $builder) use ($search) {
                $builder->where('customer_number', 'like', "%{$search}%")
                    ->orWhereHas('logs', function (Builder $logQuery) use ($search) {
                        $logQuery->where('call_sid', 'like', "%{$search}%");
                    });
            });
        }

        return $query;
    }

    public function paginateFailed(): LengthAwarePaginator
    {
        return $this->paginate([
            'status' => 'failed',
        ]);
    }

    /*
     * Find an existing parent call using its child log SID.
     */
    private function findByCallSid(string $callSid): ?Call
    {
        return Call::query()
            ->whereHas('logs', function (Builder $query) use ($callSid) {
                $query->where('call_sid', $callSid);
            })
            ->with('latestLog')
            ->first();
    }

    public function syncFromExotel(array $payloads): int
    {
        $synced = 0;

        foreach ($payloads as $payload) {
            if (! is_array($payload)) {
                throw new \UnexpectedValueException(
                    'Exotel returned a call record with an invalid shape.'
                );
            }

            $callSid = $this->callSid($payload);

            if ($callSid === null) {
                throw new \UnexpectedValueException(
                    'Exotel returned a call record without a call SID.'
                );
            }

            $call = $this->findFromWebhook($payload) ?? $this->createFromWebhook($payload);

            $this->updateFromExotel(
                $call,
                $payload,
                keepExistingDuration: true
            );

            $synced++;
        }

        return $synced;
    }

    public function createOutgoing(int $agentId, array $data): Call
    {
        return DB::transaction(function () use ($agentId, $data) {
            $call = Call::create([
                'agent_id' => $agentId,
                'agent_number' => $data['agent_number'],
                'customer_number' => $data['customer_number'],
            ]);

            $call->logs()->create([
                'event_type' => 'call_initiated',
                'source' => 'system',
                'direction' => 'outbound',
                'status' => 'queued',
                'new_status' => 'queued',
                'description' => 'Outgoing call initiated.',
                'payload' => [
                    'agent_id' => $agentId,
                    'agent_number' => $data['agent_number'],
                    'customer_number' => $data['customer_number'],
                    'customer_name' => $data['customer_name'] ?? null,
                ],
            ]);

            return $call->load(['agent', 'latestLog']);
        });
    }

    /*
     * Update parent fields and append a child log for log fields.
     */

    public function update(Call $call, array $data): Call
    {
        return DB::transaction(function () use ($call, $data) {

            // Update parent calls table
            $parentData = [];

            if (array_key_exists('customer_number', $data)) {
                $parentData['customer_number'] = $data['customer_number'];
            }

            if (array_key_exists('agent_id', $data)) {
                $parentData['agent_id'] = $data['agent_id'];
            }

            if (!empty($parentData)) {
                $call->update($parentData);
            }

            // Map request fields to existing call_logs columns
            $logData = [];

            if (array_key_exists('disposition', $data)) {
                $logData['disposition'] = $data['disposition'];
            }

            if (array_key_exists('disposition_reason', $data)) {
                $logData['disposition_reason'] = $data['disposition_reason'];
            }

            // notes maps to the existing description column
            if (array_key_exists('notes', $data)) {
                $logData['description'] = $data['notes'];
            }

            if (array_key_exists('query_status', $data)) {
                $logData['query_status'] = $data['query_status'];
            }

            // Update the existing latest log instead of creating a new row
            if (!empty($logData)) {

                $latestLog = $call->logs()
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if ($latestLog) {
                    $latestLog->update($logData);
                }
            }

            return $call->fresh([
                'agent',
                'latestLog',
                'logs' => fn($query) => $query->orderBy('id'),
            ]);
        });
    }

    public function updateDisposition(Call $call, array $data): Call
    {
        return DB::transaction(function () use ($call, $data) {
            $latest = $call->latestLog;

            $call->logs()->create([
                'event_type' => 'disposition_updated',
                'source' => 'employee',
                'old_status' => $latest?->status,
                'new_status' => $latest?->status,
                'status' => $latest?->status,
                'direction' => $latest?->direction,
                'disposition' => $data['disposition'] ?? null,
                'disposition_reason' => $data['disposition_reason'] ?? null,
                'disposition_at' => now(),
                'description' => $data['description'] ?? null,
                'payload' => $data,
            ]);

            return $call->fresh(['agent', 'latestLog']);
        });
    }

    public function findFromWebhook(array $payload): ?Call
    {
        $callSid = $this->callSid($payload);

        if ($callSid !== null && ($call = $this->findByCallSid($callSid))) {
            return $call;
        }

        $customCallId = $this->customCallId($payload);
        if ($customCallId === null) {
            return null;
        }

        $call = Call::query()->with('latestLog')->find($customCallId);

        // a parent that already belongs to a different Exotel call is not a match
        if (
            $call && $callSid !== null &&
            $call->logs()->whereNotNull('call_sid')->where('call_sid', '!=', $callSid)->exists()
        ) {
            return null;
        }

        return $call;
    }

    public function createFromWebhook(array $payload): Call
    {
        $direction = $this->direction($payload);

        $from = $this->firstValue($payload, [
            'From',
            'CallFrom',
            'Caller',
        ]);

        $to = $this->firstValue($payload, [
            'To',
            'CallTo',
            'DialledTo',
        ]);

        $customerNumber = $direction === 'outbound'
            ? ($to ?: 'unknown')
            : ($from ?: 'unknown');

        $agentNumber = $this->agentNumber($payload, $direction);

        $agentId = $agentNumber
            ? $this->findAgentIdByPhone($agentNumber)
            : null;

        return Call::create([
            'agent_id' => $agentId,
            'agent_number' => $agentNumber,
            'customer_number' => $customerNumber,
        ]);
    }

    public function updateFromExotel(
        Call $call,
        array $payload,
        bool $keepExistingDuration = false
    ): Call {
        return DB::transaction(function () use (
            $call,
            $payload,
            $keepExistingDuration
        ) {
            $callSid = $this->callSid($payload);

            // Use the latest log for this particular Exotel call SID.
            // Do not accidentally use another call's details from the same parent.
            $latest = $callSid
                ? $call->logs()
                ->where('call_sid', $callSid)
                ->latest('id')
                ->first()
                : $call->latestLog;

            $direction = $this->hasDirection($payload)
                ? $this->direction($payload)
                : ($latest?->direction ?? 'inbound');

            $from = $this->firstValue($payload, [
                'From',
                'CallFrom',
                'Caller',
            ]);

            $to = $this->firstValue($payload, [
                'To',
                'CallTo',
                'DialledTo',
            ]);

            $customerNumber = $direction === 'outbound'
                ? $to
                : $from;

            $agentNumber = $this->agentNumber($payload, $direction);

            // Resolve the employee using their registered phone number.
            $agentId = $agentNumber
                ? $this->findAgentIdByPhone($agentNumber)
                : null;

            $parentData = [];

            if ($customerNumber && $customerNumber !== 'unknown') {
                $parentData['customer_number'] = $customerNumber;
            }

            if ($agentNumber) {
                $parentData['agent_number'] = $agentNumber;
            }

            if ($agentId) {
                $parentData['agent_id'] = $agentId;
            }

            if (! empty($parentData)) {
                $call->update($parentData);
            }

            $status = $this->status($payload) ?? $latest?->status;

            $duration = $this->duration($payload);

            if (
                $keepExistingDuration &&
                $latest?->duration !== null &&
                ! isset($payload['ConversationDuration'])
            ) {
                $duration = $latest->duration;
            }

            $eventType = $payload['EventType'] ?? 'call_status';

            $logData = [
                'event_type' => $eventType,
                'new_status' => $status,
                'status' => $status,
                'source' => 'exotel',
                'direction' => $direction,
                'duration' => $duration ?? $latest?->duration,
                'conversation_duration' => $this->conversationDuration($payload)
                    ?? $latest?->conversation_duration,
                'disconnected_by' => data_get($payload, 'Details.DisconnectedBy')
                    ?? ($payload['DisconnectedBy'] ?? $latest?->disconnected_by),
                'recording_url' => $this->recordingUrl($payload)
                    ?? $latest?->recording_url,
                'started_at' => $this->time($payload, [
                    'StartTime',
                    'StartTimeUTC',
                    'DateCreated',
                ]) ?? $latest?->started_at,
                'ended_at' => $this->time($payload, [
                    'EndTime',
                    'EndTimeUTC',
                ]) ?? $latest?->ended_at,
                'payload' => $payload,
                'description' => 'Call status updated from Exotel.',
            ];

            if ($callSid) {
                /*
             * Idempotency:
             * The same SID + event type + status should update the
             * existing log, not insert another duplicate.
             *
             * A different status or event type remains a separate
             * history entry.
             */
                $existingLog = $call->logs()
                    ->where('call_sid', $callSid)
                    ->where('event_type', $eventType)
                    ->where('status', $status)
                    ->latest('id')
                    ->first();

                if ($existingLog) {
                    $existingLog->update($logData);
                } else {
                    $call->logs()->create(array_merge($logData, [
                        'call_sid' => $callSid,
                        'old_status' => $latest?->status,
                    ]));
                }
            } else {
                // No SID: do not attempt to match an unrelated call log.
                $call->logs()->create(array_merge($logData, [
                    'call_sid' => null,
                    'old_status' => $latest?->status,
                ]));
            }

            return $call->fresh(['agent', 'latestLog']);
        });
    }

    public function stats(): array
    {
        $live = [
            'queued',
            'ringing',
            'in-progress',
        ];

        return [
            'total' => Call::query()->count(),

            'inbound' => Call::query()
                ->whereHas('latestLog', function (Builder $query) {
                    $query->where('direction', 'inbound');
                })
                ->count(),

            'active' => Call::query()
                ->whereHas('latestLog', function (Builder $query) use ($live) {
                    $query->whereIn('status', $live)
                        ->whereNull('ended_at')
                        ->where('updated_at', '>=', now()->subHours(2));
                })
                ->count(),

            'failed' => Call::query()
                ->whereHas('latestLog', function (Builder $query) {
                    $query->whereIn('status', self::UNSUCCESSFUL);
                })
                ->count(),
        ];
    }

    private function callSid(array $payload): ?string
    {
        $sid = $this->firstValue($payload, [
            'CallSid',
            'Sid',
            'CallSidExternal',
        ]);

        return $sid !== null && $sid !== ''
            ? (string) $sid
            : null;
    }

    private function customCallId(array $payload): ?int
    {
        $value = $payload['CustomField']
            ?? $payload['custom_field']
            ?? null;

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            if (json_last_error() === JSON_ERROR_NONE) {
                $value = is_array($decoded)
                    ? ($decoded['call_id'] ?? $decoded['id'] ?? null)
                    : $decoded;
            }
        }

        return is_numeric($value)
            ? (int) $value
            : null;
    }

    private function hasDirection(array $payload): bool
    {
        return $this->firstValue($payload, [
            'Direction',
            'CallDirection',
        ]) !== null;
    }

    private function direction(array $payload): string
    {
        $value = strtolower((string) (
            $this->firstValue($payload, [
                'Direction',
                'CallDirection',
            ]) ?? ''
        ));

        if (
            str_contains($value, 'outbound') ||
            str_contains($value, 'dial')
        ) {
            return 'outbound';
        }

        return 'inbound';
    }

    private function normalizeStatus(?string $status): ?string
    {
        if ($status === null) {
            return null;
        }

        $status = strtolower(trim(str_replace(
            ['_', ' '],
            '-',
            $status
        )));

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

        return $this->normalizeStatus(
            $payload['Status'] ?? $payload['CallStatus'] ?? null
        );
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
            return ($parts[0] * 3600)
                + ($parts[1] * 60)
                + $parts[2];
        }

        if (count($parts) === 2) {
            return ($parts[0] * 60) + $parts[1];
        }

        return null;
    }

    private function conversationDuration(array $payload): ?int
    {
        $value = $payload['ConversationDuration']
            ?? data_get($payload, 'Details.ConversationDuration');

        return is_numeric($value)
            ? max(0, (int) $value)
            : null;
    }

    private function recordingUrl(array $payload): ?string
    {
        $url = $this->firstValue($payload, [
            'RecordingUrl',
            'RecordUrl',
            'RecordingURL',
        ]);

        return $url !== null && $url !== ''
            ? (string) $url
            : null;
    }

    private function time(array $payload, array $keys): ?string
    {
        $value = $this->firstValue($payload, $keys);

        if (! $value) {
            return null;
        }

        return Carbon::parse($value, 'Asia/Kolkata')
            ->utc()
            ->toDateTimeString();
    }

    private function firstValue(array $payload, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (
                array_key_exists($key, $payload) &&
                $payload[$key] !== null &&
                $payload[$key] !== ''
            ) {
                return $payload[$key];
            }
        }

        return null;
    }

    private function agentNumber(
        array $payload,
        string $direction
    ): ?string {
        // Prefer an explicitly supplied agent number.
        $agentNumber = $this->firstValue($payload, [
            'agent_number',
            'AgentNumber',
        ]);

        if ($agentNumber !== null) {
            return (string) $agentNumber;
        }

        if ($direction === 'outbound') {
            return $this->firstValue($payload, [
                'From',
                'CallFrom',
                'Caller',
            ]);
        }

        return $this->firstValue($payload, [
            'To',
            'CallTo',
            'DialledTo',
        ]);
    }

    private function findAgentIdByPhone(string $phone): ?int
    {
        $normalizedPhone = $this->normalizePhone($phone);

        if ($normalizedPhone === '') {
            return null;
        }

        return User::query()
            ->whereNotNull('phone')
            ->get(['id', 'phone'])
            ->first(function (User $user) use ($normalizedPhone) {
                return $this->normalizePhone($user->phone) === $normalizedPhone;
            })
            ?->id;
    }

    private function normalizePhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        // Compare the last 10 digits to handle country codes such as +91.
        return strlen($digits) > 10
            ? substr($digits, -10)
            : $digits;
    }

    private function carry(?CallLog $latest): array
    {
        return [
            'call_sid' => $latest?->call_sid,
            'status' => $latest?->status,
            'direction' => $latest?->direction,
            'duration' => $latest?->duration,
            'conversation_duration' => $latest?->conversation_duration,
            'disconnected_by' => $latest?->disconnected_by,
            'recording_url' => $latest?->recording_url,
            'disposition' => $latest?->disposition,
            'disposition_reason' => $latest?->disposition_reason,
            'disposition_at' => $latest?->disposition_at,
            'started_at' => $latest?->started_at,
            'ended_at' => $latest?->ended_at,
        ];
    }
}
