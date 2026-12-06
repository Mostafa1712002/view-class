<?php

namespace App\Modules\Evaluation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\EvaluationForm;
use App\Models\EvaluationItemAssignment;
use App\Models\User;
use App\Modules\Evaluation\Actions\AssignEvaluators;
use App\Modules\Evaluation\Repositories\Contracts\EvaluationFormRepository;
use App\Modules\Evaluation\Services\EvaluationNotifier;
use App\Modules\Evaluation\Services\SplitAssignments;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Task 7 — assign evaluator users to a form and scope each to a subset of targets.
 */
class EvaluationAssignmentController extends Controller
{
    use HasSchoolScope;

    /**
     * Roles that belong to the end-user side (teacher/student/parent) — never
     * eligible as evaluators. Evaluators are administrative-side accounts
     * (super-admin, school-admin, and any supervisor/manager role), the same
     * definition AdminController uses for "حسابات الجانب الاداري".
     */
    private const END_USER_ROLES = ['teacher', 'student', 'parent'];

    public function __construct(
        private readonly EvaluationFormRepository $forms,
        private readonly AssignEvaluators $assign,
        private readonly SplitAssignments $split,
        private readonly EvaluationNotifier $notifier,
    ) {
    }

    /** Evaluators management page. */
    public function index(int $form): View|RedirectResponse
    {
        $evForm = $this->resolveForm($form);
        if (!$evForm instanceof EvaluationForm) {
            return $evForm;
        }

        if (SplitAssignments::isSplit($evForm)) {
            $this->scopedSchoolId();
        }

        $targets = $evForm->targets()
            ->where('target_type', 'user')
            ->with('subject:id,name')
            ->get()
            ->map(fn ($t) => [
                'target_id' => $t->id,
                'user_id'   => $t->target_id,
                'name'      => $t->subject?->name ?? ('#'.$t->target_id),
            ]);

        $assignments = $evForm->assignments()
            ->with(['evaluator:id,name,username', 'targets:id,target_id'])
            ->orderBy('id')
            ->get()
            ->map(fn ($a) => [
                'id'           => $a->id,
                'evaluator_id' => $a->evaluator_id,
                'name'         => $a->evaluator?->name ?? ('#'.$a->evaluator_id),
                'username'     => $a->evaluator?->username,
                'target_ids'   => $a->targets->pluck('id')->all(),
                'target_count' => $a->targets->count(),
            ]);

        $evaluators = $this->evaluatorCandidates($evForm);
        $splitItems = $evForm->shared_mode
            ? collect()
            : $evForm->items()->where('status', 'active')->get(['id', 'name']);
        $itemAssignments = $evForm->shared_mode
            ? collect()
            : EvaluationItemAssignment::query()->where('form_id', $evForm->id)
                ->whereIntegerInRaw('subject_id', $targets->pluck('user_id'))
                ->whereIn('item_id', $splitItems->pluck('id'))
                ->get(['subject_id', 'item_id', 'evaluator_id', 'submitted_at'])
                ->groupBy('subject_id')
                ->map(fn ($rows) => $rows->keyBy('item_id')->map(fn ($row) => [
                    'evaluator_id' => $row->evaluator_id,
                    'submitted' => $row->submitted_at !== null,
                ]));

        return view('admin.evaluation.evaluators.index', [
            'form'        => $evForm,
            'targets'     => $targets,
            'assignments' => $assignments,
            'evaluators'  => $evaluators,
            'allowSelf'   => (bool) $evForm->setting('allow_self_eval', false),
            'splitEnabled' => SplitAssignments::isSplit($evForm),
            'splitLocked' => !$evForm->shared_mode && $evForm->evaluations()->withTrashed()->exists(),
            'splitItems' => $splitItems,
            'itemAssignments' => $itemAssignments,
            'evaluatorNames' => $evaluators->concat($assignments->map(fn ($assignment) => [
                'id' => $assignment['evaluator_id'],
                'name' => $assignment['name'],
            ]))->pluck('name', 'id'),
        ]);
    }

