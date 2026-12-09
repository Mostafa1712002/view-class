<?php

namespace App\Modules\QuestionBanks\Support;

use App\Models\QuestionBank;
use App\Models\StudyWeek;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Support\FixedTermWeek;
use Illuminate\Support\Collection;

final class QuestionBankClassification
{
    public function __construct(private QuestionBank $bank, private ?int $schoolId = null) {}

    public static function weekField(): string
    {
        return FixedTermWeek::enabled() ? 'week_number' : 'week_id';
    }

    public function weeks(): Collection
    {
        if (FixedTermWeek::enabled()) {
            return collect(FixedTermWeek::weeks())->map(fn ($name, $id) => (object) ['id' => $id, 'name' => $name])->values();
        }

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
        $fixed = FixedTermWeek::enabled();
        if (! $fixed && $weeks->isEmpty()) {
            return collect();
        }

        $subjectIds = $this->bank->subjects()->pluck('subjects.id');
        $schools = array_filter([$this->bank->school_id, $this->schoolId]);
        $termField = $fixed ? 'term_number' : 'semester_id';
        $weekField = self::weekField();

        return Skill::query()
            ->whereIn('subject_id', $subjectIds)
            ->when($fixed,
                fn ($q) => $q->where(fn ($weeksQuery) => $weeksQuery
                    ->whereIn($weekField, $weeks->pluck('id'))->orWhereNull($weekField)),
                fn ($q) => $q->whereIn($weekField, $weeks->pluck('id')))
            ->where(fn ($q) => $q->where('status', 'active')
                ->when($existingSkillId, fn ($q, $id) => $q->orWhere('id', $id)))
            ->where(fn ($q) => $q->whereNull('school_id')->orWhereIn('school_id', $schools))
            ->when($this->bank->grade_level, fn ($q, $grade) => $q->where(fn ($w) => $w->whereNull('grade_level')->orWhere('grade_level', $grade)))
            ->where(fn ($q) => $q->whereNull($termField)->orWhere($termField, $this->bank->{$termField}))
            ->orderBy('name')
            ->get(['id', 'name', $weekField]);
    }
}
