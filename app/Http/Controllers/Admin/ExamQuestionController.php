<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureExamAccess;
use App\Models\BankQuestion;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\QuestionBank;
use App\Models\StudyWeek;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use App\Modules\QuestionBanks\Support\AwwalPlusAccess;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;
use App\Support\FixedTermWeek;
use App\Support\RichText;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;

class ExamQuestionController extends Controller implements HasMiddleware
{
    use HasSchoolScope;

    public function __construct(private QuestionBankRepository $banks) {}

    public static function middleware(): array
    {
        return [EnsureExamAccess::class];
    }

    /**
     * Route-name prefix for links/redirects — teacher.exams when reached under
     * /teacher, admin.exams otherwise. Lets the shared exam views work from both
     * route groups without the teacher hitting the admin-only CheckRole gate.
     */
    private function routePrefix(): string
    {
        return request()->routeIs('teacher.exams.*') ? 'teacher.exams' : 'admin.exams';
    }

    /**
     * Display questions for an exam.
     */
    public function index(Exam $exam)
    {
        $questions = $exam->questions()->with('sourceBankQuestion.passage')->orderBy('order')->get();
        $totalMarks = $questions->sum('marks');
        $routePrefix = $this->routePrefix();

        return view('admin.exams.questions.index', compact('exam', 'questions', 'totalMarks', 'routePrefix'));
    }

    /**
     * Show the form for creating a new question.
     */
    public function create(Exam $exam)
    {
        $nextOrder = $exam->questions()->max('order') + 1;
        $routePrefix = $this->routePrefix();

        return view('admin.exams.questions.create', compact('exam', 'nextOrder', 'routePrefix'));
    }

    /**
     * Store a newly created question.
     */
    public function store(Request $request, Exam $exam)
    {
        $validated = $request->validate([
            'question' => 'required|string',
            'type' => 'required|in:multiple_choice,true_false,short_answer,essay',
            'marks' => 'required|numeric|min:0.5',
            'options' => 'nullable|array',
            'options.*' => 'nullable|string',
            'correct_answer' => 'nullable|string',
            'explanation' => 'nullable|string',
            'order' => 'required|integer|min:0',
        ]);

        // Filter empty options
        if (isset($validated['options'])) {
            $validated['options'] = array_filter($validated['options'], fn($opt) => !empty(trim($opt)));
            $validated['options'] = array_values($validated['options']);
        }

        $exam->questions()->create($validated);

        // Update exam total marks
        $this->updateExamTotalMarks($exam);

        if ($request->has('add_another')) {
            return redirect()->route($this->routePrefix() . '.questions.create', $exam)
                ->with('success', 'تم إضافة السؤال بنجاح. أضف سؤالاً آخر.');
        }

        return redirect()->route($this->routePrefix() . '.questions.index', $exam)
            ->with('success', 'تم إضافة السؤال بنجاح.');
    }

    /**
     * Show the form for editing a question.
     */
    public function edit(Exam $exam, ExamQuestion $question)
    {
        $routePrefix = $this->routePrefix();

        return view('admin.exams.questions.edit', compact('exam', 'question', 'routePrefix'));
    }

    /**
     * Update the specified question.
     */
    public function update(Request $request, Exam $exam, ExamQuestion $question)
    {
        // A question copied with formatting is edited in the rich editor, where the answers are HTML.
        if ($request->input('content_format') === 'html') {
            $options = array_map(fn ($option) => RichText::fromEditor($option), (array) $request->input('options', []));
            $request->merge([
                'question' => RichText::fromEditor($request->input('question'), $question->question) ?: null,
                'options' => $options,
            ] + ($request->input('type') === 'multiple_choice'
                ? ['correct_answer' => $options[$request->input('correct_option')] ?? null]
                : []));
        }
        $fits = fn ($attribute, $value, $fail) => strlen((string) $value) <= 60000 ?: $fail(__('questions.errors.content_bytes'));

        $validated = $request->validate([
            'question' => [$question->image_path ? 'nullable' : 'required', 'string', $fits],
            'type' => 'required|in:multiple_choice,true_false,short_answer,essay',
            'marks' => 'required|numeric|min:0.5',
            'options' => 'nullable|array',
            'options.*' => ['nullable', 'string', $fits],
            'correct_answer' => 'nullable|string',
            'explanation' => 'nullable|string',
            'order' => 'required|integer|min:0',
        ]);

        // Filter empty options
        if (isset($validated['options'])) {
            $validated['options'] = array_filter($validated['options'], fn($opt) => !empty(trim($opt)));
            $validated['options'] = array_values($validated['options']);
        }

        $question->update(['question' => $validated['question'] ?? ''] + $validated);

        // Update exam total marks
        $this->updateExamTotalMarks($exam);

        return redirect()->route($this->routePrefix() . '.questions.index', $exam)
            ->with('success', 'تم تحديث السؤال بنجاح.');
    }

