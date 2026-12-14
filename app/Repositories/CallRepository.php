<?php

namespace App\Repositories;

use App\Helpers\Helpers;
use App\Models\Call;
use App\Models\CallLog;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
        $page = Helpers::filteredCallQuery($filters)->paginate($filters['per_page'] ?? 20);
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
        $page = Helpers::filteredCallQuery($filters)
            ->where('user_id', $user->id)
            ->paginate($filters['per_page'] ?? 20);

        $this->attachHistoryDetails($page->getCollection(), $user);

        return $page;
    }

    public function paginateFailedForEmployee(User $user): LengthAwarePaginator
    {
        $page = Helpers::filteredCallQuery(['status' => 'failed'])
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
                'latestLog.escalatedTo:id,name,email,phone',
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
        $calls = new Collection(collect($calls)->all());
        $calls->loadMissing([
            'user:id,name,email,phone,is_admin',
            'contact:id,name,phone,email,company,assigned_to,created_by',
            'latestLog',
            'latestLog.escalatedTo:id,name,email,phone',
            'logs',
        ]);

        $keys = $calls
            ->flatMap(fn(Call $c) => [Helpers::normalizePhone($c->from_number), Helpers::normalizePhone($c->to_number)])
            ->filter()->unique()->values();

        $users = User::query()->get(['id', 'name', 'email', 'phone', 'is_admin']);
        $usersById = $users->keyBy('id');
        $usersByPhone = $users
            ->filter(fn(User $u) => Helpers::normalizePhone($u->phone) !== '')
            ->keyBy(fn(User $u) => Helpers::normalizePhone($u->phone));

        $contactsByPhone = $keys->isEmpty()
            ? collect()
            : Contact::query()->whereIn('phone_normalized', $keys)
            ->get(['id', 'name', 'phone', 'email', 'company', 'phone_normalized', 'assigned_to', 'created_by'])
            ->keyBy('phone_normalized');

        $canSee = fn(?Contact $c) => $c && (! $viewer || $viewer->is_admin
            || $c->assigned_to === $viewer->id || $c->created_by === $viewer->id);

        $calls->each(function (Call $call) use ($usersById, $usersByPhone, $contactsByPhone, $canSee) {
            $outbound = $call->latestLog?->direction === 'outbound';

            // outbound: from = employee, to = contact. inbound: from = contact, to = employee.
            $resolve = function (?string $number) use ($usersByPhone, $contactsByPhone, $canSee) {
                $key = Helpers::normalizePhone($number);
                if ($key === '') {
                    return [null, null];
                }

                if ($user = $usersByPhone->get($key)) {
                    return [$user, null];
                }

                $contact = $contactsByPhone->get($key);

                return [null, $canSee($contact) ? $contact : null];
            };

            [$fromUser, $fromContact] = $resolve($call->from_number);
            [$toUser, $toContact] = $resolve($call->to_number);

            // cache the ids on the call so later reads and the employee view work
            $employee = $outbound ? ($fromUser ?? $toUser) : ($toUser ?? $fromUser);
            $contactModel = $outbound ? ($toContact ?? $fromContact) : ($fromContact ?? $toContact);

            $updates = [];
            if (! $call->user_id && $employee) {
                $updates['user_id'] = $employee->id;
            }
            if (! $call->contact_id && $contactModel) {
                $updates['contact_id'] = $contactModel->id;
            }
            if ($updates) {
                Call::whereKey($call->id)->update($updates);
                $call->forceFill($updates)->syncOriginal();
            }

            if (! $canSee($fromContact)) {
                $fromContact = null;
            }
            if (! $canSee($toContact)) {
                $toContact = null;
            }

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
            $to = $party($toUser, $toContact, $call->to_number);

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

    public function paginateFailed(): LengthAwarePaginator
    {
        return $this->paginate([
            'status' => 'failed',
        ]);
    }

    public function syncFromExotel(array $payloads): int
    {
        $synced = 0;

        usort($payloads, function ($a, $b) {
            $key = fn($p) => is_array($p)
                ? [Helpers::isAgentLeg($p) ? 1 : 0, (string) ($p['StartTime'] ?? $p['DateCreated'] ?? '')]
                : [2, ''];

            return $key($a) <=> $key($b);
        });

        foreach ($payloads as $payload) {
            if (! is_array($payload)) {
                throw new \UnexpectedValueException(
                    'Exotel returned a call record with an invalid shape.'
                );
            }

            $callSid = Helpers::callSid($payload);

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
                'user_id' => $agentId,
                'contact_id' => Helpers::findContactIdByPhone($data['customer_number']),
                'from_number' => $data['agent_number'],
                'to_number' => $data['customer_number'],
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

            return Helpers::withAgentAlias($call->load(['user', 'latestLog']));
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

            if (! empty($parentData)) {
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

            if (
                array_key_exists('disposition', $data) &&
                $data['disposition'] !== 'escalated'
            ) {
                $logData['escalated_to_user_id'] = null;
            } elseif (array_key_exists('escalated_to_user_id', $data)) {
                $logData['escalated_to_user_id'] =
                    $data['escalated_to_user_id'];
            }

            // notes maps to the existing description column
            if (array_key_exists('notes', $data)) {
                $logData['description'] = $data['notes'];
            }

            if (array_key_exists('query_status', $data)) {
                $logData['query_status'] = $data['query_status'];
            }

            // Update the existing latest log instead of creating a new row
            if (! empty($logData)) {
                Helpers::primaryLog($call, true)?->update($logData);
            }

            return Helpers::withAgentAlias($call->fresh([
                'user',
                'latestLog',
                'latestLog.escalatedTo:id,name,email,phone',
                'logs' => fn($query) => $query->orderBy('id'),
            ]));
        });
    }

    public function updateDisposition(Call $call, array $data): Call
    {
        return DB::transaction(function () use ($call, $data) {
            $log = Helpers::primaryLog($call, true)
                ?? throw (new ModelNotFoundException)->setModel(CallLog::class);

            $update = [
                'disposition' => $data['disposition'] ?? $log->disposition,
                'disposition_reason' => array_key_exists('disposition_reason', $data)
                    ? $data['disposition_reason'] : $log->disposition_reason,
                'disposition_at' => now(),
            ];

            if (($update['disposition'] === 'escalated') && array_key_exists('escalated_to_user_id', $data)) {
                $update['escalated_to_user_id'] = $data['escalated_to_user_id'];
            } elseif ($update['disposition'] !== 'escalated') {
                $update['escalated_to_user_id'] = null;
            }

            if (array_key_exists('description', $data)) {
                $update['description'] = $data['description'];
            } elseif (array_key_exists('notes', $data)) {
                $update['description'] = $data['notes'];
            }

            $log->update($update);   // status, recording, durations, payload untouched

            return Helpers::withAgentAlias($call->fresh([
                'user',
                'latestLog',
                'latestLog.escalatedTo:id,name,email,phone',
                'logs' => fn($q) => $q->orderBy('id'),
            ]));
        });
    }

    public function findFromWebhook(array $payload): ?Call
    {
        $callSid = Helpers::callSid($payload);

        if ($callSid !== null && ($call = Helpers::findCallBySid($callSid))) {
            return $call;
        }

        $parentSid = Helpers::firstValue($payload, ['ParentCallSid']);
        if ($parentSid && ($call = Helpers::findCallBySid((string) $parentSid))) {
            return $call;
        }

        if (($customCallId = Helpers::customCallId($payload)) !== null) {
            $call = Call::query()->with('latestLog')->find($customCallId);

            $belongsElsewhere = $call && $callSid !== null && (
                ($call->exotel_sid !== null && $call->exotel_sid !== $callSid)
                || $call->logs()->whereNotNull('call_sid')->where('call_sid', '!=', $callSid)->exists()
            );

            // a click-to-call parent legitimately owns two SIDs only when the second is its agent leg
            if ($call && (! $belongsElsewhere || Helpers::isAgentLeg($payload))) {
                return $call;
            }
        }

        return Helpers::isAgentLeg($payload)
            ? Helpers::findParentForAgentLeg($payload, $callSid)
            : null;
    }

    public function createFromWebhook(array $payload): Call
    {
        $direction = Helpers::callDirection($payload);
        [$from, $to] = Helpers::callNumbers($payload);

        $attributes = ['from_number' => $from, 'to_number' => $to]
            + Helpers::partyIds($direction, $from, $to);

        $callSid = Helpers::callSid($payload);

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
            $callSid = Helpers::callSid($payload);

            // is this SID a secondary leg of a conversation we already track?
            $known = $callSid ? $call->logs()->where('call_sid', $callSid)->value('leg') : null;
            $isAgentLeg = $known !== null
                ? $known === 'agent'
                : ($callSid !== null
                    && Helpers::isAgentLeg($payload)
                    && $call->exotel_sid !== $callSid
                    && $call->latestLog?->direction === 'outbound');

            $latest = $callSid
                ? ($call->logs()->where('call_sid', $callSid)->latest('id')->first()
                    ?? ($isAgentLeg ? null : $call->latestLog))
                : $call->latestLog;

            $direction = Helpers::hasDirection($payload)
                ? Helpers::callDirection($payload)
                : ($latest?->direction ?? 'inbound');

            [$from, $to] = Helpers::callNumbers($payload);

            $parentData = [];

            if ($isAgentLeg) {
                // a secondary leg never rewrites the conversation; it only helps identify the employee
                if (! $call->user_id && $to && ($uid = Helpers::findUserIdByPhone($to))) {
                    $parentData['user_id'] = $uid;
                }
            } else {
                $ids = Helpers::partyIds($direction, $from, $to);

                if ($callSid !== null && $call->exotel_sid !== $callSid) {
                    $parentData['exotel_sid'] = $callSid;
                }
                if (! $call->from_number && $from) {
                    $parentData['from_number'] = $from;
                }
                if (! $call->to_number && $to) {
                    $parentData['to_number'] = $to;
                }
                if (! $call->user_id && $ids['user_id']) {
                    $parentData['user_id'] = $ids['user_id'];
                }
                if (! $call->contact_id && $ids['contact_id']) {
                    $parentData['contact_id'] = $ids['contact_id'];
                }
            }

            if (! empty($parentData)) {
                $call->update($parentData);
            }

            $status = Helpers::callStatus($payload) ?? $latest?->status;

            $duration = Helpers::callDuration($payload);

            if (
                $keepExistingDuration &&
                $latest?->duration !== null &&
                ! isset($payload['ConversationDuration'])
            ) {
                $duration = $latest->duration;
            }

            $eventType = $payload['EventType'] ?? 'call_status';
            $leg = $isAgentLeg ? 'agent' : 'primary';

            $startedAt = Helpers::time($payload, ['StartTime', 'StartTimeUTC', 'DateCreated']) ?? $latest?->started_at;
            $endedAt = Helpers::time($payload, ['EndTime', 'EndTimeUTC']) ?? $latest?->ended_at;
            $convo = Helpers::conversationDuration($payload) ?? $latest?->conversation_duration;
            $answeredAt = Helpers::answeredAt($payload, $status, $latest?->answered_at, $startedAt, $endedAt, $convo);

            // Keep status, disposition and escalation updates on the call's existing primary row.
            // Exotel refreshes must not create an extra log row for the same conversation.
            $primaryRow = Helpers::primaryLog($call, true);
            $row = $isAgentLeg
                ? ($callSid
                    ? $call->logs()->where('call_sid', $callSid)->where('leg', 'agent')->latest('id')->first()
                    : null)
                : ($primaryRow
                    ?? ($callSid
                        ? $call->logs()->where('call_sid', $callSid)->where('leg', 'primary')->latest('id')->first()
                        : null));

            // Ignore late/out-of-order webhooks that would move the status backwards.
            $rank = ['queued' => 0, 'ringing' => 1, 'in-progress' => 2, 'completed' => 3, 'busy' => 3, 'no-answer' => 3, 'failed' => 3, 'canceled' => 3];
            if (
                $row && $status && isset($rank[$status], $rank[$row->status])
                && $rank[$status] < $rank[$row->status]
            ) {
                $status = $row->status;
            }

            $logData = [
                'event_type' => $eventType,
                'old_status' => $row && $row->status !== $status ? $row->status : $row?->old_status,
                'new_status' => $status,
                'status' => $status,
                'source' => 'exotel',
                'direction' => $direction,
                'duration' => $duration ?? $latest?->duration,
                'conversation_duration' => $convo,
                'disconnected_by' => data_get($payload, 'Details.DisconnectedBy')
                    ?? ($payload['DisconnectedBy'] ?? $latest?->disconnected_by),
                'recording_url' => Helpers::recordingUrl($payload) ?? $latest?->recording_url,
                'answered_at' => $answeredAt,
                'leg' => $leg,
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'payload' => $payload,
                'call_sid' => $callSid ?? $row?->call_sid,
                'event_key' => $callSid ? hash('sha256', $callSid . '|' . $leg) : $row?->event_key,
            ];

            if ($row) {
                $row->update($logData);          // description, disposition, notes are preserved
            } elseif (! $call->logs()->exists()) {
                $call->logs()->create($logData + ['description' => 'Call created from Exotel.']);
            }

            if (! $isAgentLeg && $direction === 'outbound') {
                Helpers::absorbOrphanLegs($call, Helpers::legStart($payload) ?? $call->latestLog?->started_at);
            }

            return Helpers::withAgentAlias($call->fresh([
                'user',
                'latestLog',
                'latestLog.escalatedTo:id,name,email,phone',
            ]));
        });
    }

    public function stats()
    {
        $baseQuery = Call::query()
            ->with('latestLog');

        $total = (clone $baseQuery)->count();

        $inbound = (clone $baseQuery)
            ->whereHas('latestLog', function ($query) {
                $query->where('direction', 'inbound');
            })
            ->count();

        $outbound = (clone $baseQuery)
            ->whereHas('latestLog', function ($query) {
                $query->where('direction', 'outbound');
            })
            ->count();

        $active = (clone $baseQuery)
            ->whereHas('latestLog', function ($query) {
                $query->whereIn('status', [
                    'queued',
                    'ringing',
                    'in-progress',
                ]);
            })
            ->count();

        $failed = (clone $baseQuery)
            ->whereHas('latestLog', function ($query) {
                $query->whereIn('status', [
                    'busy',
                    'no-answer',
                    'failed',
                    'canceled',
                ]);
            })
            ->count();

        return response()->json([
            'total' => $total,
            'inbound' => $inbound,
            'outbound' => $outbound,
            'active' => $active,
            'failed' => $failed,
        ]);
    }

    /** Link older calls when an employee or contact is created or its phone changes. */
    public function linkCallsToUser(User $user): int
    {
        return Helpers::linkCallParty('user_id', $user->id, $user->phone);
    }

    public function linkCallsToContact(Contact $contact): int
    {
        return Helpers::linkCallParty('contact_id', $contact->id, $contact->phone);
    }
}
