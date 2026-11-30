<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Modules\ReportsCenter\Repositories\Contracts\TeacherScheduleRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\SchoolWeek;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentTeacherScheduleRepository implements TeacherScheduleRepository
{
    public function __construct(private TeacherQuery $teachers, private StudentQuery $dates) {}

    public function slots(ReportFilters $filters, Collection $teachers): Collection
    {
        $slots = $this->teachers->schedule($filters)
            ->joinSub($this->teachers->query($filters)->whereIntegerInRaw('users.id', $teachers->pluck('id')->all())
                ->select('users.id', 'users.school_id'), 'owner', fn ($join) => $join
                ->on('owner.id', '=', DB::raw('COALESCE(slot.substitute_teacher_id, slot.teacher_id)'))
                ->on('owner.school_id', '=', 'section.school_id'))
            ->join('subjects as subject', fn ($join) => $join->on('subject.id', '=', 'slot.subject_id')
                ->where(fn ($q) => $q->whereColumn('subject.school_id', 'section.school_id')->orWhereNull('subject.school_id')));
        $group = ['owner.id', 'section.school_id', 'slot.subject_id', 'subject.name', 'section.id', 'section.name',
            'classroom.id', 'classroom.name', 'classroom.division', 'slot.day_of_week', 'slot.period_number'];

        return $slots->selectRaw('owner.id as teacher_id, section.school_id, slot.subject_id, subject.name as subject,
                section.id as section_id, section.name as grade, classroom.id as class_id, classroom.name as class_name,
                classroom.division, slot.day_of_week, slot.period_number')
            ->groupBy($group)->orderBy('slot.period_number')->orderBy('classroom.id')->get();
    }

    public function recording(ReportFilters $filters, Collection $teachers): array
    {
        $today = today()->toDateString();
        $weekdays = array_map(fn ($range) => SchoolWeek::weekdays($range[0], min($range[1], $today)), $filters->schoolRanges);
        $records = DB::table('attendances as attendance')
            ->join('classes as classroom', 'classroom.id', '=', 'attendance.class_id')
            ->join('sections as section', 'section.id', '=', 'classroom.section_id')
            ->whereNotNull('attendance.period')->where('attendance.date', '<=', $today);
        $this->dates->constrainDates($records, $filters, 'section.school_id', 'attendance.date');
        $weekday = DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%w', attendance.date) AS INTEGER)" : 'DAYOFWEEK(attendance.date) - 1';
        $marked = $records->select('attendance.class_id', 'attendance.period')->selectRaw("$weekday as weekday")
            ->selectRaw('COUNT(DISTINCT attendance.date) as recorded')
            ->groupBy('attendance.class_id', 'attendance.period')->groupByRaw($weekday)->get()
            ->keyBy(fn ($row) => "$row->class_id:$row->period:$row->weekday");

        $totals = [];
        foreach ($this->slots($filters, $teachers) as $slot) {
            $key = "$slot->class_id:$slot->period_number:$slot->day_of_week";
            $totals[$slot->teacher_id]['scheduled'] = ($totals[$slot->teacher_id]['scheduled'] ?? 0)
                + $weekdays[$slot->school_id][$slot->day_of_week];
            $totals[$slot->teacher_id]['recorded'] = ($totals[$slot->teacher_id]['recorded'] ?? 0)
                + ($marked[$key]->recorded ?? 0);
        }

        return $totals;
    }
}
