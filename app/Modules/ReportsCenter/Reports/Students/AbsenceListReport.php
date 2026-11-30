<?php

namespace App\Modules\ReportsCenter\Reports\Students;

use App\Models\User;
use App\Modules\ReportsCenter\Repositories\Contracts\StudentDetailsRepository;
use App\Modules\ReportsCenter\Repositories\StudentQuery;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\StudentReport;
use Illuminate\Support\Facades\Route;

final class AbsenceListReport extends StudentReport
{
    public function __construct(private StudentDetailsRepository $details, private StudentQuery $students) {}

    public function filters(): array
    {
        return $this->placementFilters() + $this->searchFilters();
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->makeColumns(['student_name', 'grade', 'class', 'phone'] +
            (Route::has('admin.student-attendance.daily') ? ['attendance_control' => 'button'] : []));
    }

    public function rows(ReportFilters $filters): array
    {
        $hasRoute = Route::has('admin.student-attendance.daily');
        $rows = $this->details->directory($filters)->map(function (User $student) use ($hasRoute) {
            $class = $this->students->classFor($student);
            $parent = $student->parents->first(fn (User $parent) => $parent->school_id === $student->school_id);

            return [
                '_id' => $student->id,
                'student_name' => $student->name,
                'phone' => filled($student->phone) ? $student->phone : $parent?->phone,
                'attendance_control' => $hasRoute && $class ? [
                    'label' => __('reports_center.attendance_absence'),
                    'url' => route('admin.student-attendance.daily', ['class_id' => $class->id]),
                ] : null,
            ] + $this->students->placement($student);
        });

        return $this->result($rows->all(), $this->columns($filters), $filters);
    }
}
