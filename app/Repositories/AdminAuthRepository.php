<?php

namespace App\Repositories;

use App\Models\AdminApiToken;
use App\Models\User;
use Illuminate\Support\Str;

class AdminAuthRepository
{
    public function findAdminByEmail(string $email): ?User
    {
        return User::query()
            ->where('email', $email)
            ->where('is_admin', true)
            ->first();
    }

    public function findEmployeeByEmail(string $email): ?User
    {
        return User::query()
            ->where('email', $email)
            ->where('is_admin', false)
            ->first();
    }

    /**
     * @return array{token: AdminApiToken, plain_text_token: string}
     */
    public function issueToken(User $user): array
    {
        $plainTextToken = Str::random(64);
        $token = AdminApiToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainTextToken),
            'expires_at' => now()->addHours(12),
        ]);

        return [
            'token' => $token,
            'plain_text_token' => $plainTextToken,
        ];
    }

    public function revokeToken(AdminApiToken $token): void
    {
        $token->delete();
    }
}
