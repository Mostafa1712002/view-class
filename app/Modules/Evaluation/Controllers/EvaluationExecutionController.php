<?php

namespace App\Modules\Evaluation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Evaluation;
use App\Models\EvaluationComment;
use App\Models\EvaluationForm;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Modules\Evaluation\Actions\SaveEvaluationDraft;
use App\Modules\Evaluation\Actions\StartEvaluation;
use App\Modules\Evaluation\Actions\SubmitEvaluation;
use App\Modules\Evaluation\Enums\FormType;
use App\Modules\Evaluation\Permissions\EvaluationPermissions;
use App\Modules\Evaluation\Repositories\Contracts\EvaluationFormRepository;
use App\Modules\Evaluation\Repositories\Contracts\EvaluationRepository;
use App\Modules\Evaluation\Scoring\Concerns\ReadsSnapshot;
use App\Modules\Evaluation\Services\AuditTrail;
use App\Modules\Evaluation\Services\EvaluationNotifier;
use App\Modules\Evaluation\Services\SplitAssignments;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Task 10 — subject picker (subjects assigned to THIS evaluator on a form).
 * Task 11 — the type-aware execution screen (start/resume, draft, submit).
 */
class EvaluationExecutionController extends Controller
{
    use HasSchoolScope;
    use ReadsSnapshot;

    public function __construct(
        private readonly EvaluationFormRepository $forms,
        private readonly EvaluationRepository $evaluations,
        private readonly StartEvaluation $starter,
        private readonly SaveEvaluationDraft $drafter,
        private readonly SubmitEvaluation $submitter,
        private readonly EvaluationNotifier $notifier,
        private readonly AuditTrail $audit,
        private readonly SplitAssignments $split,
    ) {
    }

    /* ----------------------------------------------------------------- Task 10 */

    /** Subjects this evaluator is assigned to evaluate on the given form. */
    public function subjects(Request $request, int $form): View|RedirectResponse
    {
        $userId = (int) auth()->id();
        $evForm = EvaluationForm::query()->whereKey($form)->first();
        if (!$evForm) {
            return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.form.not_found'));
        }

        $assignment = $evForm->assignments()
            ->where('evaluator_id', $userId)
            ->with(['targets.subject' => fn ($q) => $q->forActiveSchool()->select('id', 'name', 'school_id', 'is_active')])
            ->first();

        if (!$assignment) {
            return redirect()->route('admin.my-evaluations.index')
                ->with('error', __('evaluation.execute.errors.not_assigned'));
        }

        $isSplit = SplitAssignments::isSplit($evForm);
        $activeItemIds = [];
        if ($isSplit) {
            $this->authorizeSplitSchool($evForm->school_id);
            $activeItemIds = $evForm->items()->where('status', 'active')->pluck('id')->all();
        }

        // Existing evaluations for these subjects, keyed by subject id.
        $subjectIds = $assignment->targets->pluck('target_id')->map(fn ($id) => (int) $id)->all();
        $existing   = Evaluation::query()
            ->where('form_id', $evForm->id)
            ->when($isSplit, fn ($q) => $q->whereNull('class_visit_id')->whereNull('evaluator_id')
                    ->with(['snapshot', 'responses:id,evaluation_id,item_id']),
                fn ($q) => $q->where('evaluator_id', $userId))
            ->where('subject_type', 'user')
            ->whereIn('subject_id', $subjectIds)
            ->get()
            ->keyBy('subject_id');

        $filterSchool  = $this->activeSchoolId() ?? ($request->integer('school') ?: null);
        $filterSubject = $request->integer('subject') ?: null;
        $filterStatus  = $request->string('status')->toString() ?: null;

        $rows = [];
        foreach ($assignment->targets as $target) {
            $subject = $target->subject;
            if (!$subject) {
                continue;
            }
            $meta        = $target->meta ?? [];
            $metaSubject = (array) ($meta['subject'] ?? []);
            $eval        = $existing->get($subject->id);
            $status      = $eval?->status?->value ?? 'not_started';
            $splitData   = [];

            if ($filterSchool && (int) ($subject->school_id) !== $filterSchool) {
                continue;
            }
            if ($filterSubject && !in_array($filterSubject, array_map('intval', $metaSubject), true)) {
                continue;
            }
            if ($filterStatus && $status !== $filterStatus) {
                continue;
            }

            if ($isSplit) {
                $parts = $eval
                    ? collect($this->split->parts($this->split->forEvaluation($eval)))->keyBy('evaluator_id')
                    : $this->split->previewParts($evForm, $subject->id, $activeItemIds);
                $mine = $parts->get($userId);
                $splitData = [
                    'part_progress' => ['submitted' => $parts->where('submitted', true)->count(), 'total' => $parts->count()],
                    'my_part_status' => match (true) {
                        $mine === null => 'unassigned',
                        $mine['submitted'] => 'submitted',
                        $eval?->responses->whereIn('item_id', $mine['item_ids'])->isNotEmpty() ?? false => 'draft',
                        default => 'not_started',
                    },
                ];
            }

            $rows[] = [
                'subject_id'   => $subject->id,
                'name'         => $subject->name,
                'school_id'    => $subject->school_id,
                'active'       => (bool) $subject->is_active,
                'status'       => $status,
                'evaluation_id'=> $eval?->id,
                'percentage'   => $eval?->percentage,
                ...$splitData,
            ];
        }

        return view('admin.evaluation.execute.subjects', [
            'form'     => $evForm,
            'rows'     => $rows,
            'schools'  => School::query()->when($this->activeSchoolId(), fn ($q, $id) => $q->whereKey($id))
                ->orderBy('name')->get(['id', 'name']),
            'subjects' => Subject::forActiveSchool()->orderBy('name')->get(['id', 'name']),
            'filters'  => ['school' => $filterSchool, 'subject' => $filterSubject, 'status' => $filterStatus],
        ]);
    }

