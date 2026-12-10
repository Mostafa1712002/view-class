<?php

namespace App\Models;

use App\Models\BankQuestion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExamQuestion extends Model
{
    protected $fillable = [
        'exam_id',
        'question',
        'image_path',
        'type',
        'options',
        'correct_answer',
        'marks',
        'explanation',
        'order',
        'source_bank_question_id',
    ];

    protected $casts = [
        'options' => 'array',
        'marks' => 'decimal:2',
        'order' => 'integer',
    ];

    public const TYPES = [
        'multiple_choice' => 'اختيار من متعدد',
        'true_false' => 'صح أو خطأ',
        'short_answer' => 'إجابة قصيرة',
        'essay' => 'مقالي',
    ];

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    /**
     * The bank question this exam question was copied from (nullable).
     * Used to enforce delete→archive and edit→copy guards on the source question.
     */
    public function sourceBankQuestion(): BelongsTo
    {
        // withTrashed: an exam keeps its provenance (and passage) after the bank copy is deleted.
        return $this->belongsTo(BankQuestion::class, 'source_bank_question_id')->withTrashed();
    }

    /** Passage of the source bank question; eager-load sourceBankQuestion.passage. */
    public function sourcePassage(): ?\App\Modules\QuestionBankCore\Models\Passage
    {
        return $this->sourceBankQuestion?->passage;
    }

    public function answers(): HasMany
    {
        return $this->hasMany(StudentAnswer::class, 'question_id');
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function isAutoGradable(): bool
    {
        return in_array($this->type, ['multiple_choice', 'true_false']);
    }

    public function checkAnswer(string $answer): bool
    {
        if (!$this->isAutoGradable()) {
            return false;
        }

        // The student page sends «صح» / «خطأ», while questions store true / false.
        if ($this->type === 'true_false') {
            $correct = self::truthValue($this->correct_answer);

            return $correct !== null && self::truthValue($answer) === $correct;
        }

        $correct = trim((string) $this->correct_answer);
        $fold = fn ($text) => strtolower(trim((string) $text));

        // Letter case decides only between options that differ by nothing else («Polish» / «polish»).
        $alike = array_filter($this->getOptionsArray(), fn ($option) => $fold($option) === $fold($correct));
        if (in_array($correct, $alike = array_map('trim', $alike), true) && count(array_unique($alike)) > 1) {
            return trim($answer) === $correct;
        }

        return $fold($answer) === $fold($correct);
    }

    /** Read any stored or submitted form of a true/false answer; null when it is neither. */
    public static function truthValue(?string $value): ?bool
    {
        return match (mb_strtolower(trim((string) $value))) {
            'true', '1', 'صح', 'صحيح' => true,
            'false', '0', 'خطأ', 'خطا' => false,
            default => null,
        };
    }

    /** The correct answer as readers see it: «صح» / «خطأ» instead of true / false. */
    public function correctAnswerText(): ?string
    {
        return match ($this->type === 'true_false' ? self::truthValue($this->correct_answer) : null) {
            true => 'صح',
            false => 'خطأ',
            null => $this->correct_answer,
        };
    }

    public function getOptionsArray(): array
    {
        return $this->options ?? [];
    }
}
