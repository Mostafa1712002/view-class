<?php

namespace App\Modules\QuestionBanks\Support;

use App\Models\QuestionBank;
use App\Models\StudyWeek;
use App\Modules\QuestionBankCore\Models\Skill;
use Illuminate\Support\Collection;

final class QuestionBankClassification
{
    public function __construct(private QuestionBank $bank, private ?int $schoolId = null) {}

    public function weeks(): Collection
    {
        if (! $this->bank->semester_id) {
            return collect();
        }

        return StudyWeek::query()
            ->where('academic_term_id', $this->bank->semester_id)
            ->orderBy('sort_order')
            ->get(['id', 'name']);
    }

    public function skills(Collection $weeks, ?int $existingSkillId = null): Collection
    {
        if ($weeks->isEmpty()) {
            return collect();
        }

        $subjectIds = $this->bank->subjects()->pluck('subjects.id');
        $schools = array_filter([$this->bank->school_id, $this->schoolId]);

        return Skill::query()
            ->whereIn('subject_id', $subjectIds)
            ->whereIn('week_id', $weeks->pluck('id'))
            ->where(fn ($q) => $q->where('status', 'active')
                ->when($existingSkillId, fn ($q, $id) => $q->orWhere('id', $id)))
            ->where(fn ($q) => $q->whereNull('school_id')->orWhereIn('school_id', $schools))
            ->when($this->bank->grade_level, fn ($q, $grade) => $q->where(fn ($w) => $w->whereNull('grade_level')->orWhere('grade_level', $grade)))
            ->where(fn ($q) => $q->whereNull('semester_id')->orWhere('semester_id', $this->bank->semester_id))
            ->orderBy('name')
            ->get(['id', 'name', 'week_id']);
    }
}
