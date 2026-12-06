<?php

namespace App\Models;

use App\Models\Concerns\ScopedToSchool;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Subject extends Model
{
    use ScopedToSchool;
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'name_en',
        'short_name_ar',
        'short_name_en',
        'language',
        'code',
        'school_id',
        'master_subject_id',
        'description',
        'is_core',
        'grade_levels',
        'section',
        'credit_hours',
        'credit_hours_active',
        'total_hours',
        'credit_value',
        'icon',
        'certificate_order',
        'source',
        'template_subject_id',
        'is_active',
    ];

    protected $casts = [
        'master_subject_id' => 'integer',
        'is_core' => 'boolean',
        'is_active' => 'boolean',
        'credit_hours_active' => 'boolean',
        'grade_levels' => 'array',
        'credit_hours' => 'integer',
        'total_hours' => 'integer',
        'credit_value' => 'integer',
        'certificate_order' => 'integer',
    ];

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function masterSubject(): BelongsTo
    {
        return $this->belongsTo(MasterSubject::class);
    }

    public function bankQuestions(): HasMany
    {
        return $this->hasMany(BankQuestion::class);
    }

    protected function teacherAssignmentIds(int $userId)
    {
        return \Illuminate\Support\Facades\DB::table('subject_teacher')->where('user_id', $userId)->select('subject_id');
    }

    public function teachers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'subject_teacher', 'subject_id', 'teacher_id')
            ->withTimestamps();
    }

    public function scopeCore($query)
    {
        return $query->where('is_core', true);
    }

    public function scopeElective($query)
    {
        return $query->where('is_core', false);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForGradeLevel($query, int $level)
    {
        return $query->whereJsonContains('grade_levels', $level);
    }

    public function isAvailableForGrade(int $level): bool
    {
        return in_array($level, $this->grade_levels ?? []);
    }

    public function units(): HasMany
    {
        return $this->hasMany(SubjectUnit::class)->orderBy('sort_order');
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class)->orderBy('sort_order');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(Subject::class, 'template_subject_id');
    }

    public function getDisplayNameAttribute(): string
    {
        $locale = app()->getLocale();
        if ($locale === 'en' && ! empty($this->name_en)) {
            return $this->name_en;
        }
        return $this->name;
    }
}