    /**
     * Remove the specified question.
     */
    public function destroy(Exam $exam, ExamQuestion $question)
    {
        $question->delete();

        // Reorder remaining questions
        $exam->questions()->orderBy('order')->get()->each(function ($q, $index) {
            $q->update(['order' => $index + 1]);
        });

        // Update exam total marks
        $this->updateExamTotalMarks($exam);

        return redirect()->route($this->routePrefix() . '.questions.index', $exam)
            ->with('success', 'تم حذف السؤال بنجاح.');
    }

    /**
     * Reorder questions.
     */
    public function reorder(Request $request, Exam $exam)
    {
        $request->validate([
            'questions' => 'required|array',
            'questions.*' => 'exists:exam_questions,id',
        ]);

        foreach ($request->questions as $index => $questionId) {
            $exam->questions()->whereKey($questionId)->update(['order' => $index + 1]);
        }

        return response()->json(['success' => true]);
    }

    /**
     * Duplicate a question.
     */
    public function duplicate(Exam $exam, ExamQuestion $question)
    {
        $newQuestion = $question->replicate();
        $newQuestion->order = $exam->questions()->max('order') + 1;
        $newQuestion->save();

        // Update exam total marks
        $this->updateExamTotalMarks($exam);

        return redirect()->route($this->routePrefix() . '.questions.index', $exam)
            ->with('success', 'تم نسخ السؤال بنجاح.');
    }

    // ─── Bank-picker integration (#217) ──────────────────────────────────────

    /**
     * Bank picker (Al-Awwal Plus style): banks matching the exam's subject + grade + term,
     * then weeks, a question count and an easy/medium/hard split → random questions.
     */
    public function bankPicker(Request $request, Exam $exam)
    {
        $fixed = FixedTermWeek::enabled();
        $banks = $this->matchingBanks($exam)
            ->with('school:id,name')
            ->when(! $fixed, fn ($q) => $q->with('term:id,name'))
            ->withCount(['questions' => fn ($q) => $q->where('status', BankQuestion::STATUS_APPROVED)])
            ->when($request->get('q'), fn ($q, $term) => $q->where('name_ar', 'like', '%' . $term . '%'))
            ->when($request->get('tier'), fn ($q, $tier) => match ($tier) {
                QuestionBank::TIER_OWNER => $q->where('is_owner_bank', true),
                QuestionBank::TIER_PUBLIC => $q->where('is_owner_bank', false)->where('visibility', QuestionBank::VISIBILITY_PUBLIC),
                QuestionBank::TIER_PRIVATE => $q->where('is_owner_bank', false)->where('visibility', QuestionBank::VISIBILITY_PRIVATE),
                default => $q,
            })
            ->orderBy('name_ar')
            ->get();
        // «الأول بلس» banks stay listed but locked until the school has permission.
        $access = new AwwalPlusAccess;
        $schoolId = $this->resolveExamSchool($exam);
        $banks->each(fn ($bank) => $bank->setAttribute('locked', ! $access->canUseBank(auth()->user(), $bank, $schoolId)));
        $ownerLocked = ! $banks->where('is_owner_bank', true)->contains('locked', false);

        $fixedWeeks = $fixed
            ? collect(FixedTermWeek::weeks())->map(fn ($name, $number) => (object) ['id' => $number, 'name' => $name])
            : null;
        $weeksByTerm = $fixed ? collect() : StudyWeek::whereIn('academic_term_id', $banks->pluck('semester_id')->filter()->unique())
            ->orderBy('sort_order')->get(['id', 'academic_term_id', 'name'])->groupBy('academic_term_id');
        $weekColumn = $fixed ? 'week_number' : 'week_id';
        // [bank id => rows of week, level (0 = none) and total]
        $levelCounts = BankQuestion::query()
            ->whereIn('question_bank_id', $banks->modelKeys())
            ->where('status', BankQuestion::STATUS_APPROVED)
            ->selectRaw("question_bank_id, {$weekColumn} as week, COALESCE(difficulty, 0) as level, COUNT(*) as total")
            ->groupBy('question_bank_id', 'week', 'level')
            ->toBase()->get()->groupBy('question_bank_id');

        $exam->load($fixed ? ['subject:id,name'] : ['subject:id,name', 'term:id,name']);
        $routePrefix = $this->routePrefix();

        return view('admin.exams.questions.bank-picker', compact('exam', 'banks', 'fixedWeeks', 'weeksByTerm', 'levelCounts', 'routePrefix', 'ownerLocked'));
    }

