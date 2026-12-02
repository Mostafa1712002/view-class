<?php

namespace App\Models;

use App\Models\Concerns\ScopedToSchool;
use App\Support\ActiveSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WeeklyPlanNoteTemplate extends Model
{
    use ScopedToSchool;

    public function scopeVisibleInActiveSchool(Builder $query): Builder
    {
        if (ActiveSchool::seesAllSchools()) {
            return $query;
        }

        return $query->where(fn (Builder $templates) => $templates
            ->whereNull($templates->qualifyColumn('school_id'))
            ->orWhere(fn (Builder $schoolTemplates) => $schoolTemplates->forActiveSchool()));
    }

    protected $fillable = [
        'school_id',
        'created_by',
        'title',
        'body',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
