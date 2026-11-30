<?php

namespace App\Modules\ReportsCenter\Repositories\Contracts;

interface PreferenceRepository
{
    public function get(int $userId, string $key): mixed;

    public function put(int $userId, string $key, string $json): void;
}
