<?php

namespace App\Repositories;

use App\Models\Contact;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class ContactRepository
{
    public function __construct(private CallRepository $calls) {}

    public function paginate(User $user, array $filters = []): LengthAwarePaginator
    {
        $query = Contact::query()
            ->visibleTo($user)
            ->with(['assignee:id,name', 'creator:id,name'])
            ->search($filters['search'] ?? null)
            ->orderBy('name')
            ->orderBy('id');

        // only admins can filter by another employee
        if ($user->is_admin && ! empty($filters['assigned_to'])) {
            $query->where('assigned_to', $filters['assigned_to']);
        }

        return $query->paginate($filters['per_page'] ?? 20);
    }

    /** Returns null when the contact doesn't exist or this user may not see it. */
    public function findVisible(User $user, Contact $contact): ?Contact
    {
        return Contact::query()
            ->visibleTo($user)
            ->with(['assignee:id,name', 'creator:id,name'])
            ->whereKey($contact->getKey())
            ->first();
    }

    public function create(User $user, array $data): Contact
    {
        $payload = $this->payload($data);

        // employees own what they create; only admins can assign to someone else
        $payload['created_by'] = $user->id;
        $payload['assigned_to'] = $user->is_admin
            ? ($data['assigned_to'] ?? null)
            : $user->id;

        return Contact::create($payload)->load(['assignee:id,name', 'creator:id,name']);
    }

    public function update(User $user, Contact $contact, array $data): Contact
    {
        $payload = $this->payload($data);

        if ($user->is_admin && array_key_exists('assigned_to', $data)) {
            $payload['assigned_to'] = $data['assigned_to'];
        }

        $contact->update($payload);

        return $contact->fresh(['assignee:id,name', 'creator:id,name']);
    }

    public function delete(Contact $contact): void
    {
        $contact->delete(); // soft delete
    }

    public function findByPhone(string $phone): ?Contact
    {
        $normalized = Contact::normalizePhone($phone);

        return $normalized === ''
            ? null
            : Contact::query()->where('phone_normalized', $normalized)->first();
    }

    /** Call history for one contact, newest first. */
    public function calls(Contact $contact, User $viewer, int $perPage = 20): LengthAwarePaginator
    {
        $page = $contact->callsQuery()
            ->with([
                'latestLog',
                'logs' => fn($q) => $q->orderBy('id'),
            ])
            ->orderByDesc('id')
            ->paginate($perPage);

        $this->calls->attachHistoryDetails($page->getCollection(), $viewer);

        return $page;
    }

    /** Whitelist of fields a contact request can write. */
    private function payload(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'name',
            'phone',
            'email',
            'company',
            'notes',
        ]));
    }
}
