<?php

namespace App\Modules\QuestionBanks\Support;

use App\Models\QuestionBank;
use App\Models\StudyWeek;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Modules\QuestionBankCore\Services\QbScopeService;
use App\Support\FixedTermWeek;
use Illuminate\Support\Collection;

final class QuestionBankClassification
{
    private ?Collection $availableWeeks = null;

    private array $skillsByWeek = [];

    public function __construct(private QuestionBank $bank, private ?int $schoolId = null) {}

    public static function weekField(): string
    {
        return FixedTermWeek::enabled() ? 'week_number' : 'week_id';
    }

    public static function numberedSkillLabel(Skill $skill): string
    {
        return trim($skill->name).' (رقم '.$skill->id.')';
    }

    public function weeks(): Collection
    {
        return $this->availableWeeks ??= $this->loadWeeks();
    }

    private function loadWeeks(): Collection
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

    public function skillsForWeek(?int $weekId): Collection
    {
        return $this->skillsByWeek[$weekId ?? ''] ??= $this->skills($this->weeks()->where('id', $weekId));
    }

    public function skills(Collection $weeks, ?int $existingSkillId = null): Collection
    {
        if (config('awwal_plus.sync')) {
            return $this->platformSkills($weeks, $existingSkillId);
        }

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

    private function platformSkills(Collection $weeks, ?int $existingSkillId): Collection
    {
        $subjects = $this->bank->subjects()->get(['subjects.id', 'subjects.name', 'subjects.template_subject_id']);
        $subjectIds = app(QbScopeService::class)->skillSubjectIds($subjects);
        $weekIds = $weeks->pluck('id');
        $inWeeks = fn ($query) => $query->whereIn('week_number', $weekIds);

        return Skill::query()
            ->whereNull('school_id')
            ->whereIn('subject_id', $subjectIds)
            ->where(fn ($query) => $query->doesntHave('weeks')->orWhereHas('weeks', $inWeeks))
            ->where(fn ($query) => $query->where('status', 'active')
                ->when($existingSkillId, fn ($query, $id) => $query->orWhere('id', $id)))
            ->where(fn ($query) => $query->doesntHave('grades')
                ->orWhereHas('grades', fn ($grades) => $grades->where('grade_level', $this->bank->grade_level)))
            ->where(fn ($query) => $query->whereNull('term_number')->orWhere('term_number', $this->bank->term_number))
            ->with(['weeks' => $inWeeks])
            ->orderBy('name')
            ->get(['id', 'name'])
            ->flatMap(function (Skill $skill) {
                $numbers = $skill->weekNumbers() ?: [null];
                $skill->unsetRelation('weeks');

                return array_map(fn (?int $week) => (clone $skill)->setAttribute('week_number', $week), $numbers);
            });
    }
}
