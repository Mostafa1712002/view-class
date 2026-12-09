<?php

namespace App\Modules\QuestionBanks\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AwwalPlusSyncRun;
use App\Models\BankQuestion;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use App\Support\AwwalPlus\AwwalPlusHealth;
use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use App\Support\AwwalPlus\AwwalPlusSyncLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

final class AwwalPlusSyncLogController extends Controller
{
    private const ENTITIES = ['subjects', 'skills', 'questions'];

    private const BLOCKED_STATUSES = ['failed', 'pending_delete', 'kept_in_plus'];

    public function index(Request $request, AwwalPlusHealth $health, QuestionBankRepository $banks): View
    {
        $this->authorizeAccess($request);

        $options = [
            'entity' => self::ENTITIES,
            'status' => ['ok', 'failed'],
            'trigger' => AwwalPlusSyncLog::TRIGGERS,
        ];
        $rules = [
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ];
        foreach ($options as $field => $values) {
            $rules[$field] = ['nullable', 'string', Rule::in($values)];
        }
        $fields = __('awwal_plus_ops.fields') + ['status' => __('question_banks.awwal_plus_sync.fields.status')];
        $validator = Validator::make($request->query(), $rules, [], $fields);
        abort_if($validator->fails(), 422, $validator->errors()->first());
        $filters = $validator->validated();
        abort_if(isset($filters['date_from'], $filters['date_to']) && $filters['date_from'] > $filters['date_to'], 422,
            __('validation.after_or_equal', ['attribute' => $fields['date_to'], 'date' => $fields['date_from']]));

        $healthResult = $health->check();
        $runs = AwwalPlusSyncRun::query()->latest('started_at')->orderByDesc('id');
        foreach (array_keys($options) as $field) {
            $runs->when($filters[$field] ?? null, fn ($query, $value) => $query->where($field, $value));
        }
        $runs->when($filters['date_from'] ?? null, fn ($query, $date) => $query->whereDate('started_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, $date) => $query->whereDate('started_at', '<=', $date));

        $questions = $banks->awwalPlusQuestionCounts();
        $latestSkillRun = AwwalPlusSyncRun::where('entity', 'skills')->latest('started_at')->orderByDesc('id')->first();

        return view('admin.question-banks.awwal-plus-sync-log', [
            'health' => $healthResult,
            'filters' => $filters,
            'fields' => $fields,
            'options' => $options,
            'runs' => $runs->paginate(25)->withQueryString(),
            'blockedStatuses' => self::BLOCKED_STATUSES,
            'currentCounts' => [
                'subjects' => $this->blockedCounts(Subject::withTrashed()->whereNull('school_id')),
                'skills' => $this->blockedCounts(Skill::withTrashed()->whereNull('school_id')),
                'questions' => Arr::only($questions['status'], self::BLOCKED_STATUSES),
            ],
            'failedQuestionCopies' => BankQuestion::where('sync_status', 'failed')->count(),
            'skillIssues' => $latestSkillRun->counts['issues'] ?? [],
            'questionIssues' => ['image_missing' => $questions['issue']['image_missing'] ?? 0] + $questions['issue'],
        ]);
    }

    public function run(Request $request, AwwalPlusSubjectSync $sync): RedirectResponse
    {
        $this->authorizeAccess($request);

        $response = redirect()->route('admin.awwal-plus.sync-log');
        try {
            $counts = $sync->pull(withSkills: true, trigger: 'button');
        } catch (Throwable $exception) {
            report($exception);

            return $response->with('error', __('awwal_plus_ops.run_failed'));
        }
        if ($counts['busy'] ?? false) {
            return $response->with('warning', __('sprint4.subjects.plus.busy'));
        }

        $totals = [];
        foreach (['subjects' => $counts, 'skills' => $counts['skills'] ?? [], 'questions' => $counts['questions'] ?? []] as $entity => $stage) {
            $pulledKeys = $entity === 'questions'
                ? ['copies_added', 'copies_updated', 'archived_deleted_in_plus', 'moved']
                : ['added', 'updated', 'deleted'];
            $totals[$entity.'_pulled'] = array_sum(Arr::only($stage, $pulledKeys));
            $totals[$entity.'_pushed'] = $stage['pushed'] ?? 0;
        }

        return $response->with('success', __('awwal_plus_ops.run_complete', $totals));
    }

    private function authorizeAccess(Request $request): void
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        abort_unless(config('awwal_plus.sync'), 404);
    }

    private function blockedCounts(Builder $query): array
    {
        return $query->whereIn('sync_status', self::BLOCKED_STATUSES)
            ->where(fn (Builder $rows) => $rows->whereNull('deleted_at')->orWhereIn('sync_status', ['pending_delete', 'kept_in_plus']))
            ->selectRaw('sync_status, COUNT(*) AS total')
            ->groupBy('sync_status')
            ->pluck('total', 'sync_status')
            ->all();
    }
}
