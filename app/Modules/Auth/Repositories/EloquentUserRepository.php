<?php

namespace App\Modules\Auth\Repositories;

use App\Models\User;
use App\Modules\Auth\Repositories\Contracts\UserRepository;
use App\Modules\ReportsCenter\Actions\RecordSuccessfulLogin;

final class EloquentUserRepository implements UserRepository
{
    public function __construct(private RecordSuccessfulLogin $logins) {}

    public function findByUsernameOrEmail(string $identifier): ?User
    {
        return User::where('username', $identifier)
            ->orWhere('email', $identifier)
            ->first();
    }

    public function recordLogin(User $user): void
    {
        $user->forceFill(['last_login_at' => now()])->save();
        $this->logins->execute($user);
    }
}