    /* ----------------------------------------------------------------- Task 11 */

    /** Start (or resume) and render the execution screen for a subject. */
    public function start(int $form, int $subject): RedirectResponse
    {
        $evForm = EvaluationForm::query()->whereKey($form)->first();
        if (!$evForm) {
            return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.form.not_found'));
        }

        if (SplitAssignments::isSplit($evForm)) {
            $this->authorizeSplitSchool($evForm->school_id);
            abort_unless(User::query()->forActiveSchool()->whereKey($subject)->exists(), 404);
        }

        try {
            $evaluation = $this->starter->start($evForm, (int) auth()->id(), $subject);
        } catch (ValidationException $e) {
            return redirect()->route('admin.evaluations.subjects', $evForm->id)->withErrors($e->errors());
        }

        return redirect()->route('admin.evaluations.execute.show', $evaluation->id);
    }

    /** Render the execution screen (the bespoke type-aware view). */
    public function show(int $evaluation): View|RedirectResponse
    {
        $eval = Evaluation::query()->whereKey($evaluation)->with('form')->first();
        if (!$eval) {
            return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.form.not_found'));
        }

        $userId = (int) auth()->id();
        $form   = $eval->form;

        // --- Phase E (#202): Shared mode access check ---
        // In shared mode, any user who is assigned to this form (has a responsible role)
        // may access the execution screen. Legacy: only the evaluator may.
        if ($form && $form->shared_mode) {
            return $this->showShared($eval, $userId, $form);
        }

        $isSplit = SplitAssignments::isSplitEvaluation($eval);
        if ($isSplit) {
            $this->authorizeSplitSchool($eval->school_id);
        }
        $splitRows = $isSplit ? $this->split->forEvaluation($eval)
            ->with('evaluator:id,name')->get()->keyBy('item_id') : collect();
        $mine = $splitRows->where('evaluator_id', $userId);
        $isEvaluator = $isSplit ? $mine->isNotEmpty() : (int) $eval->evaluator_id === $userId;
        // The subject may view their OWN result read-only when the form allows it
        // and the evaluation has reached a viewable state.
        $isSubjectViewer = (int) $eval->subject_id === $userId
            && $eval->subject_type === 'user'
            && (bool) ($form?->setting('allow_subject_view_results', false))
            && in_array($eval->status?->value, ['completed', 'approved', 'locked'], true);

        if (!$isEvaluator && !$isSubjectViewer) {
            return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.execute.errors.not_yours'));
        }

        $eval->load(['responses', 'evidences', 'form', 'snapshot', 'subject:id,name', 'comments.user']);
        $payload = $eval->snapshot?->payload ?? [];
        $splitData = [];
        $hasEditableItems = true;
        if ($isSplit) {
            $locked = $eval->status?->isLocked() ?? false;
            $editableIds = $locked ? [] : $mine->whereNull('submitted_at')->keys()->map(fn ($id) => (int) $id)->all();
            $answeredIds = $eval->responses->pluck('item_id')->flip();
            $splitData = [
                'partProgress' => $this->split->progress($eval),
                'editableItemIds' => $editableIds,
                'readOnlyItemIds' => array_diff(array_column($this->activeItems($payload), 'id'), $editableIds),
                'lockedItemIds' => $splitRows->whereNotNull('submitted_at')->keys()->map(fn ($id) => (int) $id)->all(),
                'itemParts' => $splitRows->map(fn ($row) => [
                    'name' => $row->evaluator?->name ?? ('#'.$row->evaluator_id),
                    'status' => $row->submitted_at ? 'submitted' : ($answeredIds->has($row->item_id) ? 'draft' : 'not_started'),
                ]),
            ];
            $hasEditableItems = $editableIds !== [];
        }

        $canComment = $isSubjectViewer
            && (bool) ($form?->setting('allow_subject_comment', false))
            && in_array($eval->status?->value, ['completed', 'approved', 'locked'], true);

        return view('admin.evaluation.execute.show', [
            'evaluation'      => $eval,
            'form'            => $form,
            'payload'         => $payload,
            'type'            => $form?->type?->value ?? ($payload['form']['type'] ?? null),
            ...$this->executionLevelData($payload, $form?->type),
            'responses'       => $this->indexResponses($eval),
            'evidences'       => $this->indexEvidences($eval),
            'locked'          => ($eval->status?->isLocked() ?? false) || !$isEvaluator,
            // needs_review = the approver sent it back; the evaluator must be able to
            // re-open the fill form and resubmit (not just view it read-only).
            'editable'        => $isEvaluator && $hasEditableItems && in_array($eval->status?->value, ['draft', 'needs_review'], true),
            'isSubjectViewer' => $isSubjectViewer,
            'canComment'      => $canComment,
            'reviewNotes'     => $this->latestReviewNotes($eval),
            'summary'         => $this->buildSummary($eval, $payload),
            'itemMeta'        => $this->buildItemMeta($eval),
            ...$splitData,
        ]);
    }

