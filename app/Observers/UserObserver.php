<?php

namespace App\Observers;

use App\Models\User;
use App\Repositories\CallRepository;

class UserObserver
{
    public function saved(User $user): void
    {
        if (blank($user->phone)) {
            return;
        }

        if ($user->wasRecentlyCreated || $user->wasChanged('phone')) {
            app(CallRepository::class)->linkCallsToUser($user);
        }
    }
}
