<?php

namespace App\Modules\ReportsCenter\Reports\Students;

use App\Models\Attendance;
use App\Models\User;
use App\Modules\ReportsCenter\Repositories\Contracts\AttendanceReportRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\StudentDetailsRepository;
use App\Modules\ReportsCenter\Repositories\StudentQuery;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\StudentReport;
use Illuminate\Support\Facades\Validator;

final class AttendanceStatusReport extends StudentReport
{
    private const STATUSES = ['present', 'late', 'absent', 'excused'];

    public function __construct(
        private StudentDetailsRepository $details,
        private AttendanceReportRepository $attendance,
        private StudentQuery $students,
    ) {}

    public function filters(): array
    {
        return ['date' => ['kind' => 'date']] + $this->placementFilters() + [
            'status' => ['kind' => 'select', 'all' => 'all_statuses',
                'options' => array_map(fn ($status) => [
                    'value' => $status, 'label' => $this->statusLabel($status),
                ], self::STATUSES)],
        ];
    }

    public function rules(): array
    {
        return array_intersect_key(parent::rules(), $this->placementFilters()) + ['status' => 'nullable|in:'.implode(',', self::STATUSES)];
    }

    public function columns(ReportFilters $filters): array
    {
        $columns = $this->makeColumns(['row_number' => 'number', 'student', 'national_id', 'grade', 'class',
            'attendance_status' => 'badge', 'arrival', 'departure', 'attendance_source', 'notes', 'details' => 'button']);
        $columns[3]['label'] = __('reports_center.section_id');
        $columns[10] = $this->drillColumn($columns[10], 'day-records', 'student_id');

        return $columns;
    }

    public function rows(ReportFilters $filters): array
    {
        $rows = $this->details->attendanceStatus($filters)->map(fn (User $student, int $index) => [
            '_id' => $student->id,
            'student_id' => $student->id,
            'row_number' => $index + 1,
            'student' => $student->name,
            'national_id' => $student->national_id,
            'attendance_status' => $this->statusLabel($student->attendance_status),
            'arrival' => $student->arrival_time ?? $this->scanTime($student->first_scan),
            'departure' => $this->scanTime($student->last_scan),
            'attendance_source' => match ($student->first_channel) {
                'camera' => __('reports_center.qr_camera'),
                'manual' => __('reports_center.qr_manual'),
                'iot' => __('reports_center.qr_iot'),
                null => $student->attendance_status !== null ? __('reports_center.attendance_staff') : null,
                default => null,
            },
            'notes' => $student->attendance_notes,
            'details' => __('reports_center.details'),
        ] + $this->students->placement($student));

        return $this->attendanceResult($rows->all(), $this->columns($filters), $filters);
    }

    public function drills(): array
    {
        return ['day-records' => $this->dayRecords(...)];
    }

    private function dayRecords(ReportFilters $filters, array $parameters): array
    {
        $id = (int) Validator::make($parameters, ['student_id' => 'required|integer|min:1'])->validate()['student_id'];
        $student = $this->details->find($filters, $id);
        $columns = $this->makeColumns(['lesson', 'subject', 'status' => 'badge', 'teacher', 'notes']);
        $rows = [];
        if ($student) {
            $ordinals = __('reports_center.ordinals');
            $rows = $this->attendance->records($filters, $id, 'all')->map(fn (Attendance $record) => [
                '_id' => $record->id,
                'lesson' => $record->period === null ? null : __('reports_center.lesson_number', [
                    'number' => $ordinals[$record->period] ?? $record->period,
                ]),
                'subject' => $record->period === null ? null : $record->subject_name,
                'status' => $this->statusLabel($record->status),
                'teacher' => $record->teacher_name,
                'notes' => $record->notes,
            ])->all();
        }

        return $this->attendanceResult($rows, $columns, $filters, [
            'title' => $student ? __('reports_center.records_title', ['name' => $student->name]) : __('reports_center.records'),
            'subtitle' => $filters->from,
        ]);
    }

    private function statusLabel(?string $status): string
    {
        return __($status === null ? 'reports_center.unrecorded' : "reports_center.attendance_statuses.$status");
    }

    private function scanTime(?string $datetime): ?string
    {
        return $datetime === null ? null : substr($datetime, 11, 8);
    }

    private function attendanceResult(array $rows, array $columns, ReportFilters $filters, array $meta = []): array
    {
        return $this->result($rows, $columns, $filters, $meta, notes: [
            __('reports_center.attendance_note'), __('reports_center.excused_departure_gap'),
        ]);
    }
}
