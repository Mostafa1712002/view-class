<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Models\ClassRoom;
use App\Models\User;
use App\Modules\Gamification\Support\ClassStudents;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

final class StudentQuery
{
    public function query(ReportFilters $filters): Builder
    {
        $query = User::query()->whereIn('users.school_id', array_keys($filters->schoolRanges))
            ->whereHas('roles', fn ($role) => $role->where('slug', 'student'));

        foreach (['name', 'national_id', 'username'] as $field) {
            if (($value = $filters->get($field)) !== null) {
                $query->whereLike("users.$field", "%$value%");
            }
        }

        return $query
            ->when($filters->get('academic_id') !== null, fn ($q) => $q
                ->whereExists(fn ($p) => $p->selectRaw('1')->from('student_profiles')
                    ->whereColumn('student_profiles.user_id', 'users.id')
                    ->whereLike('student_profiles.academic_id', '%'.$filters->get('academic_id').'%')))
            ->when($filters->get('hide_inactive'), fn ($q) => $q->where('users.is_active', true)->where('users.status', 'active'))
            ->when($filters->get('section_id'), function ($q, $id) {
                $q->whereExists(fn ($section) => $section->selectRaw('1')->from('sections')
                    ->where('id', $id)->whereColumn('sections.school_id', 'users.school_id'));
                ClassStudents::inSection($q, (int) $id);
            })
            ->when($filters->get('class_id'), function ($q, $id) use ($filters) {
                $q->whereExists(fn ($class) => $class->selectRaw('1')->from('classes')
                    ->join('sections', 'sections.id', '=', 'classes.section_id')
                    ->where('classes.id', $id)->whereColumn('sections.school_id', 'users.school_id')
                    ->when($filters->get('section_id'), fn ($q, $section) => $q->where('sections.id', $section)));
                ClassStudents::constrain($q, [(int) $id]);
            });
    }

    public function withPlacement(Builder $query, ReportFilters $filters): Builder
    {
        $schools = array_keys($filters->schoolRanges);
        $sectionScope = fn ($q) => $q->whereIn('school_id', $schools);
        $classScope = fn ($q) => $q->whereHas('section', $sectionScope)->with('section:id,name,school_id');

        return $query->with(['section' => $sectionScope, 'classRoom' => $classScope, 'enrolledClasses' => $classScope]);
    }

    public function placement(User $student): array
    {
        $class = $this->classFor($student);
        $section = $student->section?->school_id === $student->school_id ? $student->section : null;

        return ClassStudents::placement($student->newInstance()
            ->setRelation('classRoom', $class)->setRelation('enrolledClasses', collect())->setRelation('section', $section));
    }

    public function classFor(User $student): ?ClassRoom
    {
        $home = $student->classRoom;
        if ($home && $home->section?->school_id === $student->school_id) {
            return $home;
        }

        return $student->enrolledClasses->first(fn ($class) => $class->section?->school_id === $student->school_id);
    }

    public function constrainDates(Builder|QueryBuilder $query, ReportFilters $filters, string $school, string|Expression $date, bool $timestamp = false): void
    {
        $ranges = [];
        foreach ($filters->schoolRanges as $id => [$from, $to]) {
            $ranges["$from/$to"][] = $id;
        }

        if ($ranges === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function ($q) use ($ranges, $school, $date, $timestamp) {
            foreach ($ranges as $range => $schools) {
                [$from, $to] = explode('/', $range);
                $q->orWhere(fn ($part) => $part->whereIn($school, $schools)
                    ->whereBetween($date, $timestamp ? [$from.' 00:00:00', $to.' 23:59:59'] : [$from, $to]));
            }
        });
    }
}