    /** One page of a bank's approved questions (all weeks or one) for choosing by hand. */
    public function bankQuestions(Request $request, Exam $exam)
    {
        $data = $request->validate(['bank_id' => ['required', 'integer'], 'week' => ['nullable', 'integer']]);
        $bank = $this->matchingBanks($exam)->findOrFail($data['bank_id']);
        abort_unless((new AwwalPlusAccess)->canUseBank($request->user(), $bank, $this->resolveExamSchool($exam)), 403, __('question_banks.access_not_granted'));

        $weekColumn = FixedTermWeek::enabled() ? 'week_number' : 'week_id';
        $questions = $bank->questions()
            ->where('status', BankQuestion::STATUS_APPROVED)
            ->when($data['week'] ?? null, fn ($q, $week) => $q->where($weekColumn, $week))
            ->with(['skill', 'lesson', 'passage'])
            ->orderBy('id')->paginate(50)->withQueryString();
        $usedIds = $this->usedBankQuestionIds($exam);

        return view('admin.exams.questions._bank-questions', compact('questions', 'usedIds', 'weekColumn', 'bank'));
    }

    private function usedBankQuestionIds(Exam $exam): array
    {
        return $exam->questions()->whereNotNull('source_bank_question_id')->pluck('source_bank_question_id')->all();
    }

    /** Copy the questions chosen by hand; ids outside the banks this user may use here are dropped. */
    private function addChosenFromBank(Request $request, Exam $exam)
    {
        $ids = array_unique($request->validate([
            'question_ids' => ['required', 'array', 'max:200'],
            'question_ids.*' => ['integer'],
        ], [
            'question_ids.required' => 'اختر سؤالًا واحدًا على الأقل.',
            'question_ids.max' => 'يمكن إضافة 200 سؤال كحد أقصى في المرة الواحدة.',
        ])['question_ids']);

        $access = new AwwalPlusAccess;
        $schoolId = $this->resolveExamSchool($exam);
        $banks = $this->matchingBanks($exam)
            ->whereIn('id', BankQuestion::whereKey($ids)->select('question_bank_id'))->get()
            ->filter(fn ($bank) => $access->canUseBank($request->user(), $bank, $schoolId));
        $chosen = BankQuestion::whereKey($ids)
            ->whereIn('question_bank_id', $banks->modelKeys())
            ->where('status', BankQuestion::STATUS_APPROVED)
            ->whereIn('type', BankQuestion::TYPES)
            ->whereNotIn('id', $this->usedBankQuestionIds($exam))
            ->get();
        if ($chosen->isEmpty()) {
            return back()->withInput()->withErrors(['question_ids' => 'الأسئلة المختارة غير متاحة أو مضافة إلى الاختبار من قبل.']);
        }

        $added = $this->copyIntoExam($exam, $chosen->sortBy(fn ($q) => [$q->passage_id ?? PHP_INT_MAX, $q->id])->values());
        $skipped = count($ids) - $added;

        return redirect()->route($this->routePrefix().'.questions.index', $exam)
            ->with('success', "تمت إضافة الأسئلة: {$added}.".($skipped ? " الأسئلة التي لم تُضف لأنها غير متاحة أو مضافة إلى الاختبار من قبل: {$skipped}." : ''));
    }

