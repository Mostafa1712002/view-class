<?php

namespace App\Modules\QuestionBankCore\Models;

use Illuminate\Database\Eloquent\Model;

class SkillGrade extends Model
{
    protected $fillable = ['grade_level'];

    protected $casts = ['grade_level' => 'integer'];
}