    public function store(Request $request, int $form): RedirectResponse
    {
        $evForm = $this->resolveForm($form);
        if (!$evForm instanceof EvaluationForm) {
            return $evForm;
        }

        $data = $request->validate([
            'evaluator_ids'   => ['required', 'array', 'min:1'],
            'evaluator_ids.*' => ['integer'],
            'target_ids'      => ['required', 'array', 'min:1'],
            'target_ids.*'    => ['integer'],
        ] + $this->splitRules());

        // Restrict to admin-side candidates scoped to this school — silently drops
        // anything not eligible (teacher/student/parent or another school).
        $allowed = $this->evaluatorCandidates($evForm)->pluck('id')->all();
        $evaluatorIds = array_values(array_intersect(
            array_map('intval', array_unique($data['evaluator_ids'])),
            $allowed
        ));

        if (empty($evaluatorIds)) {
            return back()->withErrors(['evaluator_ids' => __('evaluation.evaluators.errors.user_not_found')])->withInput();
        }

        try {
            if ($this->saveSplitAssignment($evForm, $evaluatorIds, $data)) {
                return redirect()->route('admin.evaluations.evaluators.index', $evForm->id)
                    ->with('status', __('evaluation.evaluators.flash.assigned', ['count' => count($evaluatorIds)]));
            }
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        // One assignment per evaluator against the chosen targets. Already-assigned
        // evaluators are reused (unique form_id+evaluator_id) instead of erroring.
        $assigned = 0;
        $failures = [];
        foreach ($evaluatorIds as $evaluatorId) {
            try {
                $this->assign->assign($evForm, $evaluatorId, $data['target_ids'], (int) auth()->id());
                $assigned++;
            } catch (ValidationException $e) {
                foreach ($e->errors() as $messages) {
                    foreach ((array) $messages as $m) {
                        $failures[] = $m;
                    }
                }
            }
        }

        if ($assigned === 0) {
            return back()->withErrors(['evaluator_ids' => $failures ?: [__('evaluation.evaluators.errors.user_not_found')]])->withInput();
        }

        $redirect = redirect()
            ->route('admin.evaluations.evaluators.index', $evForm->id)
            ->with('status', __('evaluation.evaluators.flash.assigned', ['count' => $assigned]));

        if (!empty($failures)) {
            $redirect->with('error', implode(' ', array_unique($failures)));
        }

        return $redirect;
    }

    public function update(Request $request, int $form, int $assignment): RedirectResponse
    {
        $evForm = $this->resolveForm($form);
        if (!$evForm instanceof EvaluationForm) {
            return $evForm;
        }
        $model = $evForm->assignments()->whereKey($assignment)->first();
        if (!$model) {
            return back()->with('error', __('evaluation.evaluators.errors.assignment_not_found'));
        }

        $data = $request->validate([
            'target_ids'   => ['required', 'array', 'min:1'],
            'target_ids.*' => ['integer'],
        ] + $this->splitRules());

        try {
            $evaluatorId = (int) $model->evaluator_id;
            if (!$this->saveSplitAssignment($evForm, [$evaluatorId], $data)) {
                $this->assign->assign($evForm, $evaluatorId, $data['target_ids'], (int) auth()->id());
            }
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return redirect()
            ->route('admin.evaluations.evaluators.index', $evForm->id)
            ->with('status', __('evaluation.evaluators.flash.updated'));
    }

    private function splitRules(): array
    {
        return [
            'split_evaluators' => ['sometimes', 'boolean'],
            'split_rows' => ['sometimes', 'array'],
            'split_rows.*' => ['required', 'array'],
            'split_rows.*.*' => ['required', 'in:1'],
            'split_items' => ['sometimes', 'array'],
            'split_items.*' => ['array'],
            'split_items.*.*' => ['array'],
            'split_items.*.*.*' => ['required', 'integer'],
        ];
    }

    /** Return false when the request can use the existing non-split assignment flow. */
    private function saveSplitAssignment(EvaluationForm $evForm, array $evaluatorIds, array $data): bool
    {
        $notifications = DB::transaction(function () use ($evForm, $evaluatorIds, $data) {
            $form = EvaluationForm::query()->lockForUpdate()->findOrFail($evForm->id);
            $current = (bool) $form->setting('split_evaluators');
            $changed = array_key_exists('split_evaluators', $data) && (bool) $data['split_evaluators'] !== $current;
            if (!$changed && !SplitAssignments::isSplit($form)) {
                return null;
            }

            $this->scopedSchoolId();
            $hasEvaluations = $form->evaluations()->withTrashed()->exists();
            if ($changed) {
                if ($form->shared_mode) {
                    throw ValidationException::withMessages(['split_evaluators' => __('evaluation.split.unavailable')]);
                }
                if ($hasEvaluations) {
                    throw ValidationException::withMessages(['split_evaluators' => __('evaluation.split.toggle_locked')]);
                }

                $settings = $form->settings ?? [];
                $settings['split_evaluators'] = (bool) $data['split_evaluators'];
                $form->update(['settings' => $settings]);
            }

            $splitRows = SplitAssignments::isSplit($form) ? ($data['split_rows'] ?? []) : [];
            $items = collect();
            $stored = collect();
            if ($splitRows !== []) {
                $items = $form->items()->where('status', 'active')->pluck('name', 'id');
                // Take the starting map before assign() redistributes parts for removed target links.
                $stored = EvaluationItemAssignment::query()->where('form_id', $form->id)
                    ->whereIntegerInRaw('subject_id', array_keys($splitRows))
                    ->whereIn('item_id', $items->keys())
                    ->get(['subject_id', 'item_id', 'evaluator_id', 'submitted_at'])
                    ->groupBy('subject_id');
            }

            foreach ($evaluatorIds as $evaluatorId) {
                $this->assign->assign($form, $evaluatorId, $data['target_ids'], (int) auth()->id());
            }

            $notifications = [];
            foreach ($splitRows as $subjectId => $rows) {
                $evaluators = $this->saveSubjectSplit(
                    $form,
                    $subjectId,
                    $rows,
                    $data['split_items'][$subjectId] ?? [],
                    $items,
                    $stored->get($subjectId, collect())->keyBy('item_id'),
                    $hasEvaluations,
                );
                if ($evaluators !== []) {
                    $notifications[$subjectId] = $evaluators;
                }
            }

            return $notifications;
        });

        foreach ($notifications ?? [] as $subjectId => $evaluatorIds) {
            $this->notifier->partAssigned($evForm, $subjectId, $evaluatorIds);
        }

        return $notifications !== null;
    }

    private function saveSubjectSplit(
        EvaluationForm $form,
        int|string $subjectId,
        array $rows,
        array $selections,
        Collection $items,
        Collection $stored,
        bool $hasEvaluations,
    ): array {
        $subject = is_int($subjectId) ? User::query()->forActiveSchool()->whereKey($subjectId)->first(['id', 'name']) : null;
        $allowed = $subject
            ? $this->split->evaluatorsFor($form, $subjectId)->with('evaluator:id,name')->get()->keyBy('evaluator_id')
            : collect();

        if (array_diff_key($rows, $allowed->all()) !== []) {
            throw ValidationException::withMessages(['split_rows' => __('evaluation.split.evaluator_out_of_scope')]);
        }

        $owners = [];
        // Each posted evaluator replaces their entire selection for this subject.
        foreach ($stored as $itemId => $assignment) {
            if (!isset($rows[$assignment->evaluator_id]) && $allowed->has($assignment->evaluator_id)) {
                $owners[$itemId][] = $assignment->evaluator_id;
            }
        }
        foreach (array_keys($rows) as $evaluatorId) {
            $selected = array_map('intval', $selections[$evaluatorId] ?? []);
            $itemIds = $selected === [] ? $items->keys()->all() : array_unique($selected);
            foreach ($itemIds as $itemId) {
                if (!$items->has($itemId)) {
                    throw ValidationException::withMessages(['split_items' => __('evaluation.split.all_items_required')]);
                }
                $owners[$itemId][] = $evaluatorId;
            }
        }

        $updates = [];
        foreach ($items as $itemId => $name) {
            $criterionOwners = $owners[$itemId] ?? [];
            $labels = ['item' => $name, 'target' => $subject->name];
            if (count($criterionOwners) > 1) {
                $labels['evaluators'] = implode(', ', array_map(
                    fn ($id) => $allowed[$id]->evaluator?->name ?? '#'.$id,
                    $criterionOwners
                ));
                throw ValidationException::withMessages(['split_items' => __('evaluation.split.overlap', $labels)]);
            }
            if ($criterionOwners === []) {
                throw ValidationException::withMessages(['split_items' => __('evaluation.split.uncovered', $labels)]);
            }

            $evaluatorId = $criterionOwners[0];
            $previous = $stored->get($itemId);
            if ($previous && (int) $previous->evaluator_id === $evaluatorId) {
                continue;
            }
            if ($previous?->submitted_at !== null) {
                throw ValidationException::withMessages(['split_items' => __('evaluation.split.assignment_locked')]);
            }

            $updates[] = [
                'form_id' => $form->id,
                'subject_id' => $subjectId,
                'item_id' => $itemId,
                'evaluator_id' => $evaluatorId,
            ];
        }

        if ($updates !== []) {
            EvaluationItemAssignment::query()->upsert($updates, ['form_id', 'subject_id', 'item_id'], ['evaluator_id']);
        }

        // Once evaluations exist, mappings outside the live criteria can still belong to snapshots.
        $deleted = 0;
        if (!$hasEvaluations) {
            $deleted = EvaluationItemAssignment::query()->where('form_id', $form->id)
                ->where('subject_id', $subjectId)->whereNull('submitted_at')->whereNotIn('item_id', $items->keys())->delete();
        }

        return $updates !== [] || $deleted > 0
            ? collect($owners)->flatten()->unique()->values()->all()
            : [];
    }

    public function destroy(int $form, int $assignment): RedirectResponse
    {
        $evForm = $this->resolveForm($form);
        if (!$evForm instanceof EvaluationForm) {
            return $evForm;
        }

        try {
            $this->assign->remove($evForm, $assignment, (int) auth()->id());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('status', __('evaluation.evaluators.flash.removed'));
    }

    /** Users who may be picked as evaluators, scoped to the form's school. */
    private function evaluatorCandidates(EvaluationForm $form)
    {
        $schoolId = $this->scopeSchool($form);

        return User::query()
            ->whereHas('roles', fn ($r) => $r->whereNotIn('slug', self::END_USER_ROLES))
            ->whereDoesntHave('roles', fn ($r) => $r->whereIn('slug', self::END_USER_ROLES))
            ->when($schoolId !== null, fn ($q) => $q->where('users.school_id', $schoolId))
            ->orderBy('users.name')
            ->limit(500)
            ->get(['id', 'name', 'username'])
            ->map(fn (User $u) => [
                'id'    => $u->id,
                'name'  => $u->name,
                'label' => $u->name.($u->username ? " ({$u->username})" : ''),
            ]);
    }

    private function scopeSchool(EvaluationForm $form): ?int
    {
        $auth = auth()->user();
        if ($auth && !$auth->isSuperAdmin()) {
            return (int) $auth->school_id ?: null;
        }

        return $form->school_id;
    }

    private function resolveForm(int $form): EvaluationForm|RedirectResponse
    {
        $evForm = $this->forms->findScoped($form, $this->activeSchoolId());
        if (!$evForm) {
            return redirect()->route('admin.evaluations.index')->with('error', __('evaluation.form.not_found'));
        }

        return $evForm;
    }
}
