<?php

namespace App\Modules\ReportsCenter\Reports\Teachers;

use App\Modules\ReportsCenter\Repositories\Contracts\TeacherActivityRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherScheduleRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\TeacherItems;
use App\Modules\ReportsCenter\Support\TeacherReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use IntlDateFormatter;

final class LessonPrepReport extends TeacherReport
{
    private const ELEMENTS = [
        'warmup' => null, 'vocabulary' => null, 'objectives' => 'objectives', 'strategies' => null,
        'resources' => 'resources', 'thinking' => null, 'closure' => null, 'flipped' => null, 'enrichment' => null,
        'homework' => 'homework', 'element_exams' => 'exams', 'activities' => 'activities',
    ];

    public function __construct(
        private TeacherReportRepository $teachers,
        private TeacherScheduleRepository $schedule,
        private TeacherActivityRepository $activity,
        private TeacherItems $items,
    ) {}

    public function filters(): array
    {
        return [
            'school_ids' => ['kind' => 'select', 'single' => true],
            'period' => ['kind' => 'period'],
        ];
    }

    public function rules(): array
    {
        return ['tab' => 'sometimes|in:daily,weekly,totals'];
    }

    public function columns(ReportFilters $filters): array
    {
        $columns = $this->teacherColumns([
            'teacher_name', 'username', 'national_id', 'school', 'subject_count' => 'number', 'weekly_period_count' => 'number',
            'added' => 'link', 'published' => 'link', 'unpublished' => 'link', 'linked_content' => 'number',
        ], ['added' => 'preps', 'published' => 'preps', 'unpublished' => 'preps']);
        foreach ([6, 7, 8] as $index) {
            $columns[$index]['drill_params'][] = 'prep_state';
            $columns[$index]['drill_values'] = ['prep_state' => $columns[$index]['key']];
        }

        return $columns;
    }

    public function rows(ReportFilters $filters): array
    {
        $teachers = $this->teachers->teachers($filters);
        $slots = $this->schedule->slots($filters, $teachers);
        if ($filters->get('tab', 'daily') === 'totals') {
            return $this->periodTotals($filters, $teachers, $slots);
        }

        $plans = $this->activity->plans($filters, $teachers);
        $today = today()->toDateString();
        $selected = CarbonImmutable::parse($filters->get('date', $today));
        $sunday = $selected->startOfWeek(CarbonInterface::SUNDAY);
        $days = collect(range(0, 4))->map(fn ($offset) => $sunday->addDays($offset));
        $byDay = $slots->groupBy('day_of_week');
        $byLesson = $plans->groupBy(fn ($plan) => "$plan->teacher_id:$plan->subject_id:$plan->class_id");
        $range = array_values($filters->schoolRanges)[0] ?? null;
        $withinTerm = fn (string $day) => $range && $day >= $range[0] && $day <= $range[1];
        $chipsByDay = $days->mapWithKeys(function (CarbonImmutable $day) use ($byDay, $byLesson, $withinTerm, $today) {
            $date = $day->toDateString();
            $slots = $withinTerm($date) ? $byDay->get($day->dayOfWeek, collect()) : collect();

            return [$date => $slots->map(function ($slot) use ($date, $today, $byLesson) {
                $plan = $byLesson->get("$slot->teacher_id:$slot->subject_id:$slot->class_id", collect())
                    ->first(fn ($item) => $item->week_start_date <= $date && $item->week_end_date >= $date);
                $state = $date > $today ? 'not_yet' : ($plan ? 'prepared' : 'unprepared');

                return [
                    'teacher_id' => $slot->teacher_id, 'subject' => $slot->subject,
                    'period' => (int) $slot->period_number, 'class' => $slot->grade.' - '.$slot->class_name.($slot->division ? ' - '.$slot->division : ''),
                    'state' => $state, 'plan' => $plan ? ($plan->lesson_title ?: ($plan->topics ? Str::limit($plan->topics, 100) : null)) : null,
                ];
            })];
        });
        $dayStats = $days->map(fn ($day) => $this->dateInfo($day) + $this->stats($chipsByDay[$day->toDateString()])
            + ['today' => $day->toDateString() === $today])->all();
        $meta = ['custom' => $filters->get('tab', 'daily'), 'days' => $dayStats, 'today' => $today,
            'selected_day' => $this->dateInfo($selected), 'week_start' => $sunday->toDateString(),
            'week_end' => $sunday->addDays(4)->toDateString()];

        if ($meta['custom'] === 'weekly') {
            return $this->weekTables($filters, $teachers, $chipsByDay, $plans, $withinTerm, $meta);
        }

        $chips = $chipsByDay->get($selected->toDateString(), collect());
        $byTeacher = $chips->groupBy('teacher_id');
        $rows = $teachers->filter(fn ($teacher) => $byTeacher->has($teacher->id))->values()->map(function ($teacher, $index) use ($byTeacher) {
            $teacherChips = $byTeacher[$teacher->id];

            return ['_id' => $teacher->id, 'row_number' => $index + 1, 'teacher_name' => $teacher->name,
                'subjects' => $teacherChips->pluck('subject')->unique()->implode('، '), 'chips' => $teacherChips->all()]
                + $this->stats($teacherChips);
        })->all();

        return $this->result($rows, [], $filters, $meta + ['stats' => $this->stats($chips), 'max_period' => $slots->max('period_number') ?? 0],
            notes: [__('reports_center.prep_formula')]);
    }

