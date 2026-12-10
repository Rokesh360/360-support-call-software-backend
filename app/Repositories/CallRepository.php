<?php

namespace App\Repositories;

use App\Models\Call;
use App\Models\CallLog;
use App\Models\Contact;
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
        $page = $this->filteredQuery($filters)->paginate($filters['per_page'] ?? 20);
        $this->attachHistoryDetails($page->getCollection());

        return $page;
    }

    public function ownedBy(User $user): \Closure
    {
        return function (Builder $query) use ($user) {
            $query->where('user_id', $user->id);
        };
    }

    public function paginateForEmployee(User $user, array $filters): LengthAwarePaginator
    {
        $page = $this->filteredQuery($filters)
            ->where('user_id', $user->id)
            ->paginate($filters['per_page'] ?? 20);

        $this->attachHistoryDetails($page->getCollection(), $user);

        return $page;
    }

    public function paginateFailedForEmployee(User $user): LengthAwarePaginator
    {
        $page = $this->filteredQuery(['status' => 'failed'])
            ->where('user_id', $user->id)
            ->paginate(20);

        $this->attachHistoryDetails($page->getCollection(), $user);

        return $page;
    }

    public function findForEmployee(User $user, Call $call): ?Call
    {
        $found = Call::query()
            ->with([
                'latestLog',
                'logs' => fn($query) => $query->orderBy('id'),
            ])
            ->whereKey($call->getKey())
            ->where('user_id', $user->id)
            ->first();

        if ($found) {
            $this->attachHistoryDetails([$found], $user);
        }

        return $found;
    }

    public function attachContactNamesTo(Call $call, ?User $viewer = null): Call
    {
        $this->attachHistoryDetails([$call], $viewer);

        return $call;
    }

    public function attachHistoryDetails(iterable $calls, ?User $viewer = null): void
    {
        $calls = new \Illuminate\Database\Eloquent\Collection(collect($calls)->all());
        $calls->loadMissing([
            'user:id,name,email,phone,is_admin',
            'contact:id,name,phone,email,company,assigned_to,created_by',
            'latestLog',
            'logs',
        ]);

        $keys = $calls
            ->flatMap(fn(Call $c) => [$this->normalizePhone($c->from_number), $this->normalizePhone($c->to_number)])
            ->filter()->unique()->values();

        $users = User::query()->get(['id', 'name', 'email', 'phone', 'is_admin']);
        $usersById = $users->keyBy('id');
        $usersByPhone = $users
            ->filter(fn(User $u) => $this->normalizePhone($u->phone) !== '')
            ->keyBy(fn(User $u) => $this->normalizePhone($u->phone));

        $contactsByPhone = $keys->isEmpty()
            ? collect()
            : Contact::query()->whereIn('phone_normalized', $keys)
            ->get(['id', 'name', 'phone', 'email', 'company', 'phone_normalized', 'assigned_to', 'created_by'])
            ->keyBy('phone_normalized');

        $canSee = fn(?Contact $c) => $c && (! $viewer || $viewer->is_admin
            || $c->assigned_to === $viewer->id || $c->created_by === $viewer->id);

        $calls->each(function (Call $call) use ($viewer, $usersById, $usersByPhone, $contactsByPhone, $canSee) {
            $outbound = $call->latestLog?->direction === 'outbound';

            // outbound: from = employee, to = contact. inbound: from = contact, to = employee.
            $resolve = function (?string $number) use ($usersByPhone, $contactsByPhone, $canSee) {
                $key = $this->normalizePhone($number);
                if ($key === '') return [null, null];

                if ($user = $usersByPhone->get($key)) return [$user, null];

                $contact = $contactsByPhone->get($key);
                return [null, $canSee($contact) ? $contact : null];
            };

            [$fromUser, $fromContact] = $resolve($call->from_number);
            [$toUser, $toContact]     = $resolve($call->to_number);

            // cache the ids on the call so later reads and the employee view work
            $employee = $outbound ? ($fromUser ?? $toUser) : ($toUser ?? $fromUser);
            $contactModel = $outbound ? ($toContact ?? $fromContact) : ($fromContact ?? $toContact);

            $updates = [];
            if (! $call->user_id && $employee)         $updates['user_id'] = $employee->id;
            if (! $call->contact_id && $contactModel)  $updates['contact_id'] = $contactModel->id;
            if ($updates) {
                Call::whereKey($call->id)->update($updates);
                $call->forceFill($updates)->syncOriginal();
            }

            if (! $canSee($fromContact)) $fromContact = null;
            if (! $canSee($toContact))   $toContact = null;

            $party = function (?User $u, ?Contact $c, ?string $number) {
                if ($u) {
                    return [
                        'type' => $u->is_admin ? 'admin' : 'employee',
                        'label' => $u->is_admin ? 'Admin' : 'Employee',
                        'id' => $u->id,
                        'name' => $u->name,
                        'company' => null,
                    ];
                }
                if ($c) {
                    return [
                        'type' => 'contact',
                        'label' => 'Saved contact',
                        'id' => $c->id,
                        'name' => $c->name,
                        'company' => $c->company,
                    ];
                }
                return null;
            };

            $from = $party($fromUser, $fromContact, $call->from_number);
            $to   = $party($toUser, $toContact, $call->to_number);

            $call->setAttribute('from_party', $from);
            $call->setAttribute('to_party', $to);
            $call->setAttribute('from_label', $from['name'] ?? $call->from_number);
            $call->setAttribute('to_label', $to['name'] ?? $call->to_number);

            // kept for the details modal and older code
            $agent = $outbound ? $from : $to;
            $customer = $outbound ? $to : $from;
            $initiatedName = $call->logs->map(fn($l) => data_get($l->payload, 'customer_name'))->filter()->first();
            $customerName = $customer['name'] ?? $initiatedName;

            $call->setRelation('agent', $agent && $agent['type'] !== 'contact' ? $usersById->get($agent['id']) : null);
            $call->setAttribute('agent_name', $agent['name'] ?? null);
            $call->setAttribute('agent_label', $agent['name'] ?? 'Unassigned');
            $call->setAttribute('agent_role', $agent['label'] ?? null);
            $call->setAttribute('customer_name', $customerName);
            $call->setAttribute('is_saved_contact', ($customer['type'] ?? null) === 'contact');
            $call->setAttribute('customer_label', $customerName ?: $call->customer_number);
            $call->setAttribute('contact', $fromContact ?? $toContact ? [
                'id' => ($fromContact ?? $toContact)->id,
                'name' => ($fromContact ?? $toContact)->name,
                'phone' => ($fromContact ?? $toContact)->phone,
                'email' => ($fromContact ?? $toContact)->email,
                'company' => ($fromContact ?? $toContact)->company,
            ] : null);
        });
    }

    public function linkCallsToAgent(User $user): int
    {
        return $this->linkCallsToUser($user);
    }

    private function filteredQuery(array $filters): Builder
    {
        $query = Call::query()
            ->with([
                'user:id,name,email,phone,is_admin',
                'contact:id,name,phone,email,company,assigned_to,created_by',
                'latestLog',
                'logs' => fn($q) => $q->orderBy('id')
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
                $builder->where('from_number', 'like', "%{$search}%")
                    ->orWhere('to_number', 'like', "%{$search}%")
                    ->orWhereHas('logs', fn($q) => $q->where('call_sid', 'like', "%{$search}%"));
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
     * Find an existing parent call using its Exotel SID.
     */
    private function findByCallSid(string $callSid): ?Call
    {
        $call = Call::query()
            ->where('exotel_sid', $callSid)
            ->with('latestLog')
            ->first();

        return $call ?? Call::query()
            ->whereHas('logs', function (Builder $query) use ($callSid) {
                $query->where('call_sid', $callSid);
            })
            ->with('latestLog')
            ->first();
    }

    public function syncFromExotel(array $payloads): int
    {
        $synced = 0;

        usort($payloads, function ($a, $b) {
            $key = fn($p) => is_array($p)
                ? [$this->isAgentLeg($p) ? 1 : 0, (string) ($p['StartTime'] ?? $p['DateCreated'] ?? '')]
                : [2, ''];

            return $key($a) <=> $key($b);
        });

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
                'user_id'     => $agentId,
                'contact_id'  => $this->findContactIdByPhone($data['customer_number']),
                'from_number' => $data['agent_number'],
                'to_number'   => $data['customer_number'],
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

            return $this->withAgentAlias($call->load(['user', 'latestLog']));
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

            foreach (['user_id', 'contact_id'] as $key) {
                if (array_key_exists($key, $data)) {
                    $parentData[$key] = $data[$key];
                }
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
                $this->primaryLog($call, true)?->update($logData);
            }

            return $this->withAgentAlias($call->fresh([
                'user',
                'latestLog',
                'logs' => fn($query) => $query->orderBy('id'),
            ]));
        });
    }

    public function updateDisposition(Call $call, array $data): Call
    {
        return DB::transaction(function () use ($call, $data) {
            $log = $this->primaryLog($call, true)
                ?? throw (new \Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(CallLog::class);

            $update = [
                'disposition'        => $data['disposition'] ?? $log->disposition,
                'disposition_reason' => array_key_exists('disposition_reason', $data)
                    ? $data['disposition_reason'] : $log->disposition_reason,
                'disposition_at'     => now(),
            ];

            if (array_key_exists('description', $data)) {
                $update['description'] = $data['description'];
            }

            $log->update($update);   // status, recording, durations, payload untouched

            return $this->withAgentAlias($call->fresh([
                'user',
                'latestLog',
                'logs' => fn($q) => $q->orderBy('id'),
            ]));
        });
    }

    public function findFromWebhook(array $payload): ?Call
    {
        $callSid = $this->callSid($payload);

        if ($callSid !== null && ($call = $this->findByCallSid($callSid))) {
            return $call;
        }

        $parentSid = $this->firstValue($payload, ['ParentCallSid']);
        if ($parentSid && ($call = $this->findByCallSid((string) $parentSid))) {
            return $call;
        }

        if (($customCallId = $this->customCallId($payload)) !== null) {
            $call = Call::query()->with('latestLog')->find($customCallId);

            $belongsElsewhere = $call && $callSid !== null && (
                ($call->exotel_sid !== null && $call->exotel_sid !== $callSid)
                || $call->logs()->whereNotNull('call_sid')->where('call_sid', '!=', $callSid)->exists()
            );

            // a click-to-call parent legitimately owns two SIDs only when the second is its agent leg
            if ($call && (! $belongsElsewhere || $this->isAgentLeg($payload))) {
                return $call;
            }
        }

        return $this->isAgentLeg($payload)
            ? $this->findParentForAgentLeg($payload, $callSid)
            : null;
    }

    public function createFromWebhook(array $payload): Call
    {
        $direction = $this->direction($payload);
        [$from, $to] = $this->numbers($payload);

        $attributes = ['from_number' => $from, 'to_number' => $to]
            + $this->partyIds($direction, $from, $to);

        $callSid = $this->callSid($payload);

        return $callSid
            ? Call::query()->firstOrCreate(['exotel_sid' => $callSid], $attributes)
            : Call::create($attributes);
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

            // is this SID a secondary leg of a conversation we already track?
            $known = $callSid ? $call->logs()->where('call_sid', $callSid)->value('leg') : null;
            $isAgentLeg = $known !== null
                ? $known === 'agent'
                : ($callSid !== null
                    && $this->isAgentLeg($payload)
                    && $call->exotel_sid !== $callSid
                    && $call->latestLog?->direction === 'outbound');

            $latest = $callSid
                ? ($call->logs()->where('call_sid', $callSid)->latest('id')->first()
                    ?? ($isAgentLeg ? null : $call->latestLog))
                : $call->latestLog;

            $direction = $this->hasDirection($payload)
                ? $this->direction($payload)
                : ($latest?->direction ?? 'inbound');

            [$from, $to] = $this->numbers($payload);

            $parentData = [];

            if ($isAgentLeg) {
                // a secondary leg never rewrites the conversation; it only helps identify the employee
                if (! $call->user_id && $to && ($uid = $this->findUserIdByPhone($to))) {
                    $parentData['user_id'] = $uid;
                }
            } else {
                $ids = $this->partyIds($direction, $from, $to);

                if ($callSid !== null && $call->exotel_sid !== $callSid) $parentData['exotel_sid'] = $callSid;
                if (! $call->from_number && $from) $parentData['from_number'] = $from;
                if (! $call->to_number && $to)     $parentData['to_number']   = $to;
                if (! $call->user_id && $ids['user_id'])       $parentData['user_id'] = $ids['user_id'];
                if (! $call->contact_id && $ids['contact_id']) $parentData['contact_id'] = $ids['contact_id'];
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
            $leg       = $isAgentLeg ? 'agent' : 'primary';

            $startedAt  = $this->time($payload, ['StartTime', 'StartTimeUTC', 'DateCreated']) ?? $latest?->started_at;
            $endedAt    = $this->time($payload, ['EndTime', 'EndTimeUTC']) ?? $latest?->ended_at;
            $convo      = $this->conversationDuration($payload) ?? $latest?->conversation_duration;
            $answeredAt = $this->answeredAt($payload, $status, $latest?->answered_at, $startedAt, $endedAt, $convo);

            // One row per (call, SID). Fall back to the SID-less row created by createOutgoing().
            $row = $callSid ? $call->logs()->where('call_sid', $callSid)->latest('id')->first() : null;
            $row ??= $callSid && ! $isAgentLeg
                ? $call->logs()->where('leg', 'primary')->whereNull('call_sid')->latest('id')->first()
                : null;
            $row ??= ! $callSid ? $this->primaryLog($call, true) : null;

            // Ignore late/out-of-order webhooks that would move the status backwards.
            $rank = ['queued' => 0, 'ringing' => 1, 'in-progress' => 2, 'completed' => 3, 'busy' => 3, 'no-answer' => 3, 'failed' => 3, 'canceled' => 3];
            if (
                $row && $status && isset($rank[$status], $rank[$row->status])
                && $rank[$status] < $rank[$row->status]
            ) {
                $status = $row->status;
            }

            $logData = [
                'event_type'            => $eventType,
                'old_status'            => $row && $row->status !== $status ? $row->status : $row?->old_status,
                'new_status'            => $status,
                'status'                => $status,
                'source'                => 'exotel',
                'direction'             => $direction,
                'duration'              => $duration ?? $latest?->duration,
                'conversation_duration' => $convo,
                'disconnected_by'       => data_get($payload, 'Details.DisconnectedBy')
                    ?? ($payload['DisconnectedBy'] ?? $latest?->disconnected_by),
                'recording_url'         => $this->recordingUrl($payload) ?? $latest?->recording_url,
                'answered_at'           => $answeredAt,
                'leg'                   => $leg,
                'started_at'            => $startedAt,
                'ended_at'              => $endedAt,
                'payload'               => $payload,
                'call_sid'              => $callSid ?? $row?->call_sid,
                'event_key'             => $callSid ? hash('sha256', $callSid . '|' . $leg) : $row?->event_key,
            ];

            if ($row) {
                $row->update($logData);          // description, disposition, notes are preserved
            } else {
                $call->logs()->create($logData + ['description' => 'Call created from Exotel.']);
            }

            if (! $isAgentLeg && $direction === 'outbound') {
                $this->absorbOrphanLegs($call, $this->legStart($payload) ?? $call->latestLog?->started_at);
            }

            return $this->withAgentAlias($call->fresh(['user', 'latestLog']));
        });
    }

    private function answeredAt(array $payload, ?string $status, $existing, $startedAt, $endedAt, ?int $convo): ?string
    {
        if (in_array($status, self::UNSUCCESSFUL, true)) {
            return null;
        }

        // 1. explicit answer time from Exotel, if present
        if ($t = $this->time($payload, ['AnswerTime', 'AnsweredAt', 'AnswerTimeUTC'])) {
            return $t;
        }

        // 2. talk time ended when the call ended
        if ($convo > 0 && $endedAt) {
            return Carbon::parse($endedAt, 'UTC')->subSeconds($convo)->toDateTimeString();
        }

        // 3. keep what we already stored
        if ($existing) {
            return Carbon::parse($existing)->utc()->toDateTimeString();
        }

        // 4. live "answered" webhook
        if (strtolower((string) ($payload['EventType'] ?? '')) === 'answered') {
            return $startedAt
                ? Carbon::parse($startedAt, 'UTC')->toDateTimeString()
                : now()->utc()->toDateTimeString();
        }

        return null;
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

    private function numbers(array $payload): array
    {
        return [
            $this->firstValue($payload, ['From', 'CallFrom', 'Caller']),
            $this->firstValue($payload, ['To', 'CallTo', 'DialledTo']),
        ];
    }

    private function partyIds(string $direction, ?string $from, ?string $to): array
    {
        [$agent, $customer] = $direction === 'outbound' ? [$from, $to] : [$to, $from];

        return [
            'user_id'    => $agent ? $this->findUserIdByPhone($agent) : null,
            'contact_id' => $customer ? $this->findContactIdByPhone($customer) : null,
        ];
    }

    private function findUserIdByPhone(string $phone): ?int
    {
        $key = $this->normalizePhone($phone);
        if ($key === '') return null;

        return User::whereNotNull('phone')->get(['id', 'phone'])
            ->first(fn(User $u) => $this->normalizePhone($u->phone) === $key)?->id;
    }

    private function findContactIdByPhone(string $phone): ?int
    {
        $key = $this->normalizePhone($phone);

        return $key === '' ? null : Contact::where('phone_normalized', $key)->value('id');
    }

    /** Link older calls when an employee or contact is created or its phone changes. */
    public function linkCallsToUser(User $user): int
    {
        return $this->linkParty('user_id', $user->id, $user->phone);
    }

    private function withAgentAlias(Call $call): Call
    {
        $call->loadMissing('user');
        $call->setRelation('agent', $call->user);

        return $call;
    }

    public function linkCallsToContact(Contact $contact): int
    {
        return $this->linkParty('contact_id', $contact->id, $contact->phone);
    }

    // $fromDirection = the direction in which this party appears as the "from" number
    private function linkParty(string $column, int $id, ?string $phone): int
    {
        $key = $this->normalizePhone($phone);
        if ($key === '') return 0;

        return Call::query()
            ->whereNull($column)
            ->where(fn($q) => $q->where('from_normalized', $key)->orWhere('to_normalized', $key))
            ->update([$column => $id]);
    }

    private function normalizePhone(?string $phone): string
    {
        return Contact::normalizePhone($phone);
    }

    /** Exotel's callback leg to the employee: inbound, and "From" is our own ExoPhone. */
    private function isAgentLeg(array $payload): bool
    {
        if (! $this->hasDirection($payload) || $this->direction($payload) !== 'inbound') {
            return false;
        }

        $from = $this->normalizePhone($this->numbers($payload)[0]);
        $exo  = $this->normalizePhone($this->firstValue($payload, ['PhoneNumber', 'ExotelNumber']));

        return $exo !== '' && $from === $exo;
    }

    private function legStart(array $payload): ?Carbon
    {
        $t = $this->time($payload, ['StartTime', 'StartTimeUTC', 'DateCreated']);

        return $t ? Carbon::parse($t, 'UTC') : null;
    }

    /** The outbound call this agent leg belongs to, matched by start time. */
    private function findParentForAgentLeg(array $payload, ?string $callSid): ?Call
    {
        $start = $this->legStart($payload);
        if (! $start) return null;

        $from = $start->copy()->subSeconds(120);
        $to   = $start->copy()->addSeconds(30);
        $agent = $this->normalizePhone($this->numbers($payload)[1]);

        $candidates = Call::query()
            ->when($callSid, fn($q) => $q->where(
                fn($w) => $w->whereNull('exotel_sid')->orWhere('exotel_sid', '!=', $callSid)
            ))
            ->whereHas('latestLog', fn($l) => $l
                ->where('call_logs.direction', 'outbound')
                ->where(fn($w) => $w
                    ->whereBetween('call_logs.started_at', [$from, $to])
                    ->orWhere(fn($n) => $n->whereNull('call_logs.started_at')
                        ->whereBetween('call_logs.created_at', [$from, $to]))))
            ->with('user:id,phone')
            ->get()
            ->sortByDesc('id');

        // prefer the call whose employee owns the number that was rung
        return $candidates->first(fn($c) => $agent !== '' && $this->normalizePhone($c->user?->phone) === $agent)
            ?? $candidates->first();
    }

    /** If the agent leg arrived first and became its own call, fold it into the real one. */
    private function absorbOrphanLegs(Call $parent, ?Carbon $start): void
    {
        if (! $start) return;

        $orphans = Call::query()
            ->where('id', '!=', $parent->id)
            ->whereHas('logs', fn($l) => $l
                ->where('call_logs.direction', 'inbound')
                ->whereBetween('call_logs.started_at', [$start->copy()->subSeconds(5), $start->copy()->addSeconds(120)]))
            ->with('logs')
            ->get()
            ->filter(fn(Call $c) => $c->logs->isNotEmpty()
                && $c->logs->every(fn($l) => is_array($l->payload) && $this->isAgentLeg($l->payload)));

        foreach ($orphans as $orphan) {
            if (! $parent->user_id && $orphan->user_id) {
                $parent->update(['user_id' => $orphan->user_id]);
            }

            CallLog::where('call_id', $orphan->id)->update(['call_id' => $parent->id, 'leg' => 'agent']);
            $orphan->delete();
        }
    }

    private function primaryLog(Call $call, bool $lock = false): ?CallLog
    {
        $q = $call->logs()->where('leg', 'primary')->latest('id');
        if ($lock) $q->lockForUpdate();
        return $q->first();
    }
}
