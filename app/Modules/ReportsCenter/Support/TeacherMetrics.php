<?php

namespace App\Modules\ReportsCenter\Support;

use App\Modules\ReportsCenter\Repositories\Contracts\TeacherActivityRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherScheduleRepository;
use App\Modules\ReportsCenter\Repositories\LoginActivityQuery;
use Illuminate\Support\Collection;

final class TeacherMetrics
{
    public const WEEKLY = ['assignments', 'preps', 'plans', 'videos', 'attachments'];

    public function __construct(
        private TeacherScheduleRepository $schedule,
        private TeacherActivityRepository $activity,
        private LoginActivityQuery $logins,
    ) {}

    public function collect(ReportFilters $filters, Collection $teachers, bool $weekly, bool $detail = false): array
    {
        $kinds = $weekly ? self::WEEKLY : TeacherItems::KINDS;
        $slots = $this->schedule->slots($filters, $teachers);
        $scheduled = $slots->groupBy('teacher_id');
        $weekdays = array_map(fn ($range) => SchoolWeek::weekdays(...$range), $filters->schoolRanges);
        $items = $this->activity->metrics($filters, $teachers, array_diff($kinds, ['plans']), ! $weekly);
        if ($weekly) {
            $items['plans'] = $this->activity->prepMetrics($filters, $teachers);
        }
        $students = $weekly ? collect() : $this->activity->classStudents($filters, $slots->pluck('class_id')->unique()->values());
        $loginDays = $weekly ? collect() : $this->logins->schoolDayCounts($filters, $teachers->pluck('id')->all());

        $rows = [];
        foreach ($teachers as $teacher) {
            $teacherSlots = $scheduled->get($teacher->id, collect());
            $counts = $weekdays[$teacher->school_id];
            $teacherItems = collect($items)->map(fn ($kind) => $kind->get($teacher->id, collect()));
            $groups = $detail ? $teacherSlots->groupBy(fn ($slot) => "$slot->subject_id:$slot->section_id")->all() : ['all' => $teacherSlots];
            if ($detail) {
                foreach ($teacherItems->flatten(1) as $item) {
                    $section = $this->section($item, $teacherSlots);
                    $groups[$item->subject_id.':'.$section] ??= collect();
                }
            }
            foreach ($groups as $key => $group) {
                $groupItems = $detail ? $teacherItems->map(fn ($kind) => $kind->filter(
                    fn ($item) => $item->subject_id.':'.$this->section($item, $teacherSlots) === $key,
                )) : $teacherItems;
                $itemsInGroup = $groupItems->flatten(1);
                $classes = $group->pluck('class_id')->unique();
                $enrolled = $classes->flatMap(fn ($class) => $students->get($class, collect()))->unique('student_id');
                $subjects = $group->pluck('subject')->merge($itemsInGroup->pluck('subject'))->filter()->unique()->sort()->implode('، ');
                $grades = $group->pluck('grade')->merge($itemsInGroup->pluck('grade'))->filter()->unique()->sort()->implode('، ');
                $active = $itemsInGroup->pluck('subject_id')->filter()->unique()->count();
                $target = $group->unique(fn ($slot) => "$slot->subject_id:$slot->class_id")->count();
                $row = [
                    '_id' => $detail ? $key : $teacher->id, 'teacher_id' => $teacher->id,
                    'teacher_name' => $teacher->name, 'school' => $teacher->school, 'username' => $teacher->username,
                    'national_id' => $teacher->national_id, 'phone' => $teacher->phone, 'email' => $teacher->email,
                    'subjects' => $subjects ?: null, 'grades' => $grades ?: null,
                    'subject' => $subjects ?: null, 'grade' => $grades ?: null,
                    'class_count' => $classes->count(), 'period_count' => $group->sum(fn ($slot) => $counts[$slot->day_of_week]),
                    'active_subjects' => $active, 'student_count' => $enrolled->count(),
                    'student_login_rate' => $this->rate($enrolled->whereNotNull('logged_in')->count(), $enrolled->count()),
                    'last_login' => $teacher->last_login_at?->toDateTimeString(),
                    'teacher_login_rate' => $this->rate((int) $loginDays->get($teacher->id, 0), array_sum($counts)),
                ];
                foreach ($kinds as $kind) {
                    $values = $groupItems[$kind];
                    $column = str_replace('-', '_', $kind);
                    $row[$column] = $values->sum('item_count');
                    $row[$column.'_rate'] = $weekly ? $this->rate($row[$column], $target) : $this->rate($values->sum('responses'), $values->sum('targets'));
                }
                $rates = array_filter([$row['exams_rate'] ?? null, $row['assignments_rate'], $row['virtual_classes_rate'] ?? null], fn ($rate) => $rate !== null);
                $row['average_interaction'] = $rates ? round(array_sum($rates) / count($rates), 2) : null;
                if ($detail) {
                    [$subjectId, $sectionId] = explode(':', $key);
                    $row['subject_id'] = $subjectId ?: null;
                    $row['drill_section_id'] = $sectionId ?: null;
                    $row['unassigned_grade'] = ! $sectionId ? 1 : null;
                    $row['unassigned_subject'] = ! $subjectId ? 1 : null;
                    $row['class_ids'] = $classes->values()->all();
                }
                if ($weekly) {
                    $row['weekly_period_count'] = $row['period_count'];
                    foreach ($kinds as $kind) {
                        $row[$kind.'_target'] = $row[$kind.'_rate'];
                    }
                }
                $rows[] = $row;
            }
        }

        return array_slice($rows, 0, ReportFilters::LIMIT);
    }

    private function section(object $item, Collection $slots): ?int
    {
        if ($item->section_id !== null) {
            return (int) $item->section_id;
        }
        $sections = $slots->where('subject_id', $item->subject_id)->pluck('section_id')->unique();

        return $sections->count() === 1 ? (int) $sections->first() : null;
    }

    private function rate(int $value, int $total): ?float
    {
        return $total ? round(100 * $value / $total, 2) : null;
    }
}