    public function drills(): array
    {
        return ['preps' => function (ReportFilters $filters, array $params) {
            abort_if(in_array($filters->get('tab'), ['daily', 'weekly'], true), 404);
            $state = Validator::make($params, ['prep_state' => 'sometimes|in:added,published,unpublished'])->validate()['prep_state'] ?? 'added';
            $options = match ($state) {
                'published' => ['prepared' => 1],
                'unpublished' => ['prepared' => 0],
                default => [],
            };

            return $this->items->listing('preps', $filters, $params, $options);
        }];
    }

    private function periodTotals(ReportFilters $filters, Collection $teachers, Collection $slots): array
    {
        $counts = $this->activity->prepTotals($filters, $teachers);
        $scheduled = $slots->groupBy('teacher_id');
        $rows = $teachers->map(function ($teacher) use ($counts, $scheduled) {
            $totals = $counts->get($teacher->id);
            $slots = $scheduled->get($teacher->id, collect());
            $added = (int) ($totals->added ?? 0);
            $published = (int) ($totals->published ?? 0);

            return [
                '_id' => $teacher->id, '_select_id' => $teacher->id, 'teacher_id' => $teacher->id,
                'teacher_name' => $teacher->name, 'username' => $teacher->username,
                'national_id' => $teacher->national_id, 'school' => $teacher->school,
                'subject_count' => $slots->pluck('subject_id')->unique()->count(), 'weekly_period_count' => $slots->count(),
                'added' => $added, 'published' => $published, 'unpublished' => $added - $published,
                'linked_content' => (int) ($totals->linked ?? 0),
            ];
        })->all();
        $columns = $this->columns($filters);

        return $this->result($rows, $columns, $filters, ['selectable' => true, 'send_kind' => 'reminder', 'selection' => 'teachers'],
            $this->totals($rows, $columns), [__('reports_center.prep_totals_note')]);
    }

