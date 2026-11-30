<?php

namespace App\Modules\ReportsCenter\Controllers;

use App\Modules\ReportsCenter\Catalog\ReportCatalog;
use App\Modules\ReportsCenter\Reports\Contracts\PickerReport;
use App\Modules\ReportsCenter\Reports\Contracts\Report;
use App\Modules\ReportsCenter\Reports\Teachers\LessonPrepReport;
use App\Modules\ReportsCenter\Repositories\Contracts\ScopeRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\ReportScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class ReportsCenterController
{
    public function __construct(
        private ReportCatalog $catalog,
        private ReportScope $scope,
        private ScopeRepository $schools,
    ) {}

    public function landing(string $audience): View
    {
        $this->scope->authorize();
        $groups = $this->catalog->groups($audience);
        $count = array_sum(array_map(fn ($group) => count($group['cards']), $groups));

        return view('reports-center.landing', compact('audience', 'groups', 'count'));
    }

    public function show(string $audience, string $report): View
    {
        $this->scope->authorize();
        $card = $this->catalog->find($audience, $report);
        $group = $this->catalog->groups($audience)[$card['group']];
        $filters = $card['ready'] ? $this->report($audience, $report)->filters() : [];
        $options = [];

        if ($filters !== []) {
            $allowed = $this->scope->allowedSchools();
            if (isset($filters['section_id']) || isset($filters['class_id'])) {
                $options = $this->schools->placementOptions(array_keys($allowed));
            }
            $options['school_ids'] = collect($allowed)->map(fn ($label, $id) => [
                'value' => $id, 'label' => $label,
            ])->values()->all();
        }

        return view('reports-center.report', compact('audience', 'report', 'card', 'group', 'filters', 'options'));
    }

    public function data(Request $request, string $audience, string $report): JsonResponse
    {
        $this->scope->authorize();
        $handler = $this->report($audience, $report);

        $postedSelection = $request->isMethod('POST');
        abort_if($postedSelection && ! ($handler instanceof PickerReport), 405);
        $input = $postedSelection ? $request->input() : $request->query();

        return response()->json($handler->rows($this->filters($input, $handler)));
    }

    public function picker(Request $request, string $audience, string $report): JsonResponse
    {
        $this->scope->authorize();
        $handler = $this->report($audience, $report);
        abort_unless($handler instanceof PickerReport, 404);

        return response()->json($handler->picker($this->filters($request->query(), $handler)));
    }

    public function drill(Request $request, string $audience, string $report, string $drill): JsonResponse
    {
        $this->scope->authorize();
        $handler = $this->report($audience, $report);
        $execute = $handler->drills()[$drill] ?? abort(404);

        $params = $request->query();
        if ($handler instanceof LessonPrepReport) {
            $params += ['tab' => 'totals'];
        }

        return response()->json($execute($this->filters($params, $handler), $params));
    }

    private function report(string $audience, string $report): Report
    {
        $card = $this->catalog->find($audience, $report);
        abort_unless($card['ready'], 404);

        return app($card['handler']);
    }

    private function filters(array $input, Report $report): ReportFilters
    {
        $schools = $this->scope->allowedSchools();

        $definitions = $report->filters();
        $timeless = ! isset($definitions['period']) && ! isset($definitions['date']);
        if (! isset($definitions['period'])) {
            unset($input['period'], $input['from'], $input['to']);
        }
        if (isset($definitions['date']['period'])) {
            $input['period'] = $definitions['date']['period'];
        }
        if ($report instanceof LessonPrepReport
            && in_array($input['tab'] ?? 'daily', ['daily', 'weekly'], true)) {
            $input['period'] = 'weekly';
        }
        if ($timeless) {
            unset($input['date']);
        }

        $schoolFilter = $definitions['school_ids'] ?? [];
        $type = $input['type'] ?? $definitions['type']['default'] ?? null;
        if (in_array($type, $schoolFilter['except'] ?? [], true)) {
            unset($input['school_ids']);
        } elseif ($schoolFilter['single'] ?? false) {
            if (! array_key_exists('school_ids', $input) && ! ($schoolFilter['optional'] ?? false) && $schools !== []) {
                $input['school_ids'] = [array_key_first($schools)];
            }
        }

        return ReportFilters::resolve($input, $schools, $timeless ? [] : $this->schools->calendars(array_keys($schools)),
            $report->rules(), $schoolFilter['single'] ?? false);
    }
}