    /**
     * Phase E (#202) — Show shared-mode execution screen.
     *
     * Determines which snapshot items the current user may fill:
     *  - view_all_items permission → see all items; items not in user's roles are read-only.
     *  - otherwise → see only items whose responsible_role ∈ current user's role slugs.
     */
    private function showShared(Evaluation $eval, int $userId, EvaluationForm $form): View|RedirectResponse
    {
        $user = auth()->user();
        if (!$user) {
            return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.execute.errors.not_yours'));
        }

        // Tenant guard: a shared evaluation has no single evaluator, but the actor
        // must still belong to its school (super-admin with null scope is global).
        $schoolId = $this->activeSchoolId();
        if ($schoolId !== null && (int) $eval->school_id !== (int) $schoolId) {
            return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.execute.errors.not_yours'));
        }

        // Collect current user's role slugs for filtering.
        $userRoleSlugs = method_exists($user, 'roles')
            ? $user->roles->pluck('slug')->all()
            : [];

        $canViewAll = method_exists($user, 'canEval')
            ? $user->canEval(EvaluationPermissions::VIEW_ALL_ITEMS)
            : $user->isSuperAdmin();

        $eval->load(['responses', 'evidences', 'form', 'snapshot', 'subject:id,name', 'comments.user']);
        $payload = $eval->snapshot?->payload ?? [];

        // Build a filtered payload: items the user can see (and flag which they can edit).
        [$visiblePayload, $editableItemIds, $readOnlyItemIds] = $this->filterSharedPayload(
            $payload, $userRoleSlugs, $canViewAll
        );

        // If user has no editable items and no view_all permission, deny.
        if (empty($editableItemIds) && !$canViewAll) {
            return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.execute.errors.not_yours'));
        }

        // Responses already locked if their item_status is pending_review/approved
        $lockedItemIds = $eval->responses
            ->whereIn('item_status', ['pending_review', 'approved'])
            ->pluck('item_id')
            ->map(fn ($id) => (int) $id)
            ->flip()
            ->all();

        return view('admin.evaluation.execute.show', [
            'evaluation'       => $eval,
            'form'             => $form,
            'payload'          => $visiblePayload,
            'type'             => $form->type?->value ?? ($payload['form']['type'] ?? null),
            ...$this->executionLevelData($visiblePayload, $form->type),
            'responses'        => $this->indexResponses($eval),
            'evidences'        => $this->indexEvidences($eval),
            'locked'           => $eval->status?->isLocked() ?? false,
            'editable'         => true,  // item-level gate applied via editableItemIds
            'isSubjectViewer'  => false,
            'canComment'       => false,
            'reviewNotes'      => $this->latestReviewNotes($eval),
            // Phase E extras passed to the view (for progressive enhancement)
            'sharedMode'       => true,
            'editableItemIds'  => $editableItemIds,
            'readOnlyItemIds'  => $readOnlyItemIds,
            'lockedItemIds'    => array_keys($lockedItemIds),
            'userRoleSlugs'    => $userRoleSlugs,
            // Summary panel reflects ALL items/parties (the unfiltered snapshot),
            // so the General-Manager view of a shared evaluation shows the full picture.
            'summary'          => $this->buildSummary($eval, $payload),
            'itemMeta'         => $this->buildItemMeta($eval),
        ]);
    }

