<?php

namespace App\Services;

use App\Models\ExamQuestion;
use App\Models\StudentExam;
use App\Modules\Gamification\Hooks\ExamPointHooks;
use App\Support\RichText;
use Illuminate\Support\Facades\DB;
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

    public function logExit(int $attemptId, ?string $token, array $answers, array $revisions, array $event, int $threshold): array
    {
        return $this->locked($attemptId, function (StudentExam $attempt) use ($token, $answers, $revisions, $event, $threshold) {
            if ($attempt->submitted_at || $this->finishIfOverdue($attempt)) {
                return ['logged' => false, 'auto_ended' => false, 'status' => 'submitted'];
            }

            if ($this->validToken($attempt, $token)) {
                $this->saveAnswers($attempt, $answers, $revisions);
            }

            $attempt->increment('exit_attempts_count');
            $count = $attempt->exit_attempts_count;
            $autoEnded = $count >= $threshold;
            $attempt->exitAttempts()->create($event + [
                'exam_id' => $attempt->exam_id,
                'student_id' => $attempt->student_id,
                'attempt_count' => $count,
                'auto_ended' => $autoEnded,
                'occurred_at' => now(),
            ]);

            if ($autoEnded) {
                $this->finish($attempt, true);
            }

            return ['logged' => true, 'count' => $count, 'threshold' => $threshold, 'auto_ended' => $autoEnded];
        });
    }

    public function finishOverdue(?int $examId = null, ?int $studentId = null): int
    {
        $finished = 0;
        $attempts = StudentExam::with('exam')->whereNull('submitted_at')->whereNotNull('clock_started_at')->where('status', 'in_progress')
            ->when($examId !== null, fn ($query) => $query->where('exam_id', $examId))
            ->when($studentId !== null, fn ($query) => $query->where('student_id', $studentId));

        foreach ($attempts->lazyById() as $candidate) {
            try {
                if ($this->isOverdue($candidate)) {
                    $finished += (int) $this->locked($candidate->id, fn (StudentExam $attempt) => $this->finishIfOverdue($attempt));
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $finished;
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