    /**
     * Pick random approved questions from the chosen banks/weeks by the difficulty split
     * and copy them into the exam. A short level is filled from the other levels.
     */
    public function addFromBank(Request $request, Exam $exam)
    {
        if ($request->input('mode') === 'manual') {
            return $this->addChosenFromBank($request, $exam);
        }

        $fixed = FixedTermWeek::enabled();
        $data = $request->validate([
            'bank_ids'   => ['required', 'array', 'min:1'],
            'bank_ids.*' => ['integer'],
            'weeks'      => ['bail', 'array', function ($attribute, $value, $fail) {
                foreach (array_keys($value) as $bankId) {
                    if (! ctype_digit((string) $bankId) || $bankId < 1) {
                        $fail('الأسابيع المختارة يجب أن ترتبط ببنك أسئلة.');
                        break;
                    }
                }
            }],
            'weeks.*'   => ['array'],
            'weeks.*.*' => $fixed ? ['integer', 'between:1,19'] : ['integer'],
            'count'      => ['required', 'integer', 'min:1', 'max:200'],
            'easy'       => ['required', 'integer', 'min:0', 'max:100'],
            'medium'     => ['required', 'integer', 'min:0', 'max:100'],
            'hard'       => ['required', 'integer', 'min:0', 'max:100'],
        ], [
            'bank_ids.required' => 'اختر بنكًا واحدًا على الأقل.',
            ...($fixed ? [
                'weeks.*.*.integer' => 'اختر أسبوعًا من 1 إلى 19.',
                'weeks.*.*.between' => 'اختر أسبوعًا من 1 إلى 19.',
            ] : []),
        ]);
        if ($data['easy'] + $data['medium'] + $data['hard'] !== 100) {
            return back()->withInput()->withErrors(['easy' => 'مجموع نسب المستويات يجب أن يساوي 100%.']);
        }

        $access = new AwwalPlusAccess;
        $schoolId = $this->resolveExamSchool($exam);
        $matchingBanks = $this->matchingBanks($exam)->whereIn('id', $data['bank_ids'])->get(['id', 'semester_id', 'is_owner_bank']);
        if ($matchingBanks->isEmpty()) {
            return back()->withInput()->withErrors(['bank_ids' => 'البنوك المختارة غير متاحة لهذا الاختبار.']);
        }

        $banks = $matchingBanks->filter(fn ($bank) => $access->canUseBank(auth()->user(), $bank, $schoolId));
        abort_if($banks->isEmpty(), 403, __('question_banks.access_not_granted'));

        $chosenWeeks = collect($data['weeks'] ?? []);
        $weekTerms = $fixed ? null : StudyWeek::whereIn('id', $chosenWeeks->flatten()->unique())->pluck('academic_term_id', 'id');
        $weekColumn = $fixed ? 'week_number' : 'week_id';

        $pool = BankQuestion::query()
            ->where(function ($query) use ($banks, $chosenWeeks, $weekTerms, $weekColumn) {
                foreach ($banks as $bank) {
                    $weeks = collect($chosenWeeks->get($bank->id, []));
                    if ($weekTerms !== null) {
                        $weeks = $weeks->filter(fn ($id) => $bank->semester_id && $weekTerms->get($id) == $bank->semester_id);
                    }
                    $query->orWhere(fn ($branch) => $branch->where('question_bank_id', $bank->id)
                        ->when($weeks->isNotEmpty(), fn ($q) => $q->whereIn($weekColumn, $weeks)));
                }
            })
            ->where('status', BankQuestion::STATUS_APPROVED)
            ->whereIn('type', BankQuestion::TYPES)
            ->whereNotIn('id', $this->usedBankQuestionIds($exam))
            ->get()
            ->shuffle();

        $picked = self::pickByDifficulty($pool, $data['count'], [1 => $data['easy'], 2 => $data['medium'], 3 => $data['hard']]);

        if ($picked->isEmpty()) {
            return back()->withInput()->withErrors(['count' => 'لا توجد أسئلة معتمدة جديدة في البنوك والأسابيع المختارة.']);
        }

        $added = $this->copyIntoExam($exam, $picked->sortBy(fn ($q) => [$q->passage_id ?? PHP_INT_MAX, $q->id])->values());

        $labels = [1 => 'سهل', 2 => 'متوسط', 3 => 'صعب', 0 => 'بدون مستوى'];
        $parts = $picked->groupBy(fn ($q) => (int) $q->difficulty)->sortKeys()
            ->map(fn ($g, $d) => ($labels[$d] ?? $labels[0]) . ': ' . $g->count())
            ->values()->implode('، ');
        $msg = "تمت إضافة الأسئلة: {$added} ({$parts}).";
        if ($added < $data['count']) {
            $msg .= " المطلوب {$data['count']} والمتاح {$added} فقط.";
        }
        $target = self::levelTargets($data['count'], [1 => $data['easy'], 2 => $data['medium'], 3 => $data['hard']]);
        $short = collect($target)->filter(fn ($n, $d) => $picked->where('difficulty', $d)->count() < $n)->keys();
        if ($short->isNotEmpty() && $added > 0) {
            $msg .= ' لم يكفِ عدد أسئلة المستوى (' . $short->map(fn ($d) => $labels[$d])->implode('، ') . ') فاستُكمل من المستويات الأخرى.';
        }

        return redirect()->route($this->routePrefix() . '.questions.index', $exam)->with('success', $msg);
    }

