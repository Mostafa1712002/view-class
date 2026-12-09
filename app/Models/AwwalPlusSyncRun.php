<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AwwalPlusSyncRun extends Model
{
    protected $fillable = [
        'entity', 'trigger', 'status', 'pulled', 'pushed', 'conflicts',
        'counts', 'details', 'error', 'started_at', 'finished_at', 'seconds',
    ];

    protected function casts(): array
    {
        return [
            'counts' => 'array',
            'details' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
