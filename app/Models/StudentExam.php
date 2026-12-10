<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class StudentExam extends Model
{
    protected $fillable = [
        'exam_id',
        'student_id',
        'started_at',
        'clock_started_at',
        'time_ended',
        'submitted_at',
        'score',
        'percentage',
        'status',
        'session_token',
        'last_seen_at',
        'left_at',
        'page_session',
        'last_exit_event',
        'refresh_count',
        'exit_attempts_count',
        'auto_ended',
        'attempt_number',
        'teacher_feedback',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'left_at' => 'datetime',
        'last_exit_event' => 'integer',
        'refresh_count' => 'integer',
        'clock_started_at' => 'datetime',
        'time_ended' => 'boolean',
        'submitted_at' => 'datetime',
        'score' => 'decimal:2',
        'percentage' => 'decimal:2',
        'attempt_number' => 'integer',
        'exit_attempts_count' => 'integer',
        'auto_ended' => 'boolean',
    ];

    public const GRACE_SECONDS = 10;

    public const PAGE_RETURN_SECONDS = 15;

    public const UNREPORTED_CLOSE_SECONDS = 60;

    public const FREE_REFRESHES = 3;

    public const STATUSES = [
        'not_started' => 'لم يبدأ',
        'in_progress' => 'جاري',
        'submitted' => 'بانتظار التصحيح',
        'graded' => 'تم التصحيح',
    ];

    /**
     * The attempt that counts for each student and exam, in the given order: the highest graded one.
     * The only place with this rule.
     */
    public static function counted(Collection $attempts): Collection
    {
        $counted = $attempts->sortByDesc(fn (StudentExam $attempt) => [
            $attempt->status === 'graded',
            $attempt->submitted_at !== null,
            $attempt->status === 'graded' ? (float) $attempt->score : 0,
            $attempt->attempt_number,
        ])->unique(fn (StudentExam $attempt) => $attempt->exam_id.':'.$attempt->student_id);

        return $attempts->whereIn('id', $counted->pluck('id'))->values();
    }

    public function manualAnswers(): Collection
    {
        return $this->answers->reject(fn (StudentAnswer $answer) => $answer->question->isAutoGradable());
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(StudentAnswer::class);
    }

    public function exitAttempts(): HasMany
    {
        return $this->hasMany(ExamExitAttempt::class);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function getStatusClassAttribute(): string
    {
        return match($this->status) {
            'not_started' => 'bg-secondary',
            'in_progress' => 'bg-warning',
            'submitted' => 'bg-info',
            'graded' => 'bg-success',
            default => 'bg-secondary',
        };
    }

    public function isPassed(): bool
    {
        if ($this->status !== 'graded' || !$this->exam->pass_marks) {
            return false;
        }
        return $this->score >= $this->exam->pass_marks;
    }

    public function getGradeLabel(): string
    {
        if ($this->percentage === null) {
            return '-';
        }

        return match(true) {
            $this->percentage >= 90 => 'ممتاز',
            $this->percentage >= 80 => 'جيد جداً',
            $this->percentage >= 70 => 'جيد',
            $this->percentage >= 60 => 'مقبول',
            default => 'راسب',
        };
    }

    public function calculateScore(): void
    {
        $totalScore = $this->answers()->sum('marks_obtained');
        $totalMarks = $this->exam->total_marks;

        $this->score = $totalScore;
        $this->percentage = $totalMarks > 0 ? ($totalScore / $totalMarks) * 100 : 0;
        $this->save();
    }

    public function start(): void
    {
        $this->update([
            'started_at' => now(),
            'status' => 'in_progress',
        ]);
    }

    public function markAsGraded(): void
    {
        $this->calculateScore();
        $this->update(['status' => 'graded']);
    }

    public function deadline(): ?Carbon
    {
        if ($this->clock_started_at === null || $this->exam->duration_minutes === null) {
            return null;
        }

        $deadline = $this->clock_started_at->addMinutes($this->exam->duration_minutes);

        return $this->exam->end_time ? $deadline->min($this->exam->end_time) : $deadline;
    }

    public function remainingMs(): ?int
    {
        $deadline = $this->deadline();

        return $deadline === null ? null : max(0, (int) ceil(now()->diffInMilliseconds($deadline, false)));
    }
}
