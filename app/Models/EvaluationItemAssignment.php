<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EvaluationItemAssignment extends Model
{
    protected $fillable = ['form_id', 'subject_id', 'item_id', 'evaluator_id', 'submitted_at'];

    protected $casts = ['submitted_at' => 'datetime'];

    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluator_id');
    }
}
