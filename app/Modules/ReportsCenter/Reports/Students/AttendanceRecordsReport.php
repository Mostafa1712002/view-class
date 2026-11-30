<?php

namespace App\Modules\ReportsCenter\Reports\Students;

use App\Models\Attendance;
use App\Modules\ReportsCenter\Repositories\Contracts\AttendanceReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\StudentReport;
use Illuminate\Support\Facades\Validator;

abstract class AttendanceRecordsReport extends StudentReport
{
    protected const KIND = 'absence';

    public function __construct(protected AttendanceReportRepository $attendance) {}

    public function filters(): array
    {
        return ['period' => ['kind' => 'period']] + $this->placementFilters() + [
            'type' => ['kind' => 'segments', 'label' => static::KIND.'_type', 'default' => 'period', 'options' => [
                ['value' => 'day', 'label' => __('reports_center.'.static::KIND.'_day')],
                ['value' => 'period', 'label' => __('reports_center.'.static::KIND.'_period')],
            ]],
        ] + $this->searchFilters() + ['hide_inactive' => ['kind' => 'checkbox', 'advanced' => true]];
    }

    public function rules(): array
    {
        return parent::rules() + [
            'type' => 'sometimes|in:day,period',
            'hide_inactive' => 'sometimes|boolean',
        ];
    }

    public function columns(ReportFilters $filters): array
    {
        $student = $this->makeColumns(['name', 'grade', 'class']);
        if ($filters->daily()) {
            return array_merge($student, $this->makeColumns([
                'subject', 'lesson', 'teacher', 'date' => 'date', 'excused' => 'badge', 'notes',
            ]));
        }

        $type = $filters->get('type', 'period');
        $columns = $this->makeColumns(static::KIND === 'presence'
            ? ['total_count' => 'link']
            : ['excused_count' => 'number', 'unexcused_count' => 'number', 'total_count' => 'link']);
        foreach ($columns as &$column) {
            $key = $column['key'];
            $labelType = __('reports_center.'.static::KIND.'_'.$type);
            if (static::KIND === 'late' && $type === 'day' && $key !== 'total_count') {
                $labelType = __('reports_center.late_full_day');
            }
            $column['label'] = static::KIND === 'presence'
                ? __("reports_center.presence_{$type}_count")
                : __("reports_center.$key", ['type' => $labelType]);
            if ($key === 'total_count') {
                $column = $this->drillColumn($column, 'records', 'student_id');
            }
        }
        unset($column);

        return array_merge($student, $columns);
    }

    public function rows(ReportFilters $filters): array
    {
        $records = $filters->daily()
            ? $this->attendance->records($filters, kind: static::KIND)
            : $this->attendance->counts($filters, static::KIND);
        $placements = $this->attendance->placements($records->pluck('student_id'), $filters);
        $rows = $records->map(function (Attendance $record) use ($filters, $placements) {
            $placement = $placements[$record->student_id] ?? ['grade' => null, 'class' => null];
            $student = ['student_id' => $record->student_id, 'name' => $record->student_name] + $placement;
            if ($filters->daily()) {
                $student['class'] = $record->class_name.($record->class_division ? ' - '.$record->class_division : '');

                return $student + $this->recordRow($record);
            }

            $totals = ['total_count' => (int) $record->total];
            if (static::KIND !== 'presence') {
                $totals += [
                    'excused_count' => (int) $record->excused,
                    'unexcused_count' => (int) ($record->total - $record->excused),
                ];
            }

            return $student + $totals + [
                '_id' => "student-{$record->student_id}",
                '_select_id' => $record->student_id,
            ];
        })->all();

        return $this->result($rows, $this->columns($filters), $filters,
            $this->selection($filters->daily() ? 'records' : 'students'), notes: [__('reports_center.attendance_note')]);
    }

    public function drills(): array
    {
        return ['records' => $this->records(...)];
    }

    private function records(ReportFilters $filters, array $parameters): array
    {
        $studentId = (int) Validator::make($parameters, ['student_id' => 'required|integer|min:1'])->validate()['student_id'];
        $records = $this->attendance->records($filters, $studentId, static::KIND);
        $placement = $this->attendance->placements($records->pluck('student_id'), $filters)->get($studentId);
        $columns = $this->makeColumns(static::KIND === 'all'
            ? ['date' => 'date', 'weekday', 'lesson', 'subject', 'status' => 'badge', 'teacher', 'excused' => 'badge', 'notes']
            : ['date' => 'date', 'weekday', 'lesson', 'subject', 'excused' => 'badge', 'notes']);
        $rows = $records->map(fn (Attendance $record) => $this->recordRow($record))->all();

        return $this->result($rows, $columns, $filters, [
            'title' => $placement ? __('reports_center.records_title', ['name' => $records->first()->student_name]) : __('reports_center.records'),
            'subtitle' => $placement ? implode(' · ', array_filter([
                implode(' / ', array_filter($placement)),
                __('reports_center.date_range', ['from' => $filters->from, 'to' => $filters->to]),
            ])) : null,
        ] + $this->selection('records'), notes: [__('reports_center.attendance_note')]);
    }

    private function selection(string $selection): array
    {
        return static::KIND === 'all' ? [] : [
            'selectable' => true,
            'send_kind' => static::KIND,
            'selection' => $selection,
        ];
    }

    private function recordRow(Attendance $record): array
    {
        $ordinals = __('reports_center.ordinals');
        $excused = $record->status === 'excused' || $record->excuse_status === 'accepted';
        $row = [
            '_id' => "attendance-{$record->id}",
            'date' => $record->date->toDateString(),
            'weekday' => $record->date->locale(app()->getLocale())->translatedFormat('l'),
            'lesson' => $record->period === null ? null : __('reports_center.lesson_number', [
                'number' => $ordinals[$record->period] ?? $record->period,
            ]),
            'subject' => $record->period === null ? null : $record->subject_name,
            'teacher' => $record->teacher_name,
            'excused' => $excused ? __('reports_center.yes') : __('reports_center.no'),
            'notes' => $record->notes,
        ];

        return $row + (static::KIND === 'all'
            ? ['status' => __("reports_center.attendance_statuses.{$record->status}")]
            : ['_select_id' => $record->id]);
    }
}
