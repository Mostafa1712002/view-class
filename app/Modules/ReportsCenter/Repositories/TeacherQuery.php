<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Models\User;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final class TeacherQuery
{
    public function query(ReportFilters $filters): Builder
    {
        $query = User::query()
            ->whereIntegerInRaw('users.school_id', array_keys($filters->schoolRanges))
            ->whereHas('roles', fn ($role) => $role->where('slug', 'teacher'));

        foreach (['name', 'national_id', 'username'] as $field) {
            if (($value = $filters->get($field)) !== null) {
                $query->whereLike("users.$field", "%$value%");
            }
        }
        if (($ids = $filters->get('teacher_ids')) !== null) {
            $query->whereIntegerInRaw('users.id', $ids);
        }
        if ($filters->get('section_id') || $filters->get('class_id')) {
            $query->whereExists($this->schedule($filters)->selectRaw('1')
                ->whereColumn('section.school_id', 'users.school_id')
                ->whereRaw('COALESCE(slot.substitute_teacher_id, slot.teacher_id) = users.id'));
        }

        return $query;
    }

    public function named(ReportFilters $filters): Builder
    {
        return $this->query($filters)->join('schools', 'schools.id', '=', 'users.school_id')
            ->whereNull('schools.deleted_at')->select('users.*')
            ->selectRaw("COALESCE(NULLIF(schools.name_ar, ''), schools.name) as school");
    }

    public function schedule(ReportFilters $filters): QueryBuilder
    {
        return DB::table('schedule_periods as slot')->join('schedules as schedule', 'schedule.id', '=', 'slot.schedule_id')
            ->join('classes as classroom', 'classroom.id', '=', 'schedule.class_id')
            ->join('sections as section', 'section.id', '=', 'classroom.section_id')
            ->where('schedule.is_active', true)->whereBetween('slot.day_of_week', [0, 4])
            ->whereIntegerInRaw('section.school_id', array_keys($filters->schoolRanges))
            ->when($filters->get('section_id'), fn ($q, $id) => $q->where('section.id', $id))
            ->when($filters->get('class_id'), fn ($q, $id) => $q->where('classroom.id', $id));
    }
}