    /**
     * Phase E — Filter snapshot items by responsible_role for the current user.
     *
     * @return array{array, int[], int[]}  [filtered payload, editable item ids, read-only item ids]
     */
    private function filterSharedPayload(array $payload, array $userRoleSlugs, bool $canViewAll): array
    {
        $editableItemIds = [];
        $readOnlyItemIds = [];
        $filteredItems   = [];

        foreach (($payload['items'] ?? []) as $item) {
            if (!is_array($item) || ($item['status'] ?? 'active') === 'disabled') {
                continue;
            }

            $responsible = $item['responsible_role'] ?? null;
            $itemId      = (int) $item['id'];

            // User can edit this item if responsible_role matches one of their roles,
            // OR the item is unassigned (null role → open to any acting evaluee).
            $canEdit = $responsible === null || in_array($responsible, $userRoleSlugs, true);

            if ($canEdit) {
                $editableItemIds[] = $itemId;
                $filteredItems[]   = $item;
            } elseif ($canViewAll) {
                // view_all_items: show but read-only
                $readOnlyItemIds[] = $itemId;
                $filteredItems[]   = $item;
            }
            // else: item not visible to this user at all
        }

        $filteredPayload          = $payload;
        $filteredPayload['items'] = $filteredItems;

        return [$filteredPayload, $editableItemIds, $readOnlyItemIds];
    }

