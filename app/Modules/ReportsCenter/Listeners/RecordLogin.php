<?php

namespace App\Modules\ReportsCenter\Listeners;

use App\Models\User;
use App\Modules\ReportsCenter\Actions\RecordSuccessfulLogin;
use Illuminate\Auth\Events\Login;

final class RecordLogin
{
    public function __construct(private RecordSuccessfulLogin $logins) {}

    public function handle(Login $event): void
    {
        if ($event->user instanceof User && $event->user->is_active && ($event->user->status ?? 'active') === 'active') {
            $this->logins->execute($event->user);
        }
    }
}
