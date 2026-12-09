<?php

namespace App\Modules\QuestionBanks\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

final class AwwalPlusQuestionSyncController extends Controller
{
    public function index(Request $request, QuestionBankRepository $banks): View
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        abort_unless(config('awwal_plus.sync'), 404);

        $labels = __('question_banks.awwal_plus_sync.labels');
        $rules = [];
        foreach ($labels as $field => $options) {
            $rules[$field] = ['nullable', 'string', Rule::in(array_keys($options))];
        }
        $filters = $request->validate($rules);
        $summary = Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY, []);
        $lastRun = $summary['questions'] ?? null;
        $importedAt = Cache::get(AwwalPlusQuestionSync::IMPORTED_AT_KEY);

        return view('admin.question-banks.awwal-plus-sync', [
            'labels' => $labels,
            'filters' => $filters,
            'counts' => $banks->awwalPlusQuestionCounts(),
            'links' => $banks->paginateAwwalPlusQuestions($filters),
            'lastRun' => $lastRun,
            'lastRunTime' => $lastRun['time'] ?? (isset($lastRun['imported']) ? $importedAt : ($summary['time'] ?? null)),
            'importedAt' => $importedAt,
        ]);
    }

    public function run(Request $request, AwwalPlusSubjectSync $sync): RedirectResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        abort_unless(config('awwal_plus.sync'), 404);

        $response = redirect()->route('admin.question-banks.awwal-plus-sync');
        try {
            $counts = $sync->pull(withSkills: true, trigger: 'button');
        } catch (Throwable $exception) {
            report($exception);

            return $response->with('error', __('question_banks.awwal_plus_sync.run_failed'));
        }
        if ($counts['busy'] ?? false) {
            return $response->with('warning', __('sprint4.subjects.plus.busy'));
        }
        if (! isset($counts['questions']) || ($counts['questions']['skipped'] ?? null) === 'not_imported') {
            return $response->with('warning', __('question_banks.awwal_plus_sync.not_imported'));
        }

        return $response->with('success', __('question_banks.awwal_plus_sync.run_complete'));
    }
}
