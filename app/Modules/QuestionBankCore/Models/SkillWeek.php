<?php

namespace App\Modules\QuestionBankCore\Models;

use Illuminate\Database\Eloquent\Model;

class SkillWeek extends Model
{
    protected $fillable = ['week_number'];

    protected $casts = ['week_number' => 'integer'];
}
