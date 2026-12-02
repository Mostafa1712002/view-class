<?php

namespace App\Models;

use App\Models\Concerns\ScopedToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClassRoom extends Model
{
    use ScopedToSchool;
    use HasFactory;
    protected $table = 'classes';

    /** A school is single-gender (card MX0W71Kh): the class takes the school's student_gender, never its own input. */
    protected static function booted(): void
    {
        static::saving(function (ClassRoom $class) {
            $schoolGender = \Illuminate\Support\Facades\DB::table('sections')
                ->join('schools', 'schools.id', '=', 'sections.school_id')
                ->where('sections.id', $class->section_id)
                ->value('schools.student_gender');
            if ($schoolGender !== null) {
                $class->gender = $schoolGender;
            }
        });
    }

    protected $fillable = [
        'name',
        'section_id',
        'academic_year_id',
        'grade_level',
        'gender',
        'division',
        'number',
        'lead_teacher_id',
        'capacity',
        'room',
        'is_active',
    ];

    protected $casts = [
        'capacity' => 'integer',
        'number' => 'integer',
        'is_active' => 'boolean',
    ];

    protected function applySchoolFilter(Builder $query, array $schoolIds): Builder
    {
        return $query->whereHas('section', fn (Builder $related) => $related->whereIn($related->qualifyColumn('school_id'), $schoolIds));
    }

    protected function teacherAssignmentIds(int $userId)
    {
        return \Illuminate\Support\Facades\DB::table('class_teacher')->where('teacher_id', $userId)->select('class_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function leadTeacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_teacher_id');
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'class_student', 'class_id', 'student_id')
            ->withPivot('result')
            ->withTimestamps();
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(Schedule::class, 'class_id');
    }

    public function weeklyPlans(): HasMany
    {
        return $this->hasMany(WeeklyPlan::class, 'class_id');
    }

    public function exams(): HasMany
    {
        return $this->hasMany(Exam::class, 'class_id');
    }

    public function getActiveSchedule()
    {
        return $this->schedules()->active()->first();
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->name} - {$this->division}";
    }

    public function getGradeLevelLabelAttribute(): string
    {
        $levels = [
            1 => 'الأول',
            2 => 'الثاني',
            3 => 'الثالث',
            4 => 'الرابع',
            5 => 'الخامس',
            6 => 'السادس',
        ];

        return $levels[$this->grade_level] ?? "الصف {$this->grade_level}";
    }

    public function getAvailableSeatsAttribute(): int
    {
        return $this->capacity - $this->students()->count();
    }

    public function hasAvailableSeats(): bool
    {
        return $this->available_seats > 0;
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForSection($query, int $sectionId)
    {
        return $query->where('section_id', $sectionId);
    }

    public function scopeForAcademicYear($query, int $yearId)
    {
        return $query->where('academic_year_id', $yearId);
    }
}
