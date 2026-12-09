<?php

namespace App\Modules\QuestionBanks\Controllers;

use App\Http\Controllers\Controller;
use App\Models\BankQuestion;
use App\Models\QuestionBank;
use App\Models\User;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use App\Modules\QuestionBanks\Support\QuestionBankClassification;
use App\Modules\QuestionBanks\Controllers\Concerns\AuthorizesAwwalPlus;
use App\Modules\QuestionBanks\Support\AwwalPlusAccess;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;
use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use App\Support\FixedTermWeek;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class BankQuestionController extends Controller
{
    use AuthorizesAwwalPlus;
    use HasSchoolScope;

    public function __construct(private QuestionBankRepository $banks) {}

    /**
     * Index of questions in a bank with filters.
     */
    public function index(Request $request, int $bankId): View
    {
        $bank = $this->resolveBank($bankId);
        abort_unless((new AwwalPlusAccess)->canUseBank(auth()->user(), $bank, $this->activeSchoolId()), 403, __('question_banks.access_not_granted'));

        $showPlusStatus = config('awwal_plus.sync') && $bank->isKeyedToAwwalPlus();
        $relation = $bank->questions();
        if ($showPlusStatus) {
            $relation->chaperone('bank');
        }
        $query = $relation
            ->with(['skill', 'creator'])
            ->when($showPlusStatus, fn ($query) => $query->withExists([
                'answers as has_answer_images' => fn ($answers) => $answers->whereNotNull('answer_image'),
            ]))
            ->when(! FixedTermWeek::enabled(), fn ($query) => $query->with('week'))
            ->latest();

        // Legacy text search (body_ar / body_en)
        if ($q = $request->get('q')) {
            $query->where(function ($w) use ($q) {
                $w->where('body_ar', 'like', "%{$q}%")
                  ->orWhere('body_en', 'like', "%{$q}%");
            });
        }

        // Question code search
        if ($code = $request->get('code')) {
            $query->where('question_code', 'like', "%{$code}%");
        }

        // Type filter
        if ($type = $request->get('type')) {
            $query->where('type', $type);
        }

        // Content type filter (text / image / mixed)
        if ($contentType = $request->get('content_type')) {
            $query->where('question_content_type', $contentType);
        }

        // Difficulty filter
        if (($difficulty = $request->get('difficulty')) !== null && $difficulty !== '') {
            $query->where('difficulty', (int) $difficulty);
        }

        // Status filter
        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        $classification = new QuestionBankClassification($bank, $this->activeSchoolId());
        $weeks = $classification->weeks();
        $skills = $classification->skills($weeks);
        $weekField = QuestionBankClassification::weekField();
        $platformSkills = (bool) config('awwal_plus.sync');

        if ($platformSkills) {
            $skills = $skills->unique('id')->values();
            if ($request->filled('skill_id')) {
                $skillId = filter_var($request->input('skill_id'), FILTER_VALIDATE_INT);
                abort_unless($skillId && $skills->contains('id', $skillId), 422, __('questions.errors.skill_week_mismatch'));
            }
        } elseif ($request->filled('skill_id')) {
            $weekId = filter_var($request->input($weekField), FILTER_VALIDATE_INT);
            $skillId = filter_var($request->input('skill_id'), FILTER_VALIDATE_INT);
            $matchingSkills = $skills->where($weekField, $weekId);
            $validWeek = (bool) $weekId;
            if (FixedTermWeek::enabled()) {
                $validWeek = ! $request->filled($weekField) || $weeks->contains('id', $weekId);
                $matchingSkills = $matchingSkills->concat($skills->whereNull($weekField));
            }

            abort_unless(
                $validWeek && $skillId && $matchingSkills->contains('id', $skillId),
                422,
                __('questions.errors.skill_week_mismatch')
            );
        }

        foreach ([$weekField, 'skill_id', 'created_by'] as $field) {
            if ($id = $request->integer($field)) {
                $query->where($field, $id);
            }
        }

        $questions = $query->paginate(25)->withQueryString();
        $creators = User::query()
            ->whereIn('id', $bank->questions()->select('created_by')->distinct())
            ->orderBy('name')
            ->get(['id', 'name']);

        // Per-type counts for the bank header
        $typeCounts = $bank->questions()
            ->selectRaw('type, COUNT(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        // Promotion targets (super-admin): copy selected questions into a public
        // or owner («منصة الأول») bank.
        $promotionTargets = collect();
        if (auth()->user()?->isSuperAdmin()) {
            $subjectNames = $bank->subjects->pluck('name');
            $promotionTargets = QuestionBank::query()
                ->with('school:id,name')
                ->when(! FixedTermWeek::enabled(), fn ($q) => $q->with('term:id,name'))
                ->when($subjectNames->isNotEmpty(), fn ($q) => $q->whereHas('subjects',
                    fn ($subjects) => $subjects->whereIn('subjects.name', $subjectNames)))
                ->when($bank->grade_level !== null, fn ($q) => $q->where('grade_level', $bank->grade_level))
                ->where('is_library', false)
                ->where('id', '!=', $bank->id)
                ->where(fn ($q) => $q->where('is_owner_bank', true)->orWhere('visibility', 'public'))
                ->orderBy('name_ar')
                ->get(['id', 'name_ar', 'is_owner_bank', 'visibility', 'grade_level', 'external_platform', 'external_id',
                    FixedTermWeek::enabled() ? 'term_number' : 'semester_id', 'school_id']);
        }

        $access = new AwwalPlusAccess;
        $user = auth()->user();
        $schoolId = $this->activeSchoolId();
        $canWrite = $access->canWriteBank($user, $bank, $schoolId);
        $canModify = fn (BankQuestion $question) => $access->canModifyQuestion($user, $question, $bank, $schoolId);

        return view('admin.question-banks.questions.index', compact('bank', 'questions', 'weeks', 'skills', 'weekField', 'creators', 'typeCounts', 'promotionTargets', 'canWrite', 'canModify', 'showPlusStatus'));
    }

    public function create(Request $request, int $bankId): View
    {
        $bank = $this->resolveBank($bankId);
        $this->authorizeBankWrite($bank);
        $type = $request->get('type', 'mcq');
        if (! in_array($type, BankQuestion::TYPES, true)) {
            $type = 'mcq';
        }

        $question = new BankQuestion([
            'type' => $type,
            'difficulty' => 1,
            'points' => 1,
            'status' => 'approved',
        ]);

        return view('admin.question-banks.questions.create', ['bank' => $bank, 'question' => $question] + $this->classification($bank, $question));
    }

    public function store(Request $request, int $bankId): RedirectResponse
    {
        $bank = $this->resolveBank($bankId);
        $this->authorizeBankWrite($bank);
        $data = $this->validateQuestion($request, $bank);

        $attachmentPath = null;
        if ($request->hasFile('attachment')) {
            $attachmentPath = $request->file('attachment')->store('bank-questions/'.$bank->id, 'public');
        }

        $weekField = QuestionBankClassification::weekField();
        $question = $bank->questions()->create([
            $weekField => $data[$weekField] ?? null,
            'skill_id' => $data['skill_id'] ?? null,
            'type' => $data['type'],
            'question_code' => $data['question_code'] ?? null,
            'question_content_type' => $data['question_content_type'],
            'is_full_image_question' => false,
            'body_ar' => $data['body_ar'] ?? '',
            'answer_data' => $this->extractAnswerData($data, $request),
            'difficulty' => $data['difficulty'] ?? 1,
            'points' => $data['points'] ?? 1,
            'attachment_path' => $attachmentPath,
            'source' => 'manual',
            'status' => $data['status'] ?? 'approved',
            'created_by' => auth()->id(),
        ]);

        return $this->questionRedirect($bank, $question, 'success', 'questions.flash.created');
    }

    public function edit(int $bankId, int $questionId): View
    {
        $bank = $this->resolveBank($bankId);
        $question = $bank->questions()->whereKey($questionId)->firstOrFail();
        $this->authorizeQuestionModification($question, $bank);

        return view('admin.question-banks.questions.edit', ['bank' => $bank, 'question' => $question] + $this->classification($bank, $question));
    }

    public function update(Request $request, int $bankId, int $questionId): RedirectResponse
    {
        $bank     = $this->resolveBank($bankId);
        $question = $bank->questions()->whereKey($questionId)->firstOrFail();
        $this->authorizeQuestionModification($question, $bank);

        // ── Guard 3a: block non-privileged users from editing an approved question ──
        // School-admin and super-admin may edit approved questions; teachers cannot.
        if ($question->status === BankQuestion::STATUS_APPROVED) {
            $user = auth()->user();
            if (! ($user->isSuperAdmin() || $user->isSchoolAdmin())) {
                return redirect()
                    ->route('admin.question-banks.questions.index', $bank->id)
                    ->with('error', __('exam_bank.guard_approved_edit_blocked'));
            }
        }

        // ── Guard 3b: block editing a question used in a published/active exam ──
        // "Published" = exam.status in [active, scheduled, completed] OR is_published=true.
        // Only super-admin may force-edit in that case; everyone else must duplicate.
        $usedInPublishedExam = \App\Models\ExamQuestion::query()
            ->where('source_bank_question_id', $question->id)
            ->whereHas('exam', function ($q) {
                $q->where(function ($or) {
                    $or->whereIn('status', ['active', 'scheduled', 'completed'])
                       ->orWhere('is_published', true);
                });
            })
            ->exists();

        if ($usedInPublishedExam && ! auth()->user()->isSuperAdmin()) {
            return redirect()
                ->route('admin.question-banks.questions.index', $bank->id)
                ->with('error', __('exam_bank.guard_used_published_edit_blocked'));
        }

        $data = $this->validateQuestion($request, $bank, $question->id, $question);

        $attachmentPath = $question->attachment_path;
        if ($request->boolean('remove_attachment') && $attachmentPath) {
            Storage::disk('public')->delete($attachmentPath);
            $attachmentPath = null;
        }
        if ($request->hasFile('attachment')) {
            if ($attachmentPath) {
                Storage::disk('public')->delete($attachmentPath);
            }
            $attachmentPath = $request->file('attachment')->store('bank-questions/'.$bank->id, 'public');
        }

        $weekField = QuestionBankClassification::weekField();
        $question->update([
            $weekField => $data[$weekField] ?? null,
            'skill_id' => $data['skill_id'] ?? null,
            'type' => $data['type'],
            'question_code' => $data['question_code'] ?? null,
            'question_content_type' => $data['question_content_type'],
            'is_full_image_question' => false,
            'body_ar' => $data['body_ar'] ?? '',
            'answer_data' => $this->extractAnswerData($data, $request),
            'difficulty' => $data['difficulty'] ?? 1,
            'points' => $data['points'] ?? 1,
            'attachment_path' => $attachmentPath,
            'status' => $data['status'] ?? 'approved',
        ]);

        return $this->questionRedirect($bank, $question, 'success', 'questions.flash.updated');
    }

    public function destroy(int $bankId, int $questionId): RedirectResponse
    {
        $bank     = $this->resolveBank($bankId);
        $question = $bank->questions()->whereKey($questionId)->firstOrFail();
        $this->authorizeQuestionModification($question, $bank);

        // ── Guard 1: archive instead of delete when the question is used in any exam ──
        $isUsed = \App\Models\ExamQuestion::query()
            ->where('source_bank_question_id', $question->id)
            ->exists();

        if ($isUsed) {
            $question->update(['status' => BankQuestion::STATUS_ARCHIVED]);

            return $this->questionRedirect($bank, $question, 'error', 'exam_bank.guard_used_delete_archived');
        }

        $question->delete();

        return $this->questionRedirect($bank, $question, 'success', 'questions.flash.deleted');
    }

    private function questionRedirect(QuestionBank $bank, BankQuestion $question, string $flash, string $message): RedirectResponse
    {
        $response = redirect()
            ->route('admin.question-banks.questions.index', $bank->id)
            ->with($flash, __($message));
        if (config('awwal_plus.sync') && $bank->isKeyedToAwwalPlus() && ($warning = AwwalPlusQuestionSync::localWarning($question->id))) {
            $response->with('warning', $warning);
        }

        return $response;
    }

    /**
     * Duplicate a question inside the same bank.
     */
    public function duplicate(int $bankId, int $questionId): RedirectResponse
    {
        $bank = $this->resolveBank($bankId);
        $this->authorizeBankWrite($bank);
        $question = $bank->questions()->whereKey($questionId)->firstOrFail();

        $except = ['created_at', 'updated_at', 'copied_from_question_id'];
        $copy = $question->replicateWithoutExternalLink(array_merge($except, FixedTermWeek::enabled()
            ? ['semester_id', 'week_id']
            : ['term_number', 'week_number']));
        $copy->status = 'draft';
        $copy->body_ar = $question->body_ar . ' — ' . __('questions.copy_suffix');
        $copy->created_by = auth()->id();
        $copy->save();

        return redirect()
            ->route('admin.question-banks.questions.edit', [$bank->id, $copy->id])
            ->with('success', __('questions.flash.duplicated'));
    }

    /**
     * Preview a question as the student would see it. Returns an HTML fragment
     * intended to be loaded into the modal on the index page.
     */
    public function preview(int $bankId, int $questionId): View
    {
        $bank = $this->resolveBank($bankId);
        $question = $bank->questions()->with(['lesson', 'creator'])->whereKey($questionId)->firstOrFail();

        return view('admin.question-banks.questions._preview', compact('bank', 'question'));
    }

    private function resolveBank(int $bankId): QuestionBank
    {
        $schoolId = $this->activeSchoolId();
        $bank = $this->banks->findScoped($bankId, $schoolId);
        abort_if(! $bank, 404);
        return $bank;
    }

    private function validateQuestion(Request $request, QuestionBank $bank, ?int $ignoreId = null, ?BankQuestion $existing = null): array
    {
        $hasExistingImage = $existing?->attachment_path && ! $request->boolean('remove_attachment');
        $contentType = $this->resolveContentType($request->input('question_content_type'), $hasExistingImage || $request->hasFile('attachment'));
        $isImage = $contentType === 'image';
        $classification = new QuestionBankClassification($bank, $this->activeSchoolId());
        $weeks = $classification->weeks();
        $weekField = QuestionBankClassification::weekField();
        $selectedWeek = $weeks->where('id', $request->integer($weekField));

        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', BankQuestion::TYPES)],
            'question_code' => [
                $isImage ? 'required' : 'nullable',
                'string', 'max:60',
                // Codes must be unique within the same bank (#213).
                Rule::unique('bank_questions', 'question_code')
                    ->where(fn ($q) => $q->where('question_bank_id', $bank->id)->whereNull('deleted_at'))
                    ->ignore($ignoreId),
            ],
            'question_content_type' => ['nullable', 'in:text,image,mixed'],
            'body_ar' => [$isImage ? 'nullable' : 'required', 'string'],
            'difficulty' => ['nullable', 'integer', 'min:1', 'max:3'],
            'points' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'status' => ['nullable', 'in:draft,pending_review,approved,rejected,archived'],
            $weekField => ['nullable', 'integer', Rule::in($weeks->pluck('id')->all())],
            'skill_id' => ['nullable', 'integer', Rule::in($classification->skills($selectedWeek, $existing?->skill_id)->pluck('id')->all())],
            'attachment' => [Rule::requiredIf($contentType !== 'text' && ! $hasExistingImage), 'nullable', 'mimes:jpg,jpeg,png,gif,webp', 'max:10240'],
            'remove_attachment' => ['nullable', 'boolean'],
            'options_ar' => ['nullable', 'array'],
            'options_ar.*' => ['nullable', 'string'],
            'correct' => ['nullable'],
            'correct_index' => ['nullable', 'integer'],
            'essay_answer' => ['nullable', 'string'],
            'matching_left' => ['nullable', 'array'],
            'matching_left.*' => ['nullable', 'string'],
            'matching_right' => ['nullable', 'array'],
            'matching_right.*' => ['nullable', 'string'],
            'blanks' => ['nullable', 'array'],
            'blanks.*' => ['nullable', 'string'],
            'short_answer' => ['nullable', 'string'],
        ], [
            'body_ar.required'      => __('questions.errors.body_ar_required'),
            'attachment.required'  => __('questions.errors.image_required'),
            'question_code.required' => __('questions.errors.code_required_image'),
            'question_code.unique'   => __('questions.errors.code_duplicate'),
            'week_id.in'             => 'الأسبوع المختار لا يتبع الفصل الدراسي للبنك.',
            'week_number.in'         => 'اختر الأسبوع من القائمة.',
            'skill_id.in'            => __('questions.errors.skill_week_mismatch'),
        ]);
        $data['question_content_type'] = $contentType;

        return $data;
    }

    private function resolveContentType(mixed $explicit, bool $hasImage): string
    {
        return in_array($explicit, ['text', 'image', 'mixed'], true)
            ? $explicit
            : ($hasImage ? 'mixed' : 'text');
    }

    private function extractAnswerData(array $data, Request $request): ?array
    {
        switch ($data['type']) {
            case 'mcq':
                $options = array_values(array_filter(
                    $data['options_ar'] ?? [],
                    static fn ($v) => $v !== null && $v !== ''
                ));
                $correct = $data['correct_index'] ?? $data['correct'] ?? null;
                return [
                    'options' => $options,
                    'correct' => is_numeric($correct) ? (int) $correct : null,
                ];

            case 'true_false':
                return ['correct' => $data['correct'] ?? null];

            case 'essay':
                return ['model_answer' => $data['essay_answer'] ?? null];

            case 'short':
                return ['model_answer' => $data['short_answer'] ?? null];

            case 'matching':
                $left = $data['matching_left'] ?? [];
                $right = $data['matching_right'] ?? [];
                $pairs = [];
                $count = max(count($left), count($right));
                for ($i = 0; $i < $count; $i++) {
                    $l = trim((string) ($left[$i] ?? ''));
                    $r = trim((string) ($right[$i] ?? ''));
                    if ($l !== '' && $r !== '') {
                        $pairs[] = ['left' => $l, 'right' => $r];
                    }
                }
                return ['pairs' => $pairs];

            case 'fill_blank':
                $blanks = array_values(array_filter(
                    $data['blanks'] ?? [],
                    static fn ($v) => $v !== null && $v !== ''
                ));
                return ['blanks' => $blanks];
        }
        return null;
    }

    /** Data for the week + skill selects of the question form. */
    private function classification(QuestionBank $bank, BankQuestion $question): array
    {
        $classification = new QuestionBankClassification($bank, $this->activeSchoolId());
        $weeks = $classification->weeks();

        return [
            'weeks' => $weeks,
            'weekField' => QuestionBankClassification::weekField(),
            'skills' => $classification->skills($weeks, $question->skill_id),
        ];
    }
}
