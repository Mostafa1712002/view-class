<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MasterSubject extends Model
{
    protected $fillable = ['name_ar', 'name_en', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function subjects(): HasMany
    {
        return $this->hasMany(Subject::class);
    }
}
