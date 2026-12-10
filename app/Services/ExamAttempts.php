<?php

namespace App\Services;

use App\Http\Controllers\StudentExamController;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\StudentExam;
use App\Modules\Gamification\Hooks\ExamPointHooks;
use App\Support\RichText;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The only writer of exam answers and submissions. Every method locks the attempt row first,
 * so a submission happens once and no answer can slip in after grading.
 */
class ExamAttempts
{
    public function save(int $attemptId, string $token, array $answers, array $revisions): string
    {
        return $this->write($attemptId, $token, $answers, $revisions, false);
    }

    public function submit(int $attemptId, ?string $token, array $answers, array $revisions): string
    {
        return $this->write($attemptId, $token, $answers, $revisions, true);
    }

    private function write(int $attemptId, ?string $token, array $answers, array $revisions, bool $submit): string
    {
        return $this->locked($attemptId, function (StudentExam $attempt) use ($token, $answers, $revisions, $submit) {
            if ($attempt->submitted_at || $this->finishIfOverdue($attempt)) {
                return 'submitted';
            }

            if ($token === null && $submit) {
                if ($attempt->clock_started_at || $attempt->answers->contains(fn ($answer) => $answer->revision > 0)) {
                    return 'superseded';
                }
                foreach ($attempt->exam->questions as $question) {
                    $value = $answers[$question->id] ?? null;
                    $attempt->answers()->updateOrCreate(['question_id' => $question->id], [
                        'answer' => $this->mapAnswer($question, is_array($value) ? implode(', ', $value) : $value),
                    ]);
                }
            } elseif ($this->validToken($attempt, $token)) {
                $this->saveAnswers($attempt, $answers, $revisions, $submit);
            } else {
                return 'superseded';
            }

            if ($submit) {
                $this->finish($attempt);

                return 'submitted';
            }

            return 'saved';
        });
    }

