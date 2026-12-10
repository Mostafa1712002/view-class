<?php

namespace App\Models;

use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use App\Support\FixedTermWeek;
use App\Support\RichText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Throwable;

class BankQuestion extends Model
{
    use SoftDeletes;

    public const TYPES = [
        'true_false',
        'mcq',
        'essay',
        'matching',
        'fill_blank',
        'short',
    ];

    public const DIFFICULTIES = [
        1 => 'easy',
        2 => 'medium',
        3 => 'hard',
    ];

    // Card §8 — question review workflow states.
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING_REVIEW = 'pending_review';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = ['draft', 'pending_review', 'approved', 'rejected', 'archived'];

    protected $fillable = [
        'copied_from_question_id',
        'question_bank_id',
        'question_code',
        'question_content_type',
        'is_full_image_question',
        // QB rebuild (#258) — new classification columns. Additive; legacy code
        // never sets these, so mass-assignment behaviour is unchanged for it.
        'question_category',
        'subject_id',
        'grade_id',
        'class_id',
        'semester_id',
        'term_number',
        'passage_id',
        'archived_at',
        'lesson_id',
        'unit_id',
        'week_id',
        'week_number',
        'skill_id',
        'standard_id',
        'domain_id',
        'type',
        'body_ar',
        'body_en',
        'answer_data',
        'difficulty',
        'points',
        'attachment_path',
        'source',
        'explanation',
        'status',
        'created_by',
        'reviewed_by',
        'reviewed_at',
        'rejected_reason',
        'imported_by',
        'import_batch_id',
        'external_platform',
        'external_id',
        'sync_status',
        'sync_error',
        'last_synced_at',
        'metadata',
    ];

    protected $casts = [
        'term_number' => 'integer',
        'week_number' => 'integer',
        'answer_data' => 'array',
        'metadata' => 'array',
        'difficulty' => 'integer',
        'points' => 'decimal:2',
        'is_full_image_question' => 'boolean',
        'reviewed_at' => 'datetime',
        'last_synced_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        $sync = function (BankQuestion $question): void {
            if (! config('awwal_plus.sync') || AwwalPlusQuestionSync::isMuted()) {
                return;
            }

            $id = $question->id;
            $callback = static function () use ($id): void {
                try {
                    app(AwwalPlusQuestionSync::class)->syncLocal($id);
                } catch (Throwable $exception) {
                    AwwalPlusQuestionSync::recordFailure($id, $exception);
                }
            };
            try {
                if (DB::transactionLevel() === 0) {
                    $callback();
                } else {
                    DB::afterCommit($callback);
                }
            } catch (Throwable $exception) {
                AwwalPlusQuestionSync::recordFailure($id, $exception);
            }
        };

        static::saved($sync);
        static::deleted($sync);
        static::restored($sync);
    }

    /** The image shown above the text; a leftover attachment of a text question is not shown. */
    public function shownImage(): ?string
    {
        return $this->question_content_type === 'text' ? null : $this->attachment_path;
    }

    /** Image questions of the old form may carry a text that was never shown. */
    public function shownBody(): string
    {
        $body = $this->body_ar ?? $this->body_en ?? '';

        return $this->question_content_type === 'image' && ! RichText::isRich($body) ? '' : $body;
    }

    public function hasRichContent(): bool
    {
        if (RichText::isRich($this->body_ar)) {
            return true;
        }

        foreach ($this->answer_data['options'] ?? [] as $option) {
            if (is_string($option) && RichText::isRich($option)) {
                return true;
            }
        }

        return false;
    }

    public function replicateWithoutExternalLink(array $except): static
    {
        $copy = $this->replicate(array_merge($except, [
            'external_platform', 'external_id', 'sync_status', 'sync_error', 'last_synced_at',
        ]));
        $metadata = $copy->metadata;
        if (array_key_exists('plus_attachment', $metadata ?? [])) {
            unset($metadata['plus_attachment']);
            $copy->metadata = $metadata ?: null;
        }

        return $copy;
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(QuestionBank::class, 'question_bank_id');
    }

    public function termLabel(): ?string
    {
        return FixedTermWeek::enabled()
            ? FixedTermWeek::termLabel($this->term_number)
            : $this->semester?->name;
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(AcademicTerm::class, 'semester_id');
    }

    /** The question's own subject, else its bank's. */
    public function effectiveSubject(): ?Subject
    {
        return $this->subject ?? $this->bank?->subjects->first();
    }

    public function effectiveGrade(): ?int
    {
        return $this->grade_id ?? $this->bank?->grade_level;
    }

    public function effectiveTermNumber(): ?int
    {
        if (! FixedTermWeek::enabled()) {
            return null;
        }

        return $this->term_number ?: $this->bank?->term_number;
    }

    public function effectiveTermName(): string
    {
        if (FixedTermWeek::enabled()) {
            return FixedTermWeek::termLabel($this->effectiveTermNumber()) ?? '';
        }

        $semester = $this->semester_id ? $this->semester : $this->bank?->term;

        return trim($semester?->name ?? '');
    }

    /** Reading passage (القطعة) this question belongs to; kept even if the passage is soft-deleted. */
    public function passage(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\QuestionBankCore\Models\Passage::class)->withTrashed();
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(SubjectLesson::class, 'lesson_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function weekLabel(): ?string
    {
        return FixedTermWeek::enabled()
            ? FixedTermWeek::weekLabel($this->week_number)
            : $this->week?->name;
    }

    public function week(): BelongsTo
    {
        return $this->belongsTo(StudyWeek::class);
    }

    /**
     * Skill taxonomy link (QB rebuild #248). Additive — legacy code ignores it.
     */
    public function skill(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\QuestionBankCore\Models\Skill::class, 'skill_id');
    }

    /**
     * Normalized answers (QB rebuild #258). Kept in sync with the legacy
     * answer_data JSON; legacy views still read answer_data.
     */
    public function answers(): HasMany
    {
        return $this->hasMany(\App\Modules\QuestionBankCore\Models\QuestionAnswer::class, 'question_id')
            ->orderBy('sort_order');
    }

    /**
     * Exam questions copied from this bank question (usage tracking + used-question guards).
     */
    public function examUses(): HasMany
    {
        return $this->hasMany(ExamQuestion::class, 'source_bank_question_id');
    }

    /**
     * Whether this question is currently used in any exam (blocks hard-delete → archive instead).
     */
    public function isUsedInExam(): bool
    {
        return $this->examUses()->exists();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(QuestionImportBatch::class, 'import_batch_id');
    }

    public function getDisplayBodyAttribute(): string
    {
        $locale = app()->getLocale();
        if ($locale === 'en' && ! empty($this->body_en)) {
            return $this->body_en;
        }
        return $this->body_ar;
    }
}
