<?php

namespace App\Models;

use App\Models\Concerns\ScopedToSchool;
use App\Support\PlatformCalendar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AcademicTerm extends Model
{
    use ScopedToSchool;
    protected $fillable = [
        'academic_year_id',
        'name',
        'start_date',
        'end_date',
        'is_current',
        'sort_order',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'is_current' => 'boolean',
    ];

    protected function applySchoolFilter(Builder $query, array $schoolIds): Builder
    {
        $query->whereHas('academicYear', fn (Builder $related) => $related->ownedBySchoolOrPlatform($schoolIds));

        return $query->when(PlatformCalendar::enabled(), fn (Builder $terms) => PlatformCalendar::orderSchoolFirst(
            $terms,
            '(select school_id is null from academic_years where academic_years.id = academic_terms.academic_year_id)'
        ));
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function getIsCurrentByDateAttribute(): bool
    {
        $today = now('Asia/Riyadh')->toDateString();

        return $this->start_date && $this->end_date
            && $this->start_date->toDateString() <= $today
            && $this->end_date->toDateString() >= $today;
    }

    public function currentWeek(): ?StudyWeek
    {
        return $this->weeks()->current()->first();
    }

    public function weeks(): HasMany
    {
        return $this->hasMany(StudyWeek::class)->orderBy('sort_order');
    }
}
