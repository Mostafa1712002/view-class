<?php

namespace App\Http\Controllers;

use App\Models\Exam;
use App\Models\ExamExitAttempt;
use App\Models\StudentExam;
use App\Services\ExamAttempts;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StudentExamController extends Controller
{
    public const AUTO_END_THRESHOLD = 3;

    public function __construct(private ExamAttempts $attempts) {}

    /** The intro, the questions of the open attempt, or a redirect to the result. */
    public function show(Request $request, Exam $exam): View|RedirectResponse
    {
        foreach (['Sec-Purpose', 'Purpose', 'X-Moz'] as $header) {
            abort_if(str_contains(strtolower((string) $request->header($header)), 'prefetch'), 503);
        }

        $attempts = $this->studentAttempts($exam);
        $attempt = $this->activeAttempt(clone $attempts);
        $canTake = ! $attempt && $exam->canTake((int) auth()->id());
        if (! $attempt && ! $canTake && $this->hasSubmission(clone $attempts)) {
            return redirect()->route('student.exams.result', $exam);
        }
        if ($reason = $this->closedReason($exam, $attempt)) {
            return redirect()->route('student.exams')->with('error', $reason);
        }

        if (! $attempt && ! $canTake) {
            if (! $exam->start_time?->isFuture()) {
                return redirect()->route('student.exams')->with('error', 'لقد استنفدت عدد المحاولات المسموح بها لهذا الاختبار.');
            }

            $exam->load('subject');
            $remainingMs = max(0, (int) ceil(now()->diffInMilliseconds($exam->start_time, false)));

            return view('student.exam-waiting', compact('exam', 'remainingMs'));
        }

        $exam->load(['subject', 'questions.sourceBankQuestion.passage']);
        $student = auth()->user();
        $sessionToken = null;
        $savedAnswers = collect();
        $revisionSeed = now()->getTimestampMs();

        if ($attempt) {
            $attempt = $this->attempts->open($attempt, $request->session()->getId(), $this->exitDetails($request));
            if ($attempt->submitted_at) {
                return redirect()->route('student.exams.result', $exam);
            }

            $sessionToken = $attempt->session_token;
            $savedAnswers = $attempt->answers->keyBy('question_id');
            $revisionSeed = max($revisionSeed, (int) $savedAnswers->max('revision') + 1, $attempt->last_exit_event + 1);
        }

        $attemptNumber = $attempt?->attempt_number ?? (int) $attempts->max('attempt_number') + 1;

        return view('student.exam-take', compact('exam', 'attempt', 'student', 'sessionToken', 'savedAnswers', 'revisionSeed', 'attemptNumber'));
    }

    /** Start the attempt, or go back to the open one. The exam clock starts here, once. */
    public function start(Exam $exam): RedirectResponse
    {
        $attempts = $this->studentAttempts($exam);
        $attempt = $this->activeAttempt(clone $attempts);
        $canTake = ! $attempt && $exam->canTake((int) auth()->id());
        if (! $attempt && ! $canTake && $this->hasSubmission(clone $attempts)) {
            return redirect()->route('student.exams.result', $exam);
        }
        if ($reason = $this->closedReason($exam, $attempt)) {
            return redirect()->route('student.exams')->with('error', $reason);
        }

        if ($canTake) {
            $this->attempts->start($exam, auth()->id());
        } elseif (! $attempt && ! $exam->start_time?->isFuture()) {
            return redirect()->route('student.exams')->with('error', 'لقد استنفدت عدد المحاولات المسموح بها لهذا الاختبار.');
        }

        return redirect()->route('student.exams.show', $exam);
    }

    /** Submit the attempt: by the button, or by the page when time ends. */
    public function submit(Request $request, Exam $exam): JsonResponse|RedirectResponse
    {
        $attempts = $this->studentAttempts($exam);
        $attempt = $this->activeAttempt(clone $attempts);
        $token = $this->token($request);
        if (! $attempt && $this->hasSubmission(clone $attempts)) {
            return $this->submissionResponse($request, $exam, 'submitted');
        }
        $reason = $this->closedReason($exam, $attempt, $token !== null)
            ?? ($attempt ? null : 'لا توجد محاولة جارية لهذا الاختبار.');
        if ($reason) {
            return $request->expectsJson() ? response()->json(['status' => 'closed', 'message' => $reason])
                : redirect()->route('student.exams')->with('error', $reason);
        }

        $status = $this->attempts->submit($attempt->id, $token, $this->answers($request), (array) $request->input('revisions', []));

        return $this->submissionResponse($request, $exam, $status);
    }

    /** Save answers while the student is working. */
    public function saveAnswers(Request $request, Exam $exam): JsonResponse
    {
        $attempts = $this->studentAttempts($exam);
        $attempt = $this->activeAttempt(clone $attempts);
        if (! $attempt && $this->hasSubmission(clone $attempts)) {
            return response()->json(['status' => 'submitted', 'remaining_ms' => null]);
        }
        $reason = $this->closedReason($exam, $attempt) ?? ($attempt ? null : 'لا توجد محاولة جارية لهذا الاختبار.');
        if ($reason) {
            return response()->json(['status' => 'closed', 'message' => $reason]);
        }

        $status = $this->attempts->save($attempt->id, $this->token($request) ?? '', $this->answers($request), (array) $request->input('revisions', []));

        return response()->json(['status' => $status, 'remaining_ms' => $attempt->refresh()->remainingMs()]);
    }

    /**
     * Anti-cheat: record an exit / focus loss sent by the exam page. At the limit the attempt
     * is submitted with its saved answers.
     */
    public function logExit(Request $request, Exam $exam): JsonResponse
    {
        $attempts = $this->studentAttempts($exam);
        $attempt = $this->activeAttempt(clone $attempts);
        if (! $attempt) {
            return response()->json(['logged' => false, 'auto_ended' => false, 'status' => $this->hasSubmission($attempts) ? 'submitted' : 'closed']);
        }

        $legacy = ! $request->has('events');
        $events = [];
        if ($legacy) {
            $type = $request->input('type');
            $events[] = ['type' => is_string($type) && in_array($type, ExamExitAttempt::PAGE_EXIT_TYPES, true) ? $type : 'window_blur'];
        } else {
            foreach ((array) $request->input('events', []) as $event) {
                $type = $event['type'] ?? null;
                $number = filter_var($event['event'] ?? null, FILTER_VALIDATE_INT);
                if ($number > 0 && ($type === 'page_closed' || in_array($type, ExamExitAttempt::PAGE_EXIT_TYPES, true))) {
                    $events[] = ['type' => $type, 'event' => $number];
                }
            }
        }

        return response()->json($this->attempts->logExit(
            $attempt->id, $this->token($request),
            $this->closedReason($exam, $attempt) ? [] : $this->answers($request), (array) $request->input('revisions', []),
            $events, $this->exitDetails($request), $legacy,
        ));
    }

    /**
     * Single session: a wrong token means a newer tab or device took over, so this page locks itself.
     * Also gives the page the remaining time.
     */
    public function heartbeat(Request $request, Exam $exam): JsonResponse
    {
        $attempts = $this->studentAttempts($exam);
        $attempt = $this->activeAttempt(clone $attempts);
        $token = $this->token($request);
        if ($attempt) {
            $attempt = $this->attempts->heartbeat($attempt->id, $token, $request->boolean('visible'));
        }
        $valid = $attempt && ! $attempt->submitted_at && $token !== null && $token !== '' && hash_equals((string) $attempt->session_token, $token);
        $latest = $attempt ?? $attempts->whereNotNull('submitted_at')->latest('submitted_at')->first();

        return response()->json([
            'valid' => $valid,
            'reason' => $valid ? null : ($attempt && ! $attempt->submitted_at ? 'superseded' : 'submitted'),
            'remaining_ms' => $latest?->remainingMs(),
        ]);
    }

    /** Show the result of the submitted attempt. */
    public function result(Request $request, Exam $exam): View|RedirectResponse
    {
        $history = $this->studentAttempts($exam)->orderBy('attempt_number')->get()
            ->reject(fn (StudentExam $row) => $row->status === 'not_started' && ! $row->submitted_at);
        $submitted = $history->whereNotNull('submitted_at')
            ->sortByDesc(fn (StudentExam $row) => [$row->submitted_at->timestamp, $row->attempt_number]);

        if ($submitted->isEmpty()) {
            return redirect()->route('student.exams.show', $exam);
        }

        $attempt = $request->filled('attempt')
            ? $submitted->firstWhere('attempt_number', $request->integer('attempt'))
            : $submitted->first();
        abort_unless($attempt, 404);
        $attempt->load('answers.question.sourceBankQuestion.passage');
        $student = auth()->user();
        $canTake = $exam->canTake($student->id);
        $hideReview = $canTake || $history->whereNull('submitted_at')->where('status', 'in_progress')
            ->contains(fn (StudentExam $open) => $this->closedReason($exam, $open) === null);
        $counted = StudentExam::counted($history)->first();

        return view('student.exam-result', compact('exam', 'attempt', 'student', 'history', 'canTake', 'hideReview', 'counted'));
    }

    /** Checks access, then closes the student's overdue attempt before anything else looks at it. */
    private function studentAttempts(Exam $exam): HasMany
    {
        $student = auth()->user();
        abort_unless(in_array($exam->class_id, $student->enrolledClassIds(), true) && $exam->isVisibleTo($student),
            403, 'هذا الاختبار غير متاح لصفك.');

        $this->attempts->finishOverdue($exam->id, $student->id);

        return $exam->studentExams()->where('student_id', $student->id);
    }

    private function activeAttempt(HasMany $attempts): ?StudentExam
    {
        return $attempts->whereNull('submitted_at')->where('status', 'in_progress')->latest()->first();
    }

    private function hasSubmission(HasMany $attempts): bool
    {
        return $attempts->whereNotNull('submitted_at')->exists();
    }

    private function token(Request $request): ?string
    {
        $token = $request->input('token');

        return $token === null ? null : (is_string($token) ? $token : '');
    }

    private function answers(Request $request): array
    {
        // JSON carries the exact form values, including CRLF and surrounding whitespace.
        return $request->isJson()
            ? (array) (json_decode($request->getContent(), true)['answers'] ?? [])
            : (array) $request->input('answers', []);
    }

    private function submissionResponse(Request $request, Exam $exam, string $status): JsonResponse|RedirectResponse
    {
        $submitted = $status === 'submitted';
        $url = route($submitted ? 'student.exams.result' : 'student.exams.show', $exam);
        session()->flash($submitted ? 'status' : 'error', $submitted ? 'تم تسليم الاختبار بنجاح.' : 'تم فتح هذا الاختبار في جلسة أحدث.');

        return $request->expectsJson() ? response()->json(compact('status', 'url')) : redirect($url);
    }

    /** Why the exam cannot be taken now, or null. A timed attempt ends by its own deadline, not here. */
    private function closedReason(Exam $exam, ?StudentExam $attempt, bool $ownDeadline = true): ?string
    {
        if (! $exam->is_published || $exam->status === 'cancelled') {
            return 'هذا الاختبار غير متاح حالياً.';
        }
        if ($exam->end_time && now()->gt($exam->end_time) && (! $ownDeadline || $attempt?->deadline() === null)) {
            return 'انتهى وقت هذا الاختبار.';
        }
        // Only new attempts depend on the status: the teacher ending the exam does not stop an open one.
        if ($attempt || in_array($exam->status, ['scheduled', 'active'], true)) {
            return null;
        }

        return $exam->status === 'completed' ? 'أنهى المعلم هذا الاختبار.' : 'هذا الاختبار غير متاح حالياً.';
    }

    private function exitDetails(Request $request): array
    {
        $ua = (string) $request->userAgent();
        [$device, $browser] = $this->parseUserAgent($ua);

        return [
            'device' => $device,
            'browser' => $browser,
            'ip_address' => $request->ip(),
            'user_agent' => $ua,
        ];
    }

    /**
     * Best-effort device + browser extraction from a user-agent string.
     *
     * @return array{0:string,1:string}
     */
    private function parseUserAgent(string $ua): array
    {
        $device = match (true) {
            (bool) preg_match('/iPad|Tablet/i', $ua) => 'Tablet',
            (bool) preg_match('/Mobile|Android|iPhone/i', $ua) => 'Mobile',
            default => 'Desktop',
        };

        $browser = match (true) {
            (bool) preg_match('/Edg\//i', $ua) => 'Edge',
            (bool) preg_match('/OPR\/|Opera/i', $ua) => 'Opera',
            (bool) preg_match('/Chrome\//i', $ua) => 'Chrome',
            (bool) preg_match('/Firefox\//i', $ua) => 'Firefox',
            (bool) preg_match('/Safari\//i', $ua) => 'Safari',
            default => 'غير معروف',
        };

        return [$device, $browser];
    }
}
