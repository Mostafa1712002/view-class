<?php

namespace App\Modules\ReportsCenter\Repositories\Contracts;

interface ScopeRepository
{
    public function schools(?int $schoolId): array;

    public function calendars(array $schoolIds): array;

    public function placementOptions(array $schoolIds): array;
}
