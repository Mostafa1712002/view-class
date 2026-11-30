<?php

namespace App\Modules\ReportsCenter\Actions;

use App\Models\Attendance;
use App\Modules\ReportsCenter\Repositories\Contracts\AttendanceReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PrepareAttendanceMessage
{
    public function __construct(private AttendanceReportRepository $attendance) {}

    public function execute(ReportFilters $filters, array $data): Collection
    {
        return $this->attendance->messageTargets($filters, $data['kind'], $data['selection'], $data['ids'], $data['audiences'])
            ->map(function (array $target) use ($data) {
                $student = $target['student'];
                $records = $target['records'];
                $recipients = $target['recipients'];
                $tokens = [
                    '{student}' => $student->name,
                    '{date}' => $records->map(fn (Attendance $row) => $row->date->toDateString())->unique()->sort()->implode('، '),
                    '{class}' => $records->map(fn (Attendance $row) => $row->class_name.($row->class_division ? ' - '.$row->class_division : ''))
                        ->unique()->implode('، '),
                    '{status}' => $records->map(fn (Attendance $row) => $this->status($row, $data['kind']))->unique()->implode('، '),
                ];
                $subject = strtr($data['subject'], $tokens);
                $body = strtr($data['body'], $tokens);
                if (trim($subject) === '' || Str::length($subject) > 255 || trim($body) === '' || strlen($body) > 65000) {
                    throw ValidationException::withMessages(['body' => __('reports_center.invalid_message')]);
                }

                return [
                    'mail' => [
                        'school_id' => $student->school_id,
                        'related_student_id' => $student->id,
                        'subject' => $subject,
                        'body' => $body,
                    ],
                    'records' => $records->pluck('id')->all(),
                    'recipients' => $recipients->pluck('id')->all(),
                    'preview' => [
                        'student' => $student->name,
                        'recipients' => $recipients->pluck('name')->all(),
                        'tokens' => $tokens,
                    ],
                ];
            });
    }

    private function status(Attendance $record, string $kind): string
    {
        if ($kind === 'absence') {
            return $record->status === 'excused' || $record->excuse_status === 'accepted'
                ? __('reports_center.excused_status') : __('reports_center.unexcused_status');
        }

        return __("reports_center.attendance_statuses.{$record->status}");
    }
}
