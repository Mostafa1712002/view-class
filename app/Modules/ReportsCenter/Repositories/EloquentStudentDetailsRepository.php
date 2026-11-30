<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Models\User;
use App\Modules\ReportsCenter\Repositories\Contracts\StudentDetailsRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentStudentDetailsRepository implements StudentDetailsRepository
{
    public function __construct(private StudentQuery $students) {}

    public function directory(ReportFilters $filters): Collection
    {
        $query = $this->students->query($filters)->with(['parents' => fn ($q) => $q
            ->where('parent_student.is_primary', true)->whereIn('users.school_id', array_keys($filters->schoolRanges))
            ->whereHas('roles', fn ($role) => $role->where('slug', 'parent'))
            ->orderBy('parent_student.id')]);

        return $this->students->withPlacement($query, $filters)->orderBy('users.name')->orderBy('users.id')
            ->limit(ReportFilters::LIMIT)->get();
    }

    public function attendanceStatus(ReportFilters $filters): Collection
    {
        $latestDay = DB::table('attendances as attendance')->join('classes as class', 'class.id', '=', 'attendance.class_id')
            ->join('sections as section', 'section.id', '=', 'class.section_id')
            ->whereNull('attendance.period')
            ->when($filters->get('section_id'), fn ($q, $id) => $q->where('section.id', $id))
            ->when($filters->get('class_id'), fn ($q, $id) => $q->where('class.id', $id))
            ->selectRaw('attendance.student_id, section.school_id, MAX(attendance.id) as attendance_id')
            ->groupBy('attendance.student_id', 'section.school_id');
        $this->students->constrainDates($latestDay, $filters, 'section.school_id', 'attendance.date');

        $rankedScans = DB::table('qr_scans')->where('result_status', '!=', 'rejected')
            ->selectRaw('student_id, school_id, scanned_at, channel,
                ROW_NUMBER() OVER (PARTITION BY school_id, student_id ORDER BY scanned_at, id) as scan_order');
        $this->students->constrainDates($rankedScans, $filters, 'school_id', 'scan_date');
        $scans = DB::query()->fromSub($rankedScans, 'scan')->groupBy('scan.student_id', 'scan.school_id')
            ->selectRaw('scan.student_id, scan.school_id, MIN(scan.scanned_at) as first_scan,
                CASE WHEN COUNT(*) >= 2 THEN MAX(scan.scanned_at) END as last_scan,
                MAX(CASE WHEN scan.scan_order = 1 THEN scan.channel END) as first_channel');

        $query = $this->students->query($filters)
            ->leftJoinSub($latestDay, 'day', fn ($join) => $join->on('day.student_id', '=', 'users.id')
                ->on('day.school_id', '=', 'users.school_id'))
            ->leftJoin('attendances as attendance', 'attendance.id', '=', 'day.attendance_id')
            ->leftJoinSub($scans, 'scans', fn ($join) => $join->on('scans.student_id', '=', 'users.id')
                ->on('scans.school_id', '=', 'users.school_id'))
            ->when($filters->get('status'), fn ($q, $status) => $q->where('attendance.status', $status))
            ->orderBy('users.name')->orderBy('users.id')->limit(ReportFilters::LIMIT);

        return $this->students->withPlacement($query, $filters)->get([
            'users.*', 'attendance.status as attendance_status', 'attendance.arrival_time',
            'attendance.notes as attendance_notes', 'scans.first_scan', 'scans.last_scan', 'scans.first_channel',
        ]);
    }

    public function behavior(ReportFilters $filters): Collection
    {
        $records = DB::table('behavior_records as record')->whereNull('record.deleted_at')->where('record.scope', 'student')
            ->joinSub($this->students->query($filters)->select('users.id', 'users.name', 'users.school_id'), 'student',
                fn ($join) => $join->on('student.id', '=', 'record.subject_user_id')->on('student.school_id', '=', 'record.school_id'))
            ->leftJoin('behaviors as behavior', fn ($join) => $join->on('behavior.id', '=', 'record.behavior_id')
                ->where(fn ($q) => $q->whereColumn('behavior.school_id', 'record.school_id')->orWhereNull('behavior.school_id')))
            ->leftJoin('behavior_actions as action', fn ($join) => $join->on('action.id', '=', 'record.behavior_action_id')
                ->where(fn ($q) => $q->whereColumn('action.school_id', 'record.school_id')->orWhereNull('action.school_id')))
            ->leftJoin('users as recorder', fn ($join) => $join->on('recorder.id', '=', 'record.recorded_by')
                ->on('recorder.school_id', '=', 'record.school_id')->whereNull('recorder.deleted_at'));
        $this->students->constrainDates($records, $filters, 'record.school_id', 'record.created_at', true);
        $rows = $records->orderByDesc('record.created_at')->orderByDesc('record.id')->limit(ReportFilters::LIMIT)
            ->get(['record.*', 'student.name as student_name', 'behavior.name as behavior_name',
                'action.description as action_name', 'recorder.name as recorder_name']);

        $query = $this->students->query($filters)->whereIntegerInRaw('users.id', $rows->pluck('subject_user_id')->unique()->all());
        $placements = $this->students->withPlacement($query, $filters)->get()
            ->mapWithKeys(fn (User $student) => [$student->id => $this->students->placement($student)]);

        return $rows->map(fn ($row) => (array) $row + ($placements[$row->subject_user_id] ?? []));
    }

    public function find(ReportFilters $filters, int $studentId): ?User
    {
        return $this->students->withPlacement($this->students->query($filters), $filters)->find($studentId);
    }
}