    /** Questions wanted per level: rounded shares, hard takes the remainder (Al-Awwal rule). */
    public static function levelTargets(int $count, array $percent): array
    {
        $easy = (int) round($count * $percent[1] / 100);
        $medium = min($count - $easy, (int) round($count * $percent[2] / 100));

        return [1 => $easy, 2 => $medium, 3 => $count - $easy - $medium];
    }

    /** Take each level's share from a shuffled pool, then fill any shortfall from what is left. */
    public static function pickByDifficulty(\Illuminate\Support\Collection $pool, int $count, array $percent): \Illuminate\Support\Collection
    {
        $picked = collect();
        foreach (self::levelTargets($count, $percent) as $level => $n) {
            $picked = $picked->merge($pool->where('difficulty', $level)->take($n));
        }
        $ids = $picked->pluck('id')->all();

        return $picked->merge($pool->whereNotIn('id', $ids)->take($count - $picked->count()))->values();
    }

    /**
     * Visible, active banks matching the exam's subject name, grade and, in fixed mode, term number.
     */
    private function matchingBanks(Exam $exam)
    {
        $bankIds = $this->banks->visibleBankIds($this->resolveExamSchool($exam));
        $subjectName = $exam->subject?->name;
        $termNumber = FixedTermWeek::enabled() ? $exam->term_number : null;

        return QuestionBank::query()
            ->whereIn('id', $bankIds ?: [0])
            ->when($subjectName, fn ($q) => $q->where(fn ($w) => $w->whereDoesntHave('subjects')
                ->orWhereHas('subjects', fn ($s) => $s->where('subjects.name', $subjectName))))
            ->when($exam->grade_level, fn ($q, $g) => $q->where(fn ($w) => $w->whereNull('grade_level')->orWhere('grade_level', $g)))
            ->when($termNumber, fn ($q, $n) => $q->where(fn ($w) => $w->whereNull('term_number')->orWhere('term_number', $n)));
    }

