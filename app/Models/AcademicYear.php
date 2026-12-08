<?php

namespace App\Models;

use App\Models\Concerns\ScopedToSchool;
use App\Support\PlatformCalendar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AcademicYear extends Model
{
    use ScopedToSchool;
    use HasFactory;
    protected $fillable = [
        'name',
        'school_id',
        'start_date',
        'end_date',
        'is_current',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'is_current' => 'boolean',
    ];

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function classes(): HasMany
    {
        return $this->hasMany(ClassRoom::class);
    }

    public function terms(): HasMany
    {
        return $this->hasMany(AcademicTerm::class)->orderBy('sort_order');
    }

    public function scopeCurrent($query)
    {
        return $query->where('is_current', true);
    }

    public function scopeOwnedBySchoolOrPlatform(Builder $query, int|array|null $school): Builder
    {
        $column = $query->qualifyColumn('school_id');

        if ($school === null) {
            return PlatformCalendar::enabled() ? $query->whereNull($column) : $query->whereRaw('1 = 0');
        }

        if (! PlatformCalendar::enabled()) {
            return $query->whereIn($column, (array) $school);
        }

        $query->where(fn (Builder $owner) => $owner->whereIn($column, (array) $school)->orWhereNull($column));

        return PlatformCalendar::orderSchoolFirst($query, 'academic_years.school_id is null');
    }

    protected function applySchoolFilter(Builder $query, array $schoolIds): Builder
    {
        return $this->scopeOwnedBySchoolOrPlatform($query, $schoolIds);
    }

    public static function currentForSchool(?int $schoolId): ?self
    {
        return static::ownedBySchoolOrPlatform($schoolId)->current()->first();
    }

    public function setAsCurrent(): void
    {
        // Remove current flag from other years in same school
        $peers = static::query();
        if ($this->school_id === null) {
            $peers->whereNull('school_id');
        } else {
            $peers->where('school_id', $this->school_id);
        }

        $peers
            ->where('id', '!=', $this->id)
            ->update(['is_current' => false]);

        $this->update(['is_current' => true]);
    }
}