    public function draft(Request $request, int $evaluation): RedirectResponse
    {
        $eval = $this->resolveMine($evaluation);
        if (!$eval instanceof Evaluation) {
            return $eval;
        }

        // Phase E (#202): pass user context for shared-mode item scoping.
        $userId        = (int) auth()->id();
        $userRoleSlugs = $this->currentUserRoleSlugs();

        try {
            $this->drafter->save($eval, $this->answers($request), $request->input('general_notes'), $userId, $userRoleSlugs);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return redirect()->route('admin.evaluations.execute.show', $eval->id)
            ->with('status', __('evaluation.execute.flash.draft_saved'));
    }

    public function submit(Request $request, int $evaluation): RedirectResponse
    {
        $eval = $this->resolveMine($evaluation);
        if (!$eval instanceof Evaluation) {
            return $eval;
        }

        // Phase E (#202): pass user context for shared-mode item scoping.
        $userId        = (int) auth()->id();
        $userRoleSlugs = $this->currentUserRoleSlugs();

        try {
            $this->submitter->submit($eval, $this->answers($request), $request->input('general_notes'), $userId, $userRoleSlugs);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return redirect()->route('admin.evaluations.execute.show', $eval->id)
            ->with('status', __('evaluation.execute.flash.submitted'));
    }

    /* --------------------------------------------------------------- Item 1: subject comment */

    /**
     * Allow the evaluation's subject to post a comment on their result.
     * Guards: must be the subject, form must allow it, evaluation must be completed/approved.
     */
    public function comment(Request $request, int $evaluation): RedirectResponse
    {
        $eval = Evaluation::query()->whereKey($evaluation)->with('form')->first();
        if (!$eval) {
            return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.form.not_found'));
        }

        $userId = (int) auth()->id();

        // Only the evaluation's own subject may comment.
        if ($eval->subject_type !== 'user' || (int) $eval->subject_id !== $userId) {
            return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.execute.errors.not_yours'));
        }

        // Form must have both allow_subject_view_results AND allow_subject_comment.
        if (!(bool) ($eval->form?->setting('allow_subject_view_results', false))
            || !(bool) ($eval->form?->setting('allow_subject_comment', false))) {
            abort(403);
        }

        // Evaluation must be in a viewable / completed state.
        if (!in_array($eval->status?->value, ['completed', 'approved', 'locked'], true)) {
            abort(403);
        }

        $request->validate(['body' => ['required', 'string', 'max:2000']]);

        EvaluationComment::create([
            'evaluation_id' => $eval->id,
            'user_id'       => $userId,
            'body'          => $request->input('body'),
        ]);

        $this->notifier->subjectCommented($eval);
        $this->audit->record('comment', "تعليق من المُقيَّم على تقييم #{$eval->id}", $eval);

        return redirect()->route('admin.evaluations.execute.show', $eval->id)
            ->with('status', __('evaluation.execute.flash.comment_saved'));
    }

    /* --------------------------------------------------------------- helpers */

    private function executionLevelData(array $payload, ?FormType $type): array
    {
        $type ??= FormType::tryFrom($payload['form']['type'] ?? '');
        $levels = collect();
        $indicatorWeights = [];

        if ($type?->usesLevels()) {
            $ratios = $this->levelRatios($payload, $type);
            $levels = collect($this->orderedLevels($payload))->map(function ($level) use ($ratios) {
                $ratio = $ratios[$level['id']];
                return [
                    'id'    => (int) $level['id'],
                    'label' => $level['label'].' - '.round($ratio * 100, 2).'%',
                    'ratio' => $ratio,
                ];
            });

            foreach ($this->activeItems($payload) as $item) {
                if ($type === FormType::RatingScale || $this->usesRubricIndicators($payload, $item)) {
                    $indicatorWeights[$item['id']] = $this->indicatorWeights($item);
                }
            }
        }

        return compact('levels', 'indicatorWeights');
    }

    /**
     * Phase E (#202) — Role slugs for the currently authenticated user.
     * Used to scope item responsibility in shared-mode save/submit.
     *
     * @return string[]
     */
    private function currentUserRoleSlugs(): array
    {
        $user = auth()->user();
        if (!$user || !method_exists($user, 'roles')) {
            return [];
        }

        return $user->roles->pluck('slug')->all();
    }

    /**
     * The latest review note the approver attached when they pressed «طلب مراجعة».
     * RequestReview has no dedicated column, so it rides on the review notification
     * payload (matched by evaluation_id — resilient to shared evals with null evaluator).
     *
     * @return array{notes:string,items:int[]}|null
     */
    private function latestReviewNotes(Evaluation $eval): ?array
    {
        $n = \App\Models\Notification::query()
            ->where('type', 'evaluation_review')
            ->orderByDesc('id')
            ->get()
            ->first(fn ($row) => (int) data_get($row->data, 'evaluation_id') === (int) $eval->id);

        if (!$n) {
            return null;
        }

        return [
            'notes' => (string) data_get($n->data, 'review_notes', ''),
            'items' => (array) data_get($n->data, 'review_items', []),
        ];
    }

    /** Pull the answer arrays out of the request in a shape WritesResponses expects. */
    private function answers(Request $request): array
    {
        return [
            'items'      => (array) $request->input('items', []),
            'indicators' => (array) $request->input('indicators', []),
            'item_notes' => (array) $request->input('item_notes', []),
        ];
    }

    /** Map existing responses for the view: item_id => levelId; indicator_id => levelId|bool. */
    private function indexResponses(Evaluation $eval): array
    {
        $byItem  = [];
        $byInd   = [];
        $notes   = [];
        foreach ($eval->responses as $r) {
            if ($r->indicator_id !== null) {
                $byInd[(int) $r->indicator_id] = $r->checklist_value !== null
                    ? (bool) $r->checklist_value
                    : ($r->level_id !== null ? (int) $r->level_id : null);
            } elseif ($r->item_id !== null) {
                // Legacy rubric uses an item-level choice. Percentage uses score.
                $byItem[(int) $r->item_id] = $r->level_id !== null
                    ? (int) $r->level_id
                    : ($r->score !== null ? (float) $r->score : null);
                if ($r->note !== null) {
                    $notes[(int) $r->item_id] = $r->note;
                }
            }
        }

        return ['items' => $byItem, 'indicators' => $byInd, 'notes' => $notes];
    }

    /**
     * Build the percentage summary panel data (#206 §4): total item weights,
     * how much weight is completed vs still outstanding, the current final
     * percentage, which items are still missing and which responsible parties
     * have not finished, and how many items await review.
     *
     * @param  array<string,mixed> $payload Unfiltered snapshot payload.
     * @return array<string,mixed>
     */
    private function buildSummary(Evaluation $eval, array $payload): array
    {
        $items = collect($payload['items'] ?? [])
            ->filter(fn ($i) => is_array($i) && ($i['status'] ?? 'active') !== 'disabled')
            ->values();

        $totalWeight = round((float) $items->sum(fn ($i) => (float) ($i['weight'] ?? 0)), 2);

        // An item is "answered" if it has at least one response row carrying a value.
        $answeredItemIds = $eval->responses
            ->filter(fn ($r) => $r->level_id !== null || $r->score !== null || $r->checklist_value !== null)
            ->pluck('item_id')->filter()->map(fn ($id) => (int) $id)->unique()->all();

        $completedWeight = round((float) $items
            ->filter(fn ($i) => in_array((int) ($i['id'] ?? 0), $answeredItemIds, true))
            ->sum(fn ($i) => (float) ($i['weight'] ?? 0)), 2);

        $missing = $items
            ->filter(fn ($i) => !in_array((int) ($i['id'] ?? 0), $answeredItemIds, true))
            ->map(fn ($i) => ['name' => $i['name'] ?? '—', 'role' => $i['responsible_role'] ?? null])
            ->values()->all();

        $incompleteRoles = collect($missing)->pluck('role')->filter()->unique()->values()->all();

        $pendingReview = $eval->responses->where('item_status', 'pending_review')
            ->pluck('item_id')->filter()->unique()->count();

        return [
            'total_weight'       => $totalWeight,
            'completed_weight'   => $completedWeight,
            'incomplete_weight'  => round($totalWeight - $completedWeight, 2),
            'current_percentage' => (float) ($eval->percentage ?? 0),
            'missing_items'      => $missing,
            'incomplete_roles'   => $incompleteRoles,
            'pending_review'     => $pendingReview,
            'weights_balanced'   => abs($totalWeight - 100.0) <= 0.01,
        ];
    }

    /**
     * Per-item runtime state for the #206 §2 alerts/badges: the item's review
     * status, whether any evidence is attached, and whether attached evidence is
     * still awaiting approval.
     *
     * @return array<int,array{status:?string,has_evidence:bool,evidence_pending:bool}>
     */
    private function buildItemMeta(Evaluation $eval): array
    {
        $meta = [];

        foreach ($eval->responses as $r) {
            if ($r->item_id === null) {
                continue;
            }
            $iid = (int) $r->item_id;
            $meta[$iid] ??= ['status' => null, 'has_evidence' => false, 'evidence_pending' => false];
            if ($r->item_status !== null) {
                $meta[$iid]['status'] = $r->item_status;
            }
        }

        foreach ($eval->evidences as $e) {
            if ($e->item_id === null) {
                continue;
            }
            $iid = (int) $e->item_id;
            $meta[$iid] ??= ['status' => null, 'has_evidence' => false, 'evidence_pending' => false];
            $meta[$iid]['has_evidence'] = true;
            if (($e->status ?? 'pending') !== 'approved') {
                $meta[$iid]['evidence_pending'] = true;
            }
        }

        return $meta;
    }

    /** Evidence grouped by node: 'item:ID' / 'ind:ID' => [evidence...]. */
    private function indexEvidences(Evaluation $eval): array
    {
        $out = [];
        foreach ($eval->evidences as $e) {
            $key = $e->indicator_id !== null ? 'ind:'.$e->indicator_id : 'item:'.$e->item_id;
            $out[$key][] = $e;
        }

        return $out;
    }

    /** Resolve an evaluation the current user may act on.
     *
     * Legacy: must be the evaluator.
     * Shared (#202): any authenticated user is allowed (item-level gates apply later).
     */
    private function resolveMine(int $id): Evaluation|RedirectResponse
    {
        $eval = Evaluation::query()->whereKey($id)->with('form')->first();
        if (!$eval) {
            return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.execute.errors.not_yours'));
        }

        if (SplitAssignments::isSplitEvaluation($eval)) {
            $this->authorizeSplitSchool($eval->school_id);
            if (!$this->split->forEvaluation($eval)->where('evaluator_id', auth()->id())->exists()) {
                return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.execute.errors.not_yours'));
            }

            return $eval;
        }

        // Phase E: shared evaluations have no single evaluator, but the actor must
        // still belong to the evaluation's school (super-admin null scope = global).
        if ($eval->form && $eval->form->shared_mode) {
            $schoolId = $this->activeSchoolId();
            if ($schoolId !== null && (int) $eval->school_id !== (int) $schoolId) {
                return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.execute.errors.not_yours'));
            }
            return $eval;
        }

        // Legacy: must be the evaluator.
        if ((int) $eval->evaluator_id !== (int) auth()->id()) {
            return redirect()->route('admin.my-evaluations.index')->with('error', __('evaluation.execute.errors.not_yours'));
        }

        return $eval;
    }

    private function authorizeSplitSchool(?int $schoolId): void
    {
        $scope = $this->scopedSchoolId();
        abort_if($schoolId !== null && $scope !== null && $schoolId !== $scope, 403);
    }
}
