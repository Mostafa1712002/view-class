<?php

namespace App\Modules\ReportsCenter\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Validator;

final readonly class ReportFilters
{
    public const LIMIT = 5000;

    public function __construct(
        public array $values,
        public array $schoolRanges,
        public string $from,
        public string $to,
        public array $notes,
    ) {}

    public static function resolve(array $input, array $schools, array $calendars, array $rules, bool $singleSchool = false): self
    {
        $values = Validator::make($input, $rules + [
            'period' => 'sometimes|in:daily,weekly,monthly,custom',
            'date' => 'nullable|date_format:Y-m-d',
            'from' => 'required_if:period,custom|nullable|date_format:Y-m-d',
            'to' => 'required_if:period,custom|nullable|date_format:Y-m-d|after_or_equal:from',
            'school_ids' => 'sometimes|array',
            'school_ids.*' => 'integer|min:0',
        ])->validate();
        $date = CarbonImmutable::parse($values['date'] ?? today()->toDateString());
        $sunday = $date->startOfWeek(CarbonInterface::SUNDAY);
        [$from, $to] = match ($values['period'] ?? 'daily') {
            'weekly' => [$sunday->toDateString(), $sunday->addDays(4)->toDateString()],
            'monthly' => [$date->startOfMonth()->toDateString(), $date->endOfMonth()->toDateString()],
            'custom' => [$values['from'], $values['to']],
            default => [$date->toDateString(), $date->toDateString()],
        };

        $schoolIds = array_keys($schools);
        if (array_key_exists('school_ids', $values)) {
            $schoolIds = array_intersect($schoolIds, $values['school_ids']);
            if ($singleSchool) {
                $schoolIds = array_slice($schoolIds, 0, 1);
            }
        }

        $ranges = [];
        $notes = [];
        foreach ($schoolIds as $id) {
            $calendar = $calendars[$id] ?? null;
            $start = $calendar ? max($from, $calendar[0]) : $from;
            $end = $calendar ? min($to, $calendar[1]) : $to;
            if ($start !== $from || $end !== $to) {
                $notes[] = $start <= $end
                    ? __('reports_center.clamped', ['from' => $start, 'to' => $end])
                    : __('reports_center.outside_term', ['from' => $calendar[0], 'to' => $calendar[1]]);
            }
            if ($start <= $end) {
                $ranges[$id] = [$start, $end];
            }
        }

        return new self(
            $values,
            $ranges,
            $ranges === [] ? $from : min(array_column($ranges, 0)),
            $ranges === [] ? $to : max(array_column($ranges, 1)),
            array_values(array_unique($notes)),
        );
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function daily(): bool
    {
        return $this->get('period', 'daily') === 'daily';
    }
}