    /** Copy bank questions into exam_questions (same mapping as before); returns how many were added. */
    private function copyIntoExam(Exam $exam, $bankQuestions): int
    {
        $nextOrder = $exam->questions()->max('order') + 1;
        $added = 0;

        foreach ($bankQuestions as $bq) {
            [$examType, $options, $correctAnswer] = $this->mapBankToExamQuestion($bq);
            if ($examType === null) {
                continue;
            }

            $exam->questions()->create([
                'question'                => $bq->body_ar ?? $bq->body_en ?? '',
                'image_path'              => in_array($bq->question_content_type, ['image', 'mixed'], true) ? $bq->attachment_path : null,
                'type'                    => $examType,
                'options'                 => $options,
                'correct_answer'          => $correctAnswer,
                'marks'                   => (float) ($bq->points ?? 1),
                'explanation'             => null,
                'order'                   => $nextOrder++,
                'source_bank_question_id' => $bq->id,
            ]);
            $added++;
        }

        $this->updateExamTotalMarks($exam);

        return $added;
    }

    /**
     * Map a BankQuestion to (examType, options, correctAnswer).
     * Returns [null, null, null] to skip an unmappable question.
     *
     * Mapping:
     *   mcq        → multiple_choice  — options from answer_data.options, correct from answer_data.correct (index)
     *   true_false → true_false       — correct from answer_data.correct ('true'/'false')
     *   short      → short_answer     — correct from answer_data.model_answer
     *   essay      → essay            — correct = model answer (informational)
     *   matching   → essay            — body + pairs serialised into question text (no native matching)
     *   fill_blank → short_answer     — blanks joined with " / " as the correct answer hint
     */
    private function mapBankToExamQuestion(BankQuestion $bq): array
    {
        $data = $bq->answer_data ?? [];

        return match ($bq->type) {
            'mcq' => (function () use ($bq, $data) {
                $opts    = $data['options'] ?? [];
                $correct = null;
                if (isset($data['correct']) && isset($opts[$data['correct']])) {
                    $correct = $opts[$data['correct']];
                }
                return ['multiple_choice', $opts ?: null, $correct];
            })(),

            'true_false' => ['true_false', null, $data['correct'] ?? null],

            'short' => ['short_answer', null, $data['model_answer'] ?? null],

            'essay' => ['essay', null, $data['model_answer'] ?? null],

            'matching' => (function () use ($bq, $data) {
                // Store matching pairs inside the question text as a table note.
                $pairs = $data['pairs'] ?? [];
                $note  = '';
                if ($pairs) {
                    $note = "\n\n[جدول التوصيل]\n";
                    foreach ($pairs as $pair) {
                        $note .= ($pair['left'] ?? '') . ' ⟷ ' . ($pair['right'] ?? '') . "\n";
                    }
                }
                return ['essay', null, $note ?: null];
            })(),

            'fill_blank' => (function () use ($data) {
                $blanks = $data['blanks'] ?? [];
                return ['short_answer', null, implode(' / ', array_filter($blanks)) ?: null];
            })(),

            default => [null, null, null],
        };
    }

    /**
     * Resolve the school to scope bank questions by, enforcing tenant access.
     *
     * - Super-admin operates on the exam's own school regardless of the active school.
     * - A scoped admin/teacher must have an active school that matches the exam's.
     * Returns the effective school id, or aborts 403 on a cross-tenant attempt.
     */
    private function resolveExamSchool(Exam $exam): int
    {
        // A class is school-scoped through its section: class.section_id → sections.school_id.
        $examSchoolId = $exam->classRoom?->section?->school_id ?? null;
        if (! $examSchoolId) {
            abort(403, 'لا يمكن تحديد مدرسة هذا الاختبار.');
        }

        if (auth()->user()->isSuperAdmin()) {
            return (int) $examSchoolId;
        }

        $schoolId = $this->activeSchoolId();
        abort_if($schoolId === null, 403, 'لم يتم تحديد المدرسة.');
        abort_if((int) $examSchoolId !== (int) $schoolId, 403, 'لا يمكن الوصول إلى هذا الاختبار.');

        return (int) $schoolId;
    }

    /**
     * Update exam total marks based on questions.
     */
    private function updateExamTotalMarks(Exam $exam): void
    {
        $exam->syncMarks();
        app(\App\Modules\Gamification\Hooks\ExamPointHooks::class)->examChanged($exam);
    }
}