    private function weekTables(ReportFilters $filters, Collection $teachers, Collection $chipsByDay, Collection $plans, callable $withinTerm, array $meta): array
    {
        $weeklyChips = $chipsByDay->flatten(1);
        $chipsByTeacher = $weeklyChips->groupBy('teacher_id');
        $plansByTeacher = $plans->groupBy('teacher_id');
        $general = $this->makeColumns([
            'weekday', 'date', 'scheduled' => 'number', 'prepared' => 'number', 'unprepared' => 'number',
            'not_yet' => 'number', 'prep_rate' => 'bar', 'unprepared_rate' => 'percent',
        ]);
        $elements = array_fill_keys(array_keys(self::ELEMENTS), 'number');
        $detailed = $this->makeColumns(['row_number', 'teacher_name', 'scheduled' => 'number',
            'prepared' => 'number', 'unprepared' => 'number', 'completion' => 'percent']);
        foreach (range(2, 5) as $i) {
            $detailed[$i]['group'] = __('reports_center.periods');
        }
        $elementColumns = array_map(fn ($col) => array_replace($col, ['group' => __('reports_center.lesson_elements')]), $this->makeColumns($elements));
        $teachersWithData = $teachers->filter(fn ($teacher) => $chipsByTeacher->has($teacher->id) || $plansByTeacher->has($teacher->id))->values();
        $details = $teachersWithData->map(function ($teacher, $index) use ($chipsByTeacher, $plansByTeacher) {
            $stats = $this->stats($chipsByTeacher->get($teacher->id, collect()));

            return ['row_number' => $index + 1, 'teacher_name' => $teacher->name, 'completion' => $stats['prep_rate']]
                + $stats + $this->elementValues($plansByTeacher->get($teacher->id, collect()));
        })->all();
        $elementStats = collect($meta['days'])->map(function ($day) use ($plans, $withinTerm) {
            $covering = $withinTerm($day['date']) ? $plans->filter(fn ($plan) => $plan->week_start_date <= $day['date']
                && $plan->week_end_date >= $day['date']) : collect();

            return $this->formatDay($day) + ['prepared_plans' => $covering->count()] + $this->elementValues($covering, true);
        })->all();
        $totalName = ['weekday' => __('reports_center.week_total')];
        $tables = [
            ['title' => __('reports_center.week_general'), 'columns' => $general,
                'rows' => array_map(fn ($day) => $this->formatDay($day) + $day, $meta['days']),
                'totals' => $totalName + $this->stats($weeklyChips)],
            ['title' => __('reports_center.week_teacher_detail'), 'columns' => [...$detailed, ...$elementColumns], 'rows' => $details],
            ['title' => __('reports_center.week_elements'), 'columns' => $this->makeColumns(
                ['weekday', 'date', 'prepared_plans' => 'number'] + array_fill_keys(array_keys(self::ELEMENTS), 'percent')),
                'rows' => $elementStats, 'totals' => $totalName + ['prepared_plans' => $plans->count()] + $this->elementValues($plans, true)],
        ];

        return $this->result($details, [], $filters, $meta + ['tables' => $tables], notes: [__('reports_center.prep_formula'), __('reports_center.prep_elements_gap')]);
    }

    private function elementValues(Collection $plans, bool $percent = false): array
    {
        $values = [];
        foreach (self::ELEMENTS as $key => $field) {
            $count = $field === null ? null : $plans->filter(fn ($plan) => trim((string) $plan->{$field}) !== '')->count();
            $values[$key] = $percent && $count !== null ? $this->rate($count, $plans->count()) : $count;
        }

        return $values;
    }

    private function stats(Collection $chips): array
    {
        $states = $chips->countBy('state');
        $prepared = $states->get('prepared', 0);
        $unprepared = $states->get('unprepared', 0);
        $total = $chips->count();

        return ['scheduled' => $total, 'prepared' => $prepared, 'unprepared' => $unprepared, 'not_yet' => $states->get('not_yet', 0),
            'prep_rate' => $this->rate($prepared, $total) ?? 0, 'unprepared_rate' => $this->rate($unprepared, $total) ?? 0];
    }

    private function dateInfo(CarbonImmutable $day): array
    {
        $hijri = null;
        if (extension_loaded('intl')) {
            $formatter = new IntlDateFormatter(app()->getLocale().'@calendar=islamic-umalqura',
                IntlDateFormatter::NONE, IntlDateFormatter::NONE, $day->getTimezone(), IntlDateFormatter::TRADITIONAL, 'dd/MM/yyyy G');
            $hijri = $formatter->format($day) ?: null;
        }

        return ['date' => $day->toDateString(), 'weekday' => $day->locale(app()->getLocale())->isoFormat('dddd'), 'hijri' => $hijri];
    }

    private function formatDay(array $day): array
    {
        return ['weekday' => $day['weekday'], 'date' => implode(' | ', array_filter([$day['hijri'], $day['date']]))];
    }
}
