<?php

namespace App\Modules\ReportsCenter\Support;

use App\Modules\ReportsCenter\Repositories\Contracts\ScopeRepository;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;

final class ReportScope
{
    use HasSchoolScope;

    public function __construct(private ScopeRepository $repository) {}

    public function authorize(): void
    {
        abort_unless(auth()->user()?->canViewModule('reports'), 403);
        $this->scopedSchoolId();
    }

    public function allowedSchools(): array
    {
        return $this->repository->schools($this->scopedSchoolId());
    }
}
