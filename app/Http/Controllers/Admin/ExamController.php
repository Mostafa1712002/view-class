<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureExamAccess;
use App\Models\Exam;
use App\Models\GradeReport;
use App\Models\Notification;
use App\Models\StudentGradeValue;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;
use App\Modules\Users\Controllers\Concerns\ResolvesTeacherStudents;
use App\Models\ExamQuestion;
use App\Models\StudentExam;
use App\Models\Subject;
use App\Models\ClassRoom;
use App\Models\AcademicYear;
use App\Models\AcademicTerm;
use App\Models\Section;
use App\Models\User;
use App\Support\FixedTermWeek;
use App\Services\ExamAttempts;
use App\Modules\Users\Support\StaffAccess;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExamController extends Controller implements HasMiddleware
{
    use HasSchoolScope, ResolvesTeacherStudents;

    private const MESSAGES = [
        'pass_percentage.*' => 'أدخل نسبة النجاح رقمًا صحيحًا من 1 إلى 100.',
        'term_number.required' => 'اختر الفصل الدراسي.',
        'term_number.integer' => 'اختر الفصل الدراسي من القائمة.',
        'term_number.in' => 'اختر الفصل الدراسي من القائمة.',
    ];

    public static function middleware(): array
    {
        return [EnsureExamAccess::class];
    }

    private function managesSchoolExams(): bool
    {
        return EnsureExamAccess::managesSchool(Auth::user());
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
     * Display a listing of exams.
     */
    public function index(Request $request)
    {
        $schoolId = $this->scopedSchoolId();
        $query = Exam::with(['teacher', 'subject', 'classRoom', 'academicYear'])
            ->withCount('questions')
            ->when($schoolId, fn ($q) => $q->whereHas('classRoom.section', fn ($s) => $s->where('school_id', $schoolId)));

        // Filter by teacher for non-admin users
        if (!$this->managesSchoolExams()) {
            $query->where('teacher_id', Auth::id());
        }

        $filters = [
            'grade_level' => $request->input('grade_level'),
            'teacher_id'  => $request->input('teacher_id'),
            'subject_id'  => $request->input('subject_id'),
            'class_id'    => $request->input('class_id'),
            'type'        => $request->input('type'),
            'status'      => $request->input('status'),
        ];

        if (! empty($filters['grade_level'])) {
            $gl = $filters['grade_level'];
            $query->whereHas('classRoom', fn ($q) => $q->where('grade_level', $gl));
        }
        if (! empty($filters['teacher_id'])) {
            $query->where('teacher_id', $filters['teacher_id']);
        }
        if (! empty($filters['subject_id'])) {
            $query->where('subject_id', $filters['subject_id']);
        }
        if (! empty($filters['class_id'])) {
            $query->where('class_id', $filters['class_id']);
        }
        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $exams = $query->latest()->paginate(15)->withQueryString();

        // Stats — show the same totals regardless of filters so tiles stay stable.
        $statsBase = Exam::query()
            ->when($schoolId, fn ($q) => $q->whereHas('classRoom.section', fn ($s) => $s->where('school_id', $schoolId)));
        if (! $this->managesSchoolExams()) {
            $statsBase->where('teacher_id', Auth::id());
        }
        $stats = [
            'total'     => (clone $statsBase)->count(),
            'published' => (clone $statsBase)->where('is_published', true)->count(),
            'active'    => (clone $statsBase)->where('status', 'active')->count(),
            'upcoming'  => (clone $statsBase)->where('start_time', '>', now())->count(),
        ];

        [$subjects, $classes] = $this->formOptions($schoolId);
        $teachers = User::whereHas('roles', fn ($q) => $q->where('slug', 'teacher'))
            ->when($schoolId, fn ($q) => $q->where('school_id', $schoolId))
            ->orderBy('name')->get(['id', 'name']);

        $routePrefix = $this->routePrefix();

        return view('admin.exams.index', compact(
            'exams', 'subjects', 'classes', 'teachers', 'filters', 'stats', 'routePrefix'
        ));
    }

    /**
     * «جدول الاختبارات» — read-only list of scheduled exams by date. Creating and
     * managing the exams themselves happens under /admin/online-exams.
     */
    public function schedule(Request $request)
    {
        $filters = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'class_id' => ['nullable', 'integer'],
            'subject_id' => ['nullable', 'integer'],
        ]);
        $filters['date_from'] ??= now()->toDateString();
        $schoolId = $this->scopedSchoolId();

        $exams = Exam::with(['subject', 'classRoom', 'teacher'])
            ->whereNotNull('start_time')
            // classes have no school_id; the school comes through the class's grade (section).
            ->when($schoolId, fn ($q) => $q->whereHas('classRoom.section', fn ($s) => $s->where('school_id', $schoolId)))
            ->whereDate('start_time', '>=', $filters['date_from'])
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->whereDate('start_time', '<=', $d))
            ->when($filters['class_id'] ?? null, fn ($q, $id) => $q->where('class_id', $id))
            ->when($filters['subject_id'] ?? null, fn ($q, $id) => $q->where('subject_id', $id))
            ->orderBy('start_time')
            ->paginate(30)->withQueryString();

        $classes = ClassRoom::when($schoolId, fn ($q) => $q->whereHas('section', fn ($s) => $s->where('school_id', $schoolId)))->orderBy('name')->get();
        $subjects = Subject::when($schoolId, fn ($q) => $q->where('school_id', $schoolId))->orderBy('name')->get();

        return view('admin.exams.schedule', compact('exams', 'filters', 'classes', 'subjects'));
    }

    /** Old /admin/exams/{exam}/... URLs now live under /admin/online-exams. */
    public function legacyRedirect(Request $request, string $path)
    {
        $query = $request->getQueryString();

        return redirect('/admin/online-exams/'.$path.($query ? '?'.$query : ''), 301);
    }

    /**
     * «طلاب محددين»: validated student ids (empty = whole class). Ids must be
     * students of the chosen class inside the active school, else 422.
     *
     * @return array<int,int>
     */
    private function resolveTargetStudents(Request $request, int $classId): array
    {
        if ($request->input('target_mode') !== 'students') {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', (array) $request->input('student_ids', []))));
        if ($ids === []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['student_ids' => 'اختر طالبًا واحدًا على الأقل.']);
        }
        $schoolId = $this->scopedSchoolId();
        $valid = $this->classStudentsQuery($classId, $schoolId)->whereKey($ids)->count();
        abort_unless($valid === count($ids), 422, 'طلاب غير تابعين للصف أو للمدرسة.');

        return $ids;
    }

    private function classStudentsQuery(?int $classId, ?int $schoolId)
    {
        return User::query()
            ->when($schoolId, fn ($q) => $q->where('school_id', $schoolId))
            ->whereHas('roles', fn ($q) => $q->where('slug', 'student'))
            ->when($classId, fn ($q) => $q->where(fn ($w) => $w->where('class_room_id', $classId)
                ->orWhereHas('enrolledClasses', fn ($c) => $c->where('classes.id', $classId))));
    }

    /** Student picker data for the create/edit forms (filtered by class client-side). */
    private function studentOptions(): array
    {
        return $this->classStudentsQuery(null, $this->scopedSchoolId())->with('enrolledClasses')->orderBy('name')->get()
            ->map(fn (User $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'classes' => $s->enrolledClasses->pluck('id')->push($s->class_room_id)->filter()->unique()->values(),
            ])->values()->all();
    }

    /**
     * Subject / class / academic-year lists of one school — the header's active
     * school, or every school when a super-admin has none selected.
     */
    private function formOptions(?int $schoolId): array
    {
        return [
            Subject::when($schoolId, fn ($q) => $q->where('school_id', $schoolId))->orderBy('name')->get(),
            ClassRoom::when($schoolId, fn ($q) => $q->whereHas('section', fn ($s) => $s->where('school_id', $schoolId)))->orderBy('name')->get(),
            // Terms of the school's academic years — same source as the question-bank term select.
            FixedTermWeek::enabled() ? FixedTermWeek::terms() : AcademicTerm::with('academicYear:id,name')
                ->forSchool($schoolId)
                ->orderBy('academic_year_id', 'desc')->orderBy('sort_order')->get(),
        ];
    }

    /** Server-side twin of formOptions(): the picked ids must belong to that school. */
    private function schoolRules(?int $schoolId): array
    {
        if (! $schoolId) {
            return [];
        }

        return [
            'subject_id' => ['required', Rule::exists('subjects', 'id')->where('school_id', $schoolId)],
            'class_id' => ['required', Rule::exists('classes', 'id')->whereIn('section_id', Section::where('school_id', $schoolId)->pluck('id')->all())],
            ...(! FixedTermWeek::enabled() ? [
                'semester_id' => ['required', Rule::exists('academic_terms', 'id')->whereIn('academic_year_id', AcademicYear::ownedBySchoolOrPlatform($schoolId)->select('id'))],
            ] : []),
        ];
    }

    private function termRules(?Exam $exam = null): array
    {
        if (! FixedTermWeek::enabled()) {
            return ['semester_id' => 'required|exists:academic_terms,id'];
        }

        $terms = array_keys(FixedTermWeek::terms());
        if ($exam?->term_number === 3) {
            $terms[] = 3;
        }

        return ['term_number' => ['required', 'integer', Rule::in($terms)]];
    }

    /** A super-admin may open an exam of another school than the header one — keep that exam's own school. */
    private function examSchoolId(Exam $exam): ?int
    {
        return auth()->user()->isSuperAdmin()
            ? ($exam->classRoom?->section?->school_id ?? $this->scopedSchoolId())
            : $this->scopedSchoolId();
    }

    /**
     * Show the form for creating a new exam.
     */
    public function create()
    {
        [$subjects, $classes, $terms] = $this->formOptions($this->scopedSchoolId());
        $routePrefix = $this->routePrefix();

        $studentOptions = $this->studentOptions();

        return view('admin.exams.create', compact('subjects', 'classes', 'terms', 'routePrefix', 'studentOptions'));
    }

    /**
     * Store a newly created exam.
     */
    public function store(Request $request)
    {
        $schoolId = $this->scopedSchoolId();
        $validated = $request->validate($this->schoolRules($schoolId) + [
            'title' => 'required|string|max:255',
            'subject_id' => 'required|exists:subjects,id',
            'class_id' => 'required|exists:classes,id',
            'grade_level' => 'required|integer|min:1|max:12',
            ...$this->termRules(),
            'pass_percentage' => 'required|integer|between:1,100',
            'type' => 'required|in:quiz,midterm,final,assignment,homework',
            'description' => 'nullable|string',
            'duration_minutes' => 'nullable|integer|min:1',
            'start_time' => 'nullable|date',
            'end_time' => 'nullable|date|after:start_time',
            'attempts_allowed' => 'required|integer|min:1|max:10',
            'max_exit_attempts' => 'required|integer|min:1|max:50',
            'shuffle_questions' => 'boolean',
            'shuffle_answers' => 'boolean',
            'show_results' => 'boolean',
            'target_mode' => 'nullable|in:class,students',
            'student_ids' => 'nullable|array',
            'student_ids.*' => 'integer',
        ], self::MESSAGES);
        $studentIds = $this->resolveTargetStudents($request, (int) $validated['class_id']);
        unset($validated['target_mode'], $validated['student_ids']);
        if (FixedTermWeek::enabled()) {
            $schoolId ??= ClassRoom::find($validated['class_id'])?->section?->school_id;
            $year = $schoolId === null ? null : AcademicYear::currentForSchool($schoolId);
            if ($year === null) {
                throw ValidationException::withMessages(['term_number' => 'لا يوجد عام دراسي حالي لهذه المدرسة.']);
            }
            $validated['academic_year_id'] = $year->id;
            $validated['semester_id'] = null;
        } else {
            $validated['academic_year_id'] = AcademicTerm::whereKey($validated['semester_id'])->value('academic_year_id');
        }

        $validated['total_marks'] = 0; // follows the questions (Exam::syncMarks)
        $validated['teacher_id'] = Auth::id();
        $validated['shuffle_questions'] = $request->boolean('shuffle_questions');
        $validated['shuffle_answers'] = $request->boolean('shuffle_answers');
        $validated['show_results'] = $request->boolean('show_results');

        $exam = Exam::create($validated);
        $exam->targetStudents()->sync($studentIds);

        return redirect()->route($this->routePrefix() . '.questions.index', $exam)
            ->with('success', 'تم إنشاء الاختبار بنجاح. أضف الأسئلة الآن.');
    }

    /**
     * Display the specified exam.
     */
    public function show(Exam $exam)
    {
        $exam->load(['teacher', 'subject', 'classRoom', 'academicYear', 'questions.sourceBankQuestion.passage', 'studentExams.student']);

        $counted = StudentExam::counted($exam->studentExams);
        $graded = $counted->where('status', 'graded');
        $statistics = [
            'total_students' => $counted->count(),
            'completed' => $graded->count(),
            'in_progress' => $counted->where('status', 'in_progress')->count(),
            'not_started' => $counted->where('status', 'not_started')->count(),
            'average_score' => $graded->avg('percentage'),
            'highest_score' => $graded->max('percentage'),
            'lowest_score' => $graded->min('percentage'),
            'pass_rate' => $exam->pass_marks
                ? $graded->where('score', '>=', $exam->pass_marks)->count() / max(1, $graded->count()) * 100
                : null,
        ];

        $routePrefix = $this->routePrefix();

        return view('admin.exams.show', compact('exam', 'statistics', 'routePrefix', 'counted'));
    }

    /**
     * Show the form for editing the specified exam.
     */
    public function edit(Exam $exam)
    {
        [$subjects, $classes, $terms] = $this->formOptions($this->examSchoolId($exam));
        $routePrefix = $this->routePrefix();

        $studentOptions = $this->studentOptions();
        $exam->load('targetStudents:id');

        return view('admin.exams.edit', compact('exam', 'subjects', 'classes', 'terms', 'routePrefix', 'studentOptions'));
    }

    /**
     * Update the specified exam.
     */
    public function update(Request $request, Exam $exam)
    {
        $validated = $request->validate($this->schoolRules($this->examSchoolId($exam)) + [
            'title' => 'required|string|max:255',
            'subject_id' => 'required|exists:subjects,id',
            'class_id' => 'required|exists:classes,id',
            'grade_level' => 'required|integer|min:1|max:12',
            ...$this->termRules($exam),
            // Blank is only for older exams that never had a percentage: their pass mark stays.
            'pass_percentage' => ($exam->pass_percentage === null ? 'nullable' : 'required').'|integer|between:1,100',
            'type' => 'required|in:quiz,midterm,final,assignment,homework',
            'description' => 'nullable|string',
            'duration_minutes' => 'nullable|integer|min:1',
            'start_time' => 'nullable|date',
            'end_time' => 'nullable|date|after:start_time',
            'attempts_allowed' => 'required|integer|min:1|max:10',
            'max_exit_attempts' => 'required|integer|min:1|max:50',
            'shuffle_questions' => 'boolean',
            'shuffle_answers' => 'boolean',
            'show_results' => 'boolean',
            'target_mode' => 'nullable|in:class,students',
            'student_ids' => 'nullable|array',
            'student_ids.*' => 'integer',
        ], self::MESSAGES);
        $studentIds = $this->resolveTargetStudents($request, (int) $validated['class_id']);
        unset($validated['target_mode'], $validated['student_ids']);
        if (FixedTermWeek::enabled()) {
            $validated['semester_id'] = null;
        } else {
            $validated['academic_year_id'] = AcademicTerm::whereKey($validated['semester_id'])->value('academic_year_id');
        }

        $validated['shuffle_questions'] = $request->boolean('shuffle_questions');
        $validated['shuffle_answers'] = $request->boolean('shuffle_answers');
        $validated['show_results'] = $request->boolean('show_results');

        $exam->update($validated);
        $exam->targetStudents()->sync($studentIds);
        app(\App\Modules\Gamification\Hooks\ExamPointHooks::class)->examChanged($exam);
        $this->notifyStudents($exam);

        return redirect()->route($this->routePrefix() . '.show', $exam)
            ->with('success', 'تم تحديث الاختبار بنجاح.');
    }

    /**
     * Remove the specified exam.
     */
    public function destroy(Exam $exam)
    {
        $exam->delete();
        app(\App\Modules\Gamification\Hooks\ExamPointHooks::class)->examDeleted($exam->id);

        return redirect()->route($this->routePrefix() . '.index')
            ->with('success', 'تم حذف الاختبار بنجاح.');
    }

    /**
     * Publish the exam.
     */
    public function publish(Exam $exam)
    {
        if ($exam->questions()->count() === 0) {
            return back()->with('error', 'لا يمكن نشر اختبار بدون أسئلة.');
        }

        $exam->update([
            'is_published' => true,
            'status' => 'scheduled',
        ]);
        $this->notifyStudents($exam);

        return back()->with('success', 'تم نشر الاختبار بنجاح.');
    }

    /** In-app notice, once per student and exam, to those who can now see the exam in their list. */
    private function notifyStudents(Exam $exam): void
    {
        if (! $exam->is_published || ! in_array($exam->status, ['scheduled', 'active'], true) || $exam->end_time?->isPast()) {
            return;
        }

        // Straight on the pivot, like Exam::scopeVisibleToStudent.
        $targets = DB::table('exam_students')->where('exam_id', $exam->id)->pluck('student_id');
        $students = $this->classStudentsQuery($exam->class_id, $exam->schoolId())
            ->when($targets->isNotEmpty(), fn ($q) => $q->whereKey($targets))
            ->get(['users.id']);

        DB::transaction(function () use ($exam, $students) {
            foreach ($students as $student) {
                if (DB::table('exam_notified_students')->insertOrIgnore(['exam_id' => $exam->id, 'student_id' => $student->id])) {
                    Notification::sendExamPublished($student, $exam);
                }
            }
        });
    }

    /**
     * Unpublish the exam.
     */
    public function unpublish(Exam $exam)
    {
        $exam->update([
            'is_published' => false,
            'status' => 'draft',
        ]);

        return back()->with('success', 'تم إلغاء نشر الاختبار.');
    }

    /**
     * Activate the exam.
     */
    public function activate(Exam $exam)
    {
        $exam->update(['status' => 'active']);

        return back()->with('success', 'تم تفعيل الاختبار.');
    }

    /**
     * Complete the exam.
     */
    public function complete(Exam $exam)
    {
        $exam->update(['status' => 'completed']);

        return back()->with('success', 'تم إنهاء الاختبار.');
    }

    /**
     * Display exam results.
     */
    public function results(Exam $exam)
    {
        $gradeReports = $this->gradeReportsForExam($exam)
            ->with(['columns' => fn ($q) => $q->where('type', 'numeric')])->get();

        app(ExamAttempts::class)->finishOverdue($exam->id);

        $exam->load(['questions', 'studentExams' => function ($query) {
            $query->with(['student', 'answers.question.sourceBankQuestion.passage', 'exitAttempts' => function ($q) {
                $q->orderBy('occurred_at');
            }])->orderBy('score', 'desc');
        }]);

        $routePrefix = $this->routePrefix();

        $counted = StudentExam::counted($exam->studentExams);
        $multipleAttempts = $exam->studentExams->count() > $counted->count();
        $canMark = $this->canMark($exam);

        return view('admin.exams.results', compact('exam', 'routePrefix', 'gradeReports', 'counted', 'multipleAttempts', 'canMark'));
    }

    private function gradeReportsForExam(Exam $exam)
    {
        $schoolId = $this->scopedSchoolId();
        $examSchoolId = $exam->schoolId();
        abort_if($examSchoolId === null, 404);
        abort_if($schoolId !== null && $examSchoolId !== $schoolId, 404);

        $query = GradeReport::where('school_id', $examSchoolId);
        if (! $this->managesSchoolExams()) {
            abort_unless((int) $exam->teacher_id === Auth::id(), 403);
            $query->whereIn('class_id', $this->teachingClassIds(Auth::id()));
        }

        return $query->when($exam->class_id, fn ($q) => $q
            ->orderByRaw('CASE WHEN class_id = ? THEN 0 ELSE 1 END', [$exam->class_id]))
            ->orderBy('title');
    }

    public function pushToGradeReport(Request $request, Exam $exam)
    {
        $reports = $this->gradeReportsForExam($exam);
        $data = $request->validate([
            'grade_report_id' => ['required', 'integer'],
            'grade_report_column_id' => ['required', 'integer'],
        ]);
        $report = $reports->findOrFail($data['grade_report_id']);
        $column = $report->columns()->where('type', 'numeric')
            ->findOrFail($data['grade_report_column_id']);
        if ($report->is_locked) {
            return back()->withErrors(['grade_report_id' => __('grades_admin.report_locked')]);
        }
        if ($exam->total_marks <= 0 || $column->max_score === null) {
            return back()->withErrors(['grade_report_column_id' => __('exam_transfer.invalid_scale')]);
        }

        $attempts = StudentExam::counted($exam->studentExams()->where('status', 'graded')->whereNotNull('score')->get());
        DB::transaction(function () use ($attempts, $exam, $report, $column) {
            foreach ($attempts as $attempt) {
                StudentGradeValue::updateOrCreate([
                    'grade_report_column_id' => $column->id,
                    'student_id' => $attempt->student_id,
                ], [
                    'grade_report_id' => $report->id,
                    'score' => round($attempt->score / $exam->total_marks * $column->max_score, 2),
                    'recorded_by' => Auth::id(),
                ]);
            }
        });

        return redirect()->route($this->routePrefix().'.results', $exam)
            ->with('success', __('exam_transfer.transferred', ['count' => $attempts->count()]));
    }

    public function marking(Exam $exam, StudentExam $studentExam)
    {
        $this->gradeReportsForExam($exam);
        abort_unless($this->canMark($exam), 403);
        $studentExam->load(['student', 'answers.question.sourceBankQuestion.passage']);
        $manual = $studentExam->manualAnswers()->sortBy(fn ($answer) => $answer->question->order);
        abort_unless($studentExam->submitted_at && $manual->isNotEmpty(), 404);
        $multipleAttempts = $exam->studentExams()->where('student_id', $studentExam->student_id)->count() > 1;
        $routePrefix = $this->routePrefix();

        return view('admin.exams.marking', compact('exam', 'studentExam', 'manual', 'multipleAttempts', 'routePrefix'));
    }

    public function mark(Request $request, Exam $exam, StudentExam $studentExam)
    {
        $this->gradeReportsForExam($exam);
        abort_unless($this->canMark($exam), 403);
        $data = $request->validate([
            'submitted_at' => ['required', 'string'],
            'marks' => ['sometimes', 'array'],
            'feedback' => ['sometimes', 'array'],
        ], [
            'submitted_at.*' => 'لم تعد هذه الصفحة محدّثة. افتح صفحة التصحيح من جديد.',
            'marks.array' => 'الدرجات غير صالحة.',
            'feedback.array' => 'الملاحظات غير صالحة.',
        ]);
        app(ExamAttempts::class)->mark($studentExam->id, $data['submitted_at'], $data['marks'] ?? [], $data['feedback'] ?? []);

        return redirect()->route($this->routePrefix().'.results', $exam)->with('success', 'حُفظ التصحيح.');
    }

    private function canMark(Exam $exam): bool
    {
        $user = Auth::user();

        if (StaffAccess::isStaffOnly($user)) {
            return $user->canDo('exams.view') && $user->canDo('exams.edit');
        }

        return $user->hasAnyRole(['super-admin', 'school-admin']) || (int) $exam->teacher_id === $user->id;
    }

    /**
     * === Anti-cheat card (ac) — Trello #229 ===
     * Re-open a student's attempt that was auto-locked after exceeding the
     * tab-exit limit, so the student can resume / retake. Clears the lock and
     * resets the exit counter; the student's saved answers are preserved.
     *
     * Gated by the `exams.edit` permission (admins + teachers); who may touch
     * this exam and attempt is checked by EnsureExamAccess.
     */
    public function reopenAttempt(Exam $exam, StudentExam $studentExam)
    {
        if (! Auth::user()->canDo('exams.edit')) {
            abort(403, 'ليس لديك صلاحية إعادة فتح الاختبار.');
        }

        $reopened = app(ExamAttempts::class)->reopen($exam, $studentExam->id);

        if ($reopened === 'open') {
            return back()->with('error', 'لا يمكن إعادة فتح هذه المحاولة لأن للطالب محاولة أخرى جارية.');
        }
        if ($reopened === 'expired') {
            return back()->with('error', 'لا يمكن إعادة فتح الاختبار لأن تاريخ انتهائه قد مضى. أخّر «تاريخ الانتهاء» أولًا، ثم أعد فتح الاختبار.');
        }

        return back()->with('success', 'تم إعادة فتح الاختبار للطالب. يمكنه الآن استكمال الاختبار.');
    }
}
