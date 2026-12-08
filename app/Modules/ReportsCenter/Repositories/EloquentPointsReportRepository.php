<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Models\User;
use App\Modules\ReportsCenter\Repositories\Contracts\PointsReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Support\PlatformCalendar;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentPointsReportRepository implements PointsReportRepository
{
    public function __construct(private StudentQuery $students) {}

    public function calendars(ReportFilters $filters): array
    {
        $candidates = DB::table('academic_years as year')
            ->where(fn (Builder $owner) => $owner->whereIn('year.school_id', array_keys($filters->schoolRanges))
                ->when(PlatformCalendar::enabled(), fn (Builder $query) => $query->orWhereNull('year.school_id')))
            ->where(fn (Builder $candidate) => $candidate->where('year.is_current', true)
                ->orWhereExists(fn (Builder $term) => $term->selectRaw('1')->from('academic_terms')
                    ->whereColumn('academic_terms.academic_year_id', 'year.id')->where('academic_terms.is_current', true)))
            ->orderByDesc('year.is_current')->orderByDesc('year.start_date')->orderByDesc('year.id')
            ->get(['year.id', 'year.school_id', 'year.start_date', 'year.end_date']);
        $years = $candidates->unique('school_id')->keyBy('school_id');

        $terms = DB::table('academic_terms as term')->join('academic_years as year', 'year.id', '=', 'term.academic_year_id')
            ->whereIntegerInRaw('year.id', $candidates->pluck('id')->all())
            ->where(fn (Builder $terms) => $terms->whereIntegerInRaw('year.id', $years->pluck('id')->all())
                ->orWhere('term.is_current', true))
            ->orderByDesc('year.is_current')->orderByDesc('term.start_date')->orderByDesc('term.id')
            ->get(['term.*', 'year.school_id']);
        $termsByYear = $terms->groupBy('academic_year_id');
        $currentTerms = $terms->where('is_current', true)->unique('school_id')->keyBy('school_id');

        if (PlatformCalendar::enabled() && ($platform = $years->pull(''))) {
            foreach (array_keys($filters->schoolRanges) as $schoolId) {
                if (! $years->has($schoolId)) {
                    $years->put($schoolId, $platform);
                }
            }
        }

        return $years->map(fn ($year) => [
            'year' => $year,
            'terms' => $termsByYear->get($year->id, collect())->sortBy([
                ['sort_order', 'asc'], ['start_date', 'asc'], ['id', 'asc'],
            ]),
            'current_term' => $currentTerms->get($year->school_id),
        ])->all();
    }

    public function students(ReportFilters $filters, array $calendars, string $type): Collection
    {
        $termCalendars = match ($type) {
            'grades' => collect($calendars)->map(fn (array $calendar) => collect([$calendar['current_term']])->filter())->all(),
            'school' => collect($calendars)->map(fn (array $calendar) => $calendar['terms'])->all(),
            default => [],
        };
        $terms = collect($termCalendars)->flatten(1)->unique('id');
        $scores = $this->scores($filters, $calendars, $termCalendars);
        $calendarSchools = array_keys($calendars);
        $schoolList = implode(',', array_fill(0, count($calendarSchools), '?'));
        $yearPoints = $calendarSchools
            ? "CASE WHEN users.school_id IN ($schoolList) THEN COALESCE(scores.year_points, 0) END"
            : 'NULL';

        $students = $this->students->query($filters)
            ->join('schools', 'schools.id', '=', 'users.school_id')->whereNull('schools.deleted_at')
            ->leftJoinSub($scores, 'scores', fn ($join) => $join
                ->on('scores.user_id', '=', 'users.id')->on('scores.school_id', '=', 'users.school_id'))
            ->select('users.*', 'schools.name_ar as school_name_ar', 'schools.name as school_name')
            ->selectRaw("$yearPoints as year_points", $calendarSchools)
            ->orderByDesc('year_points')->orderBy('users.name')->orderBy('users.id');

        foreach ($terms as $term) {
            $students->addSelect('scores.term_'.$term->id);
        }
        if ($type !== 'grades') {
            $students->limit(ReportFilters::LIMIT);
        }
        if (in_array($type, ['grades', 'school'], true)) {
            $this->students->withPlacement($students, $filters);
        }

        return $students->get()->map(function (User $student) use ($calendars, $type) {
            $calendar = $calendars[$student->school_id] ?? null;
            $row = [
                '_id' => $student->id,
                'student' => $student->name,
                'school' => $student->school_name_ar ?: $student->school_name,
                'national_id' => $student->national_id,
                'year_points' => $student->year_points === null ? null : (int) $student->year_points,
            ];

            if (in_array($type, ['grades', 'school'], true)) {
                $row += $this->students->placement($student);
            }
            if ($type === 'grades') {
                $term = $calendar['current_term'] ?? null;
                $row['term_points'] = $term && $term->start_date && $term->end_date
                    ? (int) $student->getAttribute('term_'.$term->id) : null;
            }
            if ($type === 'school') {
                foreach ($calendar['terms'] ?? [] as $term) {
                    $row['term_'.$term->id] = $term->start_date && $term->end_date
                        ? (int) $student->getAttribute('term_'.$term->id) : null;
                }
            }

            return $row;
        });
    }

    public function classes(ReportFilters $filters, array $calendars): Collection
    {
        $users = $this->students->query($filters);
        $home = (clone $users)->whereNotNull('users.class_room_id')
            ->select('users.id as student_id', 'users.school_id', 'users.class_room_id as class_id');
        $enrolled = (clone $users)->join('class_student', 'class_student.student_id', '=', 'users.id')
            ->select('users.id as student_id', 'users.school_id', 'class_student.class_id');

        return DB::query()->fromSub($home->union($enrolled), 'members')
            ->join('classes', 'classes.id', '=', 'members.class_id')
            ->join('sections', fn ($join) => $join->on('sections.id', '=', 'classes.section_id')
                ->on('sections.school_id', '=', 'members.school_id'))
            ->leftJoinSub($this->scores($filters, $calendars), 'scores', fn ($join) => $join
                ->on('scores.user_id', '=', 'members.student_id')->on('scores.school_id', '=', 'members.school_id'))
            ->select('classes.id', 'classes.name', 'classes.division', 'sections.name as grade', 'members.school_id')
            ->selectRaw('AVG(COALESCE(scores.year_points, 0)) as average_points')
            ->groupBy('classes.id', 'classes.name', 'classes.division', 'sections.name', 'members.school_id')
            ->orderByDesc('average_points')->orderBy('grade')->orderBy('classes.id')
            ->limit(ReportFilters::LIMIT)->get()
            ->map(fn ($class) => [
                '_id' => $class->id,
                'class' => $class->grade.' / '.$class->name.($class->division ? ' - '.$class->division : ''),
                'average_points' => isset($calendars[$class->school_id]) ? round((float) $class->average_points, 1) : null,
            ]);
    }

    private function scores(ReportFilters $filters, array $calendars, array $termCalendars = []): Builder
    {
        $ranges = collect($calendars)->map(fn (array $calendar) => [
            $calendar['year']->start_date, $calendar['year']->end_date,
        ])->all();
        $scores = DB::table('point_transactions')->select('school_id', 'user_id')->groupBy('school_id', 'user_id');
        $yearTotal = 'SUM(points)';
        $yearBindings = [];
        if ($termCalendars !== []) {
            $yearConditions = [];
            foreach ($ranges as $school => [$from, $to]) {
                $yearConditions[] = '(school_id = ? AND created_at BETWEEN ? AND ?)';
                array_push($yearBindings, $school, $from.' 00:00:00', $to.' 23:59:59');
            }
            $yearTotal = 'SUM(CASE WHEN '.implode(' OR ', $yearConditions).' THEN points ELSE 0 END)';

            $termSchools = [];
            foreach ($termCalendars as $school => $terms) {
                foreach ($terms as $term) {
                    $termSchools[$term->id]['term'] = $term;
                    $termSchools[$term->id]['schools'][] = $school;
                    if ($term->start_date && $term->end_date) {
                        $ranges[$school] = [min($ranges[$school][0], $term->start_date), max($ranges[$school][1], $term->end_date)];
                    }
                }
            }
            foreach ($termSchools as $termId => ['term' => $term, 'schools' => $schools]) {
                $column = 'term_'.(int) $termId;
                if (! $term->start_date || ! $term->end_date) {
                    $scores->selectRaw("NULL as $column");

                    continue;
                }
                $placeholders = implode(',', array_fill(0, count($schools), '?'));
                $scores->selectRaw("SUM(CASE WHEN school_id IN ($placeholders) AND created_at BETWEEN ? AND ? THEN points ELSE 0 END) as $column", [
                    ...$schools, $term->start_date.' 00:00:00', $term->end_date.' 23:59:59',
                ]);
            }
        }
        $periods = new ReportFilters($filters->values, $ranges, $filters->from, $filters->to, $filters->notes);
        $this->students->constrainDates($scores, $periods, 'school_id', 'created_at', true);

        return $scores->selectRaw("$yearTotal as year_points", $yearBindings);
    }
}