    public function start(Exam $exam, int $studentId): string
    {
        try {
            return DB::transaction(function () use ($exam, $studentId) {
                $attempts = $exam->studentExams()->where('student_id', $studentId);
                $rows = (clone $attempts)->lockForUpdate()->get();
                if ($rows->contains(fn ($attempt) => $attempt->submitted_at !== null)) {
                    return 'submitted';
                }
                if ($rows->contains('status', 'in_progress') || $exam->start_time?->isFuture()) {
                    return 'show';
                }
                if ($rows->count() >= $exam->attempts_allowed) {
                    return 'exhausted';
                }

                $now = now();
                $attempts->create([
                    'student_id' => $studentId,
                    'started_at' => $now,
                    'status' => 'in_progress',
                    'attempt_number' => $rows->count() + 1,
                    'clock_started_at' => $exam->duration_minutes ? $now : null,
                ]);

                return 'show';
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return 'show';
        }
    }

    public function reopen(Exam $exam, int $attemptId): bool
    {
        return $this->locked($attemptId, function (StudentExam $attempt) use ($exam) {
            abort_unless($attempt->exam_id === $exam->id, 404);
            $now = now();
            $clock = $attempt->clock_started_at;
            if ($clock && $attempt->submitted_at) {
                $clock->addSeconds((int) $attempt->submitted_at->diffInSeconds($now, false));
                $attempt->clock_started_at = $clock;
                $attempt->setRelation('exam', $exam);
                if ($attempt->deadline()?->lte($now)) {
                    return false;
                }
            }
            $attempt->update([
                'submitted_at' => null,
                'auto_ended' => false,
                'time_ended' => false,
                'status' => 'in_progress',
                'exit_attempts_count' => 0,
                'session_token' => null,
                'last_seen_at' => null,
                'left_at' => null,
                'page_session' => null,
                'last_exit_event' => 0,
                'refresh_count' => 0,
                'started_at' => $attempt->started_at ?? $now,
            ]);
            app(ExamPointHooks::class)->examAttemptChanged($exam, $attempt->student_id);

            return true;
        });
    }

    public function open(StudentExam $attempt, string $session, array $details): StudentExam
    {
        return $this->locked($attempt->id, function (StudentExam $attempt) use ($session, $details) {
            if ($attempt->submitted_at || $this->finishIfOverdue($attempt)) {
                return $attempt;
            }

            $session = hash('sha256', $session);
            $this->recordReturn($attempt, $session, $details);

            if (! $attempt->submitted_at) {
                $attempt->update([
                    'session_token' => (string) Str::uuid(),
                    'page_session' => $session,
                    'last_seen_at' => now(),
                    'left_at' => null,
                ]);
                $attempt->load('answers');
            }

            return $attempt;
        });
    }

    /** A heartbeat may arrive after its page reported closing, so it never clears left_at: a page that returns reloads. */
    public function heartbeat(int $attemptId, ?string $token, bool $visible): StudentExam
    {
        return $this->locked($attemptId, function (StudentExam $attempt) use ($token, $visible) {
            if ($attempt->submitted_at || $this->finishIfOverdue($attempt) || $attempt->left_at || ! $visible || ! $this->validToken($attempt, $token)) {
                return $attempt;
            }

            if (! $attempt->last_seen_at || $attempt->last_seen_at->lt(now()->subSeconds(10))) {
                $attempt->forceFill(['last_seen_at' => now()]);
                StudentExam::withoutTimestamps(fn () => $attempt->saveQuietly());
            }

            return $attempt;
        });
    }

    private function recordReturn(StudentExam $attempt, ?string $session, array $details): void
    {
        if ($attempt->page_session === null || (! $attempt->left_at && ! $attempt->last_seen_at)) {
            return;
        }

        $now = now();
        if ($attempt->left_at && $now->gt($attempt->left_at->addSeconds(StudentExam::PAGE_RETURN_SECONDS))) {
            $type = 'beforeunload';
        } elseif ($attempt->page_session !== $session) {
            $type = 'other_session';
        } elseif (! $attempt->left_at && $now->gt($attempt->last_seen_at->addSeconds(StudentExam::UNREPORTED_CLOSE_SECONDS))) {
            $type = 'beforeunload';
        } else {
            $attempt->increment('refresh_count');
            $type = $attempt->refresh_count <= StudentExam::FREE_REFRESHES ? 'refresh' : 'repeated_refresh';
        }

        $this->recordExit($attempt, $type, $details);
    }

    public function logExit(int $attemptId, ?string $token, array $answers, array $revisions, array $events, array $details, bool $legacy): array
    {
        return $this->locked($attemptId, function (StudentExam $attempt) use ($token, $answers, $revisions, $events, $details, $legacy) {
            if ($attempt->submitted_at || $this->finishIfOverdue($attempt)) {
                return ['logged' => false, 'auto_ended' => false, 'status' => 'submitted'];
            }

            $valid = $this->validToken($attempt, $token);
            if ($valid && $answers) {
                $this->saveAnswers($attempt, $answers, $revisions);
            }

            $logged = false;
            foreach ($events as $event) {
                $type = $event['type'];
                if (! $valid && $type !== 'multi_tab' && ! ($legacy && $token === null && $attempt->session_token === null)) {
                    continue;
                }
                if (! $legacy) {
                    if ($event['event'] <= $attempt->last_exit_event) {
                        continue;
                    }
                    $attempt->update(['last_exit_event' => $event['event']]);
                }

                if ($type === 'page_closed') {
                    if ($attempt->last_seen_at) {
                        $attempt->update(['left_at' => now()]);
                    }

                    continue;
                }
                if ($type === 'tab_hidden') {
                    $attempt->update(['last_seen_at' => null, 'left_at' => null]);
                }
                $this->recordExit($attempt, $type, $details);
                $logged = true;
                if ($attempt->submitted_at) {
                    break;
                }
            }

            return [
                'logged' => $logged,
                'count' => (int) $attempt->exit_attempts_count,
                'threshold' => $attempt->exam->max_exit_attempts ?: StudentExamController::AUTO_END_THRESHOLD,
                'auto_ended' => $attempt->auto_ended,
            ];
        });
    }

    private function recordExit(StudentExam $attempt, string $type, array $details = []): void
    {
        $counted = $type !== 'refresh';
        if ($counted) {
            $attempt->increment('exit_attempts_count');
        }
        $autoEnded = $counted && $attempt->exit_attempts_count >= ($attempt->exam->max_exit_attempts ?: StudentExamController::AUTO_END_THRESHOLD);
        $attempt->exitAttempts()->create($details + [
            'attempt_type' => $type,
            'exam_id' => $attempt->exam_id,
            'student_id' => $attempt->student_id,
            'attempt_count' => $attempt->exit_attempts_count,
            'auto_ended' => $autoEnded,
            'occurred_at' => now(),
        ]);

        if ($autoEnded) {
            $this->finish($attempt, true);
        }
    }

    public function finishOverdue(?int $examId = null, ?int $studentId = null, bool $settleExits = false): int
    {
        $finished = 0;
        $attempts = StudentExam::with('exam')->whereNull('submitted_at')->where('status', 'in_progress')
            ->where(function ($query) use ($settleExits) {
                $query->whereNotNull('clock_started_at');
                if ($settleExits) {
                    $query->orWhereNotNull('left_at');
                }
            })
            ->when($examId !== null, fn ($query) => $query->where('exam_id', $examId))
            ->when($studentId !== null, fn ($query) => $query->where('student_id', $studentId));

        foreach ($attempts->lazyById() as $candidate) {
            try {
                if ($this->isOverdue($candidate) || ($settleExits && $this->leftTooLong($candidate))) {
                    $finished += (int) $this->locked($candidate->id, function (StudentExam $attempt) use ($settleExits) {
                        if ($this->finishIfOverdue($attempt)) {
                            return true;
                        }
                        if ($settleExits && ! $attempt->submitted_at && $attempt->status === 'in_progress' && $this->leftTooLong($attempt)) {
                            $attempt->update(['last_seen_at' => null, 'left_at' => null]);
                            $this->recordExit($attempt, 'beforeunload');

                            return $attempt->submitted_at !== null;
                        }

                        return false;
                    });
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $finished;
    }

    private function leftTooLong(StudentExam $attempt): bool
    {
        return $attempt->left_at && now()->gt($attempt->left_at->addSeconds(StudentExam::PAGE_RETURN_SECONDS));
    }

    private function locked(int $attemptId, callable $action): mixed
    {
        return DB::transaction(fn () => $action(StudentExam::lockForUpdate()->findOrFail($attemptId)));
    }

    private function finishIfOverdue(StudentExam $attempt): bool
    {
        if ($attempt->submitted_at || $attempt->status !== 'in_progress' || ! $this->isOverdue($attempt)) {
            return false;
        }

        $this->finish($attempt);

        return true;
    }

    private function isOverdue(StudentExam $attempt): bool
    {
        $deadline = $attempt->deadline();

        return $deadline !== null && now()->gt($deadline->addSeconds(StudentExam::GRACE_SECONDS));
    }

    private function validToken(StudentExam $attempt, ?string $token): bool
    {
        return $token !== null && $token !== '' && hash_equals((string) $attempt->session_token, $token);
    }

    private function saveAnswers(StudentExam $attempt, array $answers, array $revisions, bool $submit = false): void
    {
        $stored = $attempt->answers->keyBy('question_id');
        foreach ($attempt->exam->questions as $question) {
            $id = $question->id;
            $value = $answers[$id] ?? null;
            if (! is_scalar($value)) {
                continue;
            }

            $previous = (int) ($stored[$id]->revision ?? 0);
            $revision = array_key_exists($id, $revisions)
                ? filter_var($revisions[$id], FILTER_VALIDATE_INT)
                : ($submit ? $previous + 1 : 0);
            if ($revision > $previous) {
                $attempt->answers()->updateOrCreate(['question_id' => $id], [
                    'answer' => $this->mapAnswer($question, $value),
                    'revision' => $revision,
                ]);
            }
        }
    }

    private function mapAnswer(ExamQuestion $question, mixed $value): ?string
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }
        if ($question->type === 'multiple_choice' && is_string($value)
            && preg_match('/^#opt:(0|[1-9][0-9]*)$/D', $value, $match)) {
            $option = $question->options[$match[1]] ?? null;
            if (is_string($option) && RichText::isRich($option)) {
                return $option;
            }
        }

        return (string) $value;
    }

    private function finish(StudentExam $attempt, bool $autoEnded = false): void
    {
        $now = now();
        $deadline = $attempt->deadline();
        $timeEnded = ! $autoEnded && $deadline !== null && $now->gte($deadline);
        $exam = $attempt->exam;
        foreach ($exam->questions as $question) {
            $answer = $attempt->answers()->firstOrCreate(['question_id' => $question->id]);
            // A legacy exit after reopening preserves marks already recorded on that answer.
            if ($autoEnded && $attempt->clock_started_at === null && ! $answer->revision && $answer->marks_obtained !== null) {
                continue;
            }
            if ($question->isAutoGradable()) {
                $answer->setRelation('question', $question)->autoGrade();
            } else {
                $answer->update(['marks_obtained' => null, 'is_correct' => null]);
            }
        }

        $attempt->update([
            'submitted_at' => $timeEnded ? $deadline : $now,
            'status' => 'submitted',
            'auto_ended' => $autoEnded,
            'time_ended' => $timeEnded,
        ]);

        if ($exam->questions->contains(fn ($question) => ! $question->isAutoGradable())) {
            $attempt->calculateScore();
        } else {
            $attempt->markAsGraded();
        }

        app(ExamPointHooks::class)->examAttemptChanged($exam, $attempt->student_id);
    }
}
