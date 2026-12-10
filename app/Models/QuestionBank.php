<?php

namespace App\Models;

use App\Modules\QuestionBankCore\Services\QbScopeService;
use App\Support\FixedTermWeek;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class QuestionBank extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'school_id',
        'name_ar',
        'name_en',
        'description',
        'is_library',
        'is_owner_bank',
        'visibility',
        'status',
        'source',
        'grade_level',
        'semester_id',
        'term_number',
        'category_type',
        'is_ana_qudurat_linkable',
        'exportable',
        'external_id',
        'external_platform',
        'link_status',
        'sync_status',
        'last_sync_at',
        'metadata',
        'created_by',
        'imported_by',
    ];

    protected $casts = [
        'term_number' => 'integer',
        'is_library' => 'boolean',
        'is_owner_bank' => 'boolean',
        'is_ana_qudurat_linkable' => 'boolean',
        'exportable' => 'boolean',
        'grade_level' => 'integer',
        'last_sync_at' => 'datetime',
        'metadata' => 'array',
    ];

    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_PRIVATE = 'private';

    public const TIER_OWNER = 'owner';
    public const TIER_PUBLIC = 'public';
    public const TIER_PRIVATE = 'private';

    /** Which of the three tiers a bank belongs to (owner wins over visibility). */
    public function getTierAttribute(): string
    {
        if ($this->is_owner_bank) {
            return self::TIER_OWNER;
        }

        return $this->visibility === self::VISIBILITY_PUBLIC ? self::TIER_PUBLIC : self::TIER_PRIVATE;
    }

    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';
    public const STATUS_UNDER_REVIEW = 'under_review';
    public const STATUS_ARCHIVED = 'archived';

    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_LIBRARY = 'library';
    public const SOURCE_IMPORT = 'import';
    public const SOURCE_ANA_QUDURAT = 'ana_qudurat';
    public const SOURCE_AL_AWWAL    = 'al_awwal';
    public const SOURCE_AWWAL_PLUS = 'awwal_plus';

    public const CATEGORY_SCHOOL = 'school';
    public const CATEGORY_QUDURAT = 'qudurat';
    public const CATEGORY_VERBAL = 'verbal';
    public const CATEGORY_QUANTITATIVE = 'quantitative';
    public const CATEGORY_SPEED_READING = 'speed_reading';
    public const CATEGORY_SPECIAL_PROGRAM = 'special_program';

    public function isKeyedToAwwalPlus(): bool
    {
        return $this->external_platform === self::SOURCE_AWWAL_PLUS && $this->external_id !== null;
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function gradeLabel(): ?string
    {
        return __('question_banks.grades')[$this->grade_level] ?? ($this->isKeyedToAwwalPlus() ? 'الصف غير محدد' : null);
    }

    public function termLabel(): ?string
    {
        return FixedTermWeek::enabled()
            ? FixedTermWeek::termLabel($this->term_number)
            : $this->term?->name;
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(AcademicTerm::class, 'semester_id');
    }

    /**
     * Schools a general (public) bank is explicitly shared with.
     * An empty selection shares a public bank with schools of the same stage.
     * It is also visible when either school has no stage or the bank has no school.
     */
    public function sharedSchools(): BelongsToMany
    {
        return $this->belongsToMany(School::class, 'question_bank_schools');
    }

    public function scopeVisibleToSchool(Builder $query, ?int $schoolId, bool $includeOwner = false, bool $includeLibrary = false): Builder
    {
        if ($schoolId === null) {
            return $query;
        }

        $stage = School::withTrashed()->whereKey($schoolId)->value('stage');

        return $query->where(function (Builder $visible) use ($schoolId, $stage, $includeOwner, $includeLibrary) {
            $visible->where('question_banks.school_id', $schoolId)
                ->when($includeOwner, fn (Builder $banks) => $banks->orWhere('is_owner_bank', true))
                ->when($includeLibrary, fn (Builder $banks) => $banks->orWhere('is_library', true))
                ->orWhere(function (Builder $public) use ($schoolId, $stage) {
                    $public->where('visibility', self::VISIBILITY_PUBLIC)
                        ->where(function (Builder $shares) use ($schoolId, $stage) {
                            $shares->where(function (Builder $empty) use ($stage) {
                                $empty->whereDoesntHave('sharedSchools', fn (Builder $schools) => $schools->withTrashed());

                                if ($stage !== null) {
                                    $empty->where(fn (Builder $creators) => $creators
                                        ->whereNull('question_banks.school_id')
                                        ->orWhereHas('school', fn (Builder $school) => $school->withTrashed()
                                            ->where(fn (Builder $stages) => $stages->whereNull('stage')->orWhere('stage', $stage))));
                                }
                            })->orWhereHas('sharedSchools', fn (Builder $schools) => $schools->whereKey($schoolId));
                        });
                });
        });
    }

    /**
     * Banks of the same subject, grade and term: the only destinations a question may be copied to.
     * A value the source itself lacks is not a constraint.
     *
     * @param  Collection<int, Subject>  $subjects
     * @param  int|string|null  $term  fixed term number, or the term name when terms are dated
     */
    public function scopeMatchingClassification(Builder $query, Collection $subjects, ?int $grade, int|string|null $term): Builder
    {
        return $query
            ->when($subjects->isNotEmpty(), fn (Builder $banks) => $banks->whereHas('subjects', fn (Builder $subject) => $subject
                ->whereKey(app(QbScopeService::class)->sameSubjectIds($subjects))))
            ->when($grade, fn (Builder $banks) => $banks->where('grade_level', $grade))
            ->when($term, fn (Builder $banks) => FixedTermWeek::enabled()
                ? $banks->where('term_number', $term)
                : $banks->whereHas('term', fn (Builder $terms) => $terms->whereRaw('TRIM(name) = ?', [trim($term)])));
    }

    /**
     * Hide banks whose owner picked specific people («اطلاع فقط» / «إضافة وتعديل»)
     * from everyone else, unless the bank is general (public). Admins and the creator always see them.
     */
    public function scopeAccessibleTo(Builder $query, ?User $user): Builder
    {
        if (! $user || $user->isSuperAdmin() || $user->isSchoolAdmin()) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->where('question_banks.visibility', self::VISIBILITY_PUBLIC)
            ->orWhere('question_banks.created_by', $user->id)
            ->orWhereDoesntHave('members')
            ->orWhereHas('members', fn (Builder $m) => $m->where('users.id', $user->id)));
    }

    /** Role of $user on this bank's explicit list: 'viewer', 'editor' or null. */
    public function memberRoleOf(User $user): ?string
    {
        return $this->members->firstWhere('id', $user->id)?->pivot->role;
    }

    /** True when owners restricted the bank to a named list (any viewer/editor chosen). */
    public function hasMemberList(): bool
    {
        return $this->members->isNotEmpty();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function subjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class, 'question_bank_subjects');
    }

    /** The subject the bank pages show and edit; a bank may be linked to others as well. */
    public function mainSubject(): ?Subject
    {
        return $this->subjects->firstWhere('id', $this->subject_id) ?? $this->subjects->first();
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'question_bank_users')->withPivot('role');
    }

    public function viewers(): BelongsToMany
    {
        return $this->members()->wherePivot('role', 'viewer');
    }

    public function editors(): BelongsToMany
    {
        return $this->members()->wherePivot('role', 'editor');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(BankQuestion::class);
    }

    public function getDisplayNameAttribute(): string
    {
        $locale = app()->getLocale();
        if ($locale === 'en' && ! empty($this->name_en)) {
            return $this->name_en;
        }
        return $this->name_ar;
    }
}
