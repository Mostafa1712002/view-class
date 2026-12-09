<?php

namespace App\Modules\QuestionBankCore\Models;

use App\Models\AcademicTerm;
use App\Models\StudyWeek;
use App\Models\Subject;
use App\Support\FixedTermWeek;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Educational skill (المهارة) — classifies questions by subject/term/week (#248).
 * semester_id → academic_terms, week_id → study_weeks.
 */
class Skill extends Model
{
    use SoftDeletes;

    protected $table = 'skills';

    protected $fillable = [
        'school_id',
        'name',
        'subject_id',
        'grade_level',
        'semester_id',
        'term_number',
        'week_id',
        'week_number',
        'lesson_id',
        'skill_type',
        'is_tahsili',
        'is_ability',
        'status',
        'created_by',
        'external_platform',
        'external_id',
        'sync_status',
        'sync_error',
        'last_synced_at',
    ];

    protected $casts = [
        'term_number' => 'integer',
        'week_number' => 'integer',
        'is_tahsili' => 'boolean',
        'is_ability' => 'boolean',
        'external_platform' => 'string',
        'external_id' => 'integer',
        'sync_status' => 'string',
        'sync_error' => 'string',
        'last_synced_at' => 'datetime',
    ];

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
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

    public function weekLabel(): ?string
    {
        return FixedTermWeek::enabled()
            ? FixedTermWeek::weekLabel($this->week_number)
            : $this->week?->name;
    }

    public function week(): BelongsTo
    {
        return $this->belongsTo(StudyWeek::class, 'week_id');
    }

    public function weeks(): HasMany
    {
        return $this->hasMany(SkillWeek::class);
    }

    public function grades(): HasMany
    {
        return $this->hasMany(SkillGrade::class);
    }

    /** @return list<int> */
    public function weekNumbers(): array
    {
        if (! config('awwal_plus.sync')) {
            return $this->week_number === null ? [] : [$this->week_number];
        }

        return $this->weeks->pluck('week_number')->sort()->values()->all();
    }

    /** @return list<int> */
    public function gradeLevels(): array
    {
        if (! config('awwal_plus.sync')) {
            return $this->grade_level === null ? [] : [(int) $this->grade_level];
        }

        return $this->grades->pluck('grade_level')->sort()->values()->all();
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(\App\Models\SubjectLesson::class, 'lesson_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(SkillAssignment::class);
    }
}
