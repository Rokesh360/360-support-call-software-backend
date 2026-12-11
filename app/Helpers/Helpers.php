<?php

namespace App\Helpers;

use App\Models\Call;
use App\Models\CallLog;
use App\Models\Contact;
use App\Models\User;
use App\Repositories\CallRepository;
use App\Repositories\ContactRepository;
use App\Services\ExotelService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class Helpers
{
    public const UNSUCCESSFUL_STATUSES = [
        'failed',
        'busy',
        'no-answer',
        'canceled',
    ];

    public static function refreshExotelCalls(
        ExotelService $exotel,
        CallRepository $calls
    ): array {
        if (! Cache::add('exotel:calls-synced', true, now()->addSeconds(10))) {
            return [
                'reported_total' => null,
                'fetched' => 0,
                'synced' => 0,
                'sync_status' => 'skipped',
                'error' => null,
                'skipped' => true,
            ];
        }

        try {
            $callList = $exotel->getCallList();
            $synced = $calls->syncFromExotel($callList['calls'] ?? []);
            self::enrichCallDetails($exotel, $calls);

            return [
                'reported_total' => $callList['metadata']['Total'] ?? null,
                'fetched' => count($callList['calls'] ?? []),
                'synced' => $synced,
                'sync_status' => 'completed',
                'error' => null,
            ];
        } catch (Throwable $exception) {
            Cache::forget('exotel:calls-synced');

            Log::error('Could not fetch calls from Exotel', [
                'error' => $exception->getMessage(),
            ]);

            return [
                'reported_total' => null,
                'fetched' => 0,
                'synced' => 0,
                'sync_status' => 'failed',
                'error' => self::exotelFailureMessage($exception),
            ];
        }
    }

    public static function exotelFailureMessage(Throwable $exception): string
    {
        if ($exception instanceof ConnectionException) {
            return 'Could not connect to Exotel. Check the network and Exotel API endpoint.';
        }

        if (preg_match('/HTTP (\d{3})/', $exception->getMessage(), $matches) === 1) {
            $status = (int) $matches[1];

            return match ($status) {
                401, 403 => "Exotel rejected the request (HTTP {$status}). Check the API key, token, and account SID.",
                404 => 'Exotel API endpoint was not found (HTTP 404). Check the account SID and subdomain.',
                default => "Exotel request failed with HTTP {$status}.",
            };
        }

        if (str_starts_with($exception->getMessage(), 'Exotel configuration is missing ')) {
            return $exception->getMessage();
        }

        return 'Exotel sync failed unexpectedly. Check the backend log for details.';
    }

    public static function enrichCallDetails(
        ExotelService $exotel,
        CallRepository $calls
    ): void {
        Call::query()
            ->whereHas('latestLog', function (Builder $query) {
                $query->where('status', 'completed')
                    ->whereNotNull('call_sid')
                    ->whereNull('conversation_duration');
            })
            ->with('latestLog')
            ->latest('id')
            ->limit(8)
            ->get()
            ->each(function (Call $call) use ($exotel, $calls) {
                try {
                    $callSid = $call->latestLog?->call_sid;

                    if (! $callSid) {
                        return;
                    }

                    $calls->updateFromExotel(
                        $call,
                        $exotel->getCallDetails($callSid)
                    );
                } catch (Throwable $exception) {
                    Log::warning('Call details fetch failed', [
                        'call' => $call->id,
                        'error' => $exception->getMessage(),
                    ]);
                }
            });
    }

    public static function paginatedResponse(
        LengthAwarePaginator $paginator,
        array $exotel
    ): JsonResponse {
        return response()->json(
            $paginator->toArray() + ['exotel' => $exotel]
        );
    }

    public static function visibleContactOrFail(
        Request $request,
        ContactRepository $contacts,
        Contact $contact
    ): Contact {
        $found = $contacts->findVisible($request->user(), $contact);
        abort_unless($found, 404);

        return $found;
    }

    public static function syncEmployeeWithExotel(
        ExotelService $exotel,
        User $employee
    ): void {
        $exotel->createCoworker($employee);

        if (config('exotel.sync_coworkers')) {
            $employee->forceFill(['exotel_synced_at' => now()])->save();
        }
    }

    public static function contactPayload(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'name',
            'phone',
            'email',
            'company',
            'notes',
        ]));
    }

    public static function filteredCallQuery(array $filters): Builder
    {
        $query = Call::query()
            ->with([
                'user:id,name,email,phone,is_admin',
                'contact:id,name,phone,email,company,assigned_to,created_by',
                'latestLog',
                'logs' => fn ($q) => $q->orderBy('id'),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $status = $filters['status'] ?? null;

        if ($status === 'failed') {
            $query->whereHas('latestLog', fn (Builder $q) => $q->whereIn('status', self::UNSUCCESSFUL_STATUSES));
        } elseif ($status === 'missed') {
            $query->whereHas('latestLog', fn (Builder $q) => $q
                ->where('direction', 'inbound')
                ->where('status', 'no-answer'));
        } elseif (! empty($status)) {
            $query->whereHas('latestLog', fn (Builder $q) => $q->where('status', $status));
        }

        if (! empty($filters['direction'])) {
            $direction = $filters['direction'];
            $query->whereHas('latestLog', fn (Builder $q) => $q->where('direction', $direction));
        }

        if (! empty($filters['disposition'])) {
            $disposition = $filters['disposition'];
            $query->whereHas('latestLog', function (Builder $q) use ($disposition) {
                if ($disposition === 'pending') {
                    $q->where('status', 'completed')->whereNull('disposition');
                } else {
                    $q->where('disposition', $disposition);
                }
            });
        }

        if (! empty($filters['date'])) {
            $start = Carbon::parse($filters['date'], 'Asia/Kolkata')->startOfDay()->utc();
            $end = $start->copy()->addDay();
            $query->whereHas('latestLog', fn (Builder $q) => $q
                ->whereNotNull('started_at')
                ->where('started_at', '>=', $start)
                ->where('started_at', '<', $end));
        }

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function (Builder $builder) use ($search) {
                $builder->where('from_number', 'like', "%{$search}%")
                    ->orWhere('to_number', 'like', "%{$search}%")
                    ->orWhereHas('logs', fn ($q) => $q->where('call_sid', 'like', "%{$search}%"));
            });
        }

        return $query;
    }

    public static function findCallBySid(string $callSid): ?Call
    {
        $call = Call::query()->where('exotel_sid', $callSid)->with('latestLog')->first();

        return $call ?? Call::query()
            ->whereHas('logs', fn (Builder $q) => $q->where('call_sid', $callSid))
            ->with('latestLog')
            ->first();
    }

    public static function answeredAt(
        array $payload,
        ?string $status,
        $existing,
        $startedAt,
        $endedAt,
        ?int $convo
    ): ?string {
        if (in_array($status, self::UNSUCCESSFUL_STATUSES, true)) {
            return null;
        }
        if ($t = self::time($payload, ['AnswerTime', 'AnsweredAt', 'AnswerTimeUTC'])) {
            return $t;
        }
        if ($convo > 0 && $endedAt) {
            return Carbon::parse($endedAt, 'UTC')->subSeconds($convo)->toDateTimeString();
        }
        if ($existing) {
            return Carbon::parse($existing)->utc()->toDateTimeString();
        }
        if (strtolower((string) ($payload['EventType'] ?? '')) === 'answered') {
            return $startedAt
                ? Carbon::parse($startedAt, 'UTC')->toDateTimeString()
                : now()->utc()->toDateTimeString();
        }

        return null;
    }

    public static function callSid(array $payload): ?string
    {
        $sid = self::firstValue($payload, ['CallSid', 'Sid', 'CallSidExternal']);

        return $sid !== null && $sid !== '' ? (string) $sid : null;
    }

    public static function customCallId(array $payload): ?int
    {
        $value = $payload['CustomField'] ?? $payload['custom_field'] ?? null;
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = is_array($decoded)
                    ? ($decoded['call_id'] ?? $decoded['id'] ?? null)
                    : $decoded;
            }
        }

        return is_numeric($value) ? (int) $value : null;
    }

    public static function hasDirection(array $payload): bool
    {
        return self::firstValue($payload, ['Direction', 'CallDirection']) !== null;
    }

    public static function callDirection(array $payload): string
    {
        $value = strtolower((string) (self::firstValue($payload, ['Direction', 'CallDirection']) ?? ''));

        return str_contains($value, 'outbound') || str_contains($value, 'dial')
            ? 'outbound'
            : 'inbound';
    }

    public static function normalizeCallStatus(?string $status): ?string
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

    public static function callStatus(array $payload): ?string
    {
        if (strtolower((string) ($payload['EventType'] ?? '')) === 'answered') {
            return 'in-progress';
        }

        return self::normalizeCallStatus($payload['Status'] ?? $payload['CallStatus'] ?? null);
    }

    public static function callDuration(array $payload): ?int
    {
        $value = self::firstValue($payload, ['Duration', 'CallDuration', 'BillDuration']);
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

    public static function conversationDuration(array $payload): ?int
    {
        $value = $payload['ConversationDuration'] ?? data_get($payload, 'Details.ConversationDuration');

        return is_numeric($value) ? max(0, (int) $value) : null;
    }

    public static function recordingUrl(array $payload): ?string
    {
        $url = self::firstValue($payload, ['RecordingUrl', 'RecordUrl', 'RecordingURL']);

        return $url !== null && $url !== '' ? (string) $url : null;
    }

    public static function time(array $payload, array $keys): ?string
    {
        $value = self::firstValue($payload, $keys);

        return $value
            ? Carbon::parse($value, 'Asia/Kolkata')->utc()->toDateTimeString()
            : null;
    }

    public static function firstValue(array $payload, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload) && $payload[$key] !== null && $payload[$key] !== '') {
                return $payload[$key];
            }
        }

        return null;
    }

    public static function callNumbers(array $payload): array
    {
        return [
            self::firstValue($payload, ['From', 'CallFrom', 'Caller']),
            self::firstValue($payload, ['To', 'CallTo', 'DialledTo']),
        ];
    }

    public static function partyIds(string $direction, ?string $from, ?string $to): array
    {
        [$agent, $customer] = $direction === 'outbound' ? [$from, $to] : [$to, $from];

        return [
            'user_id' => $agent ? self::findUserIdByPhone($agent) : null,
            'contact_id' => $customer ? self::findContactIdByPhone($customer) : null,
        ];
    }

    public static function findUserIdByPhone(string $phone): ?int
    {
        $key = self::normalizePhone($phone);
        if ($key === '') {
            return null;
        }

        return User::whereNotNull('phone')->get(['id', 'phone'])
            ->first(fn (User $u) => self::normalizePhone($u->phone) === $key)?->id;
    }

    public static function findContactIdByPhone(string $phone): ?int
    {
        $key = self::normalizePhone($phone);

        return $key === '' ? null : Contact::where('phone_normalized', $key)->value('id');
    }

    public static function withAgentAlias(Call $call): Call
    {
        $call->loadMissing('user');
        $call->setRelation('agent', $call->user);

        return $call;
    }

    public static function linkCallParty(string $column, int $id, ?string $phone): int
    {
        $key = self::normalizePhone($phone);
        if ($key === '') {
            return 0;
        }

        return Call::query()
            ->whereNull($column)
            ->where(fn ($q) => $q->where('from_normalized', $key)->orWhere('to_normalized', $key))
            ->update([$column => $id]);
    }

    public static function normalizePhone(?string $phone): string
    {
        return Contact::normalizePhone($phone);
    }

    public static function isAgentLeg(array $payload): bool
    {
        if (! self::hasDirection($payload) || self::callDirection($payload) !== 'inbound') {
            return false;
        }
        $from = self::normalizePhone(self::callNumbers($payload)[0]);
        $exo = self::normalizePhone(self::firstValue($payload, ['PhoneNumber', 'ExotelNumber']));

        return $exo !== '' && $from === $exo;
    }

    public static function legStart(array $payload): ?Carbon
    {
        $t = self::time($payload, ['StartTime', 'StartTimeUTC', 'DateCreated']);

        return $t ? Carbon::parse($t, 'UTC') : null;
    }

    public static function findParentForAgentLeg(array $payload, ?string $callSid): ?Call
    {
        $start = self::legStart($payload);
        if (! $start) {
            return null;
        }
        $from = $start->copy()->subSeconds(120);
        $to = $start->copy()->addSeconds(30);
        $agent = self::normalizePhone(self::callNumbers($payload)[1]);

        $candidates = Call::query()
            ->when($callSid, fn ($q) => $q->where(
                fn ($w) => $w->whereNull('exotel_sid')->orWhere('exotel_sid', '!=', $callSid)
            ))
            ->whereHas('latestLog', fn ($l) => $l
                ->where('call_logs.direction', 'outbound')
                ->where(fn ($w) => $w
                    ->whereBetween('call_logs.started_at', [$from, $to])
                    ->orWhere(fn ($n) => $n->whereNull('call_logs.started_at')
                        ->whereBetween('call_logs.created_at', [$from, $to]))))
            ->with('user:id,phone')
            ->get()
            ->sortByDesc('id');

        return $candidates->first(fn ($c) => $agent !== '' && self::normalizePhone($c->user?->phone) === $agent)
            ?? $candidates->first();
    }

    public static function absorbOrphanLegs(Call $parent, ?Carbon $start): void
    {
        if (! $start) {
            return;
        }
        $orphans = Call::query()
            ->where('id', '!=', $parent->id)
            ->whereHas('logs', fn ($l) => $l
                ->where('call_logs.direction', 'inbound')
                ->whereBetween('call_logs.started_at', [$start->copy()->subSeconds(5), $start->copy()->addSeconds(120)]))
            ->with('logs')
            ->get()
            ->filter(fn (Call $c) => $c->logs->isNotEmpty()
                && $c->logs->every(fn ($l) => is_array($l->payload) && self::isAgentLeg($l->payload)));

        foreach ($orphans as $orphan) {
            if (! $parent->user_id && $orphan->user_id) {
                $parent->update(['user_id' => $orphan->user_id]);
            }
            CallLog::where('call_id', $orphan->id)->update(['call_id' => $parent->id, 'leg' => 'agent']);
            $orphan->delete();
        }
    }

    public static function primaryLog(Call $call, bool $lock = false): ?CallLog
    {
        $q = $call->logs()->where('leg', 'primary')->latest('id');
        if ($lock) {
            $q->lockForUpdate();
        }

        return $q->first();
    }
}
