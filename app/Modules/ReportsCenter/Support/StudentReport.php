<?php

namespace App\Modules\ReportsCenter\Support;

use App\Modules\ReportsCenter\Reports\Contracts\Report;

abstract class StudentReport extends ReportDefinition implements Report
{
    public function drills(): array
    {
        return [];
    }

    public function filters(): array
    {
        return ['period' => ['kind' => 'period']] + $this->placementFilters() + $this->searchFilters();
    }

    public function rules(): array
    {
        return [
            'section_id' => 'nullable|integer|min:1',
            'class_id' => 'nullable|integer|min:1',
            'name' => 'nullable|string|max:255',
            'national_id' => 'nullable|string|max:255',
            'username' => 'nullable|string|max:255',
            'academic_id' => 'nullable|string|max:255',
        ];
    }

    protected function searchFilters(): array
    {
        return array_fill_keys(['name', 'national_id', 'username', 'academic_id'], ['kind' => 'search', 'advanced' => true]);
    }
}
