<?php

namespace App\Modules\QuestionBankCore\Repositories;

use App\Modules\QuestionBankCore\Models\Skill;
use App\Modules\QuestionBankCore\Repositories\Contracts\SkillRepository;
use App\Support\FixedTermWeek;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EloquentSkillRepository implements SkillRepository
{
    public function listForScope(?int $schoolId): Collection
    {
        return $this->scopedQuery($schoolId)
            ->where('status', 'active')
            ->orderBy('name')
            ->get();
    }

    public function listForQuestionForm(?int $schoolId, ?int $subjectId, ?int $semesterId, ?int $weekId): Collection
    {
        return $this->scopedQuery($schoolId)
            ->where('status', 'active')
            ->when($subjectId, fn (Builder $q) => $q->where('subject_id', $subjectId))
            ->when($semesterId, fn (Builder $q) => $q->where('semester_id', $semesterId))
            ->when($weekId, fn (Builder $q) => $q->where('week_id', $weekId))
            ->orderBy('name')
            ->get();
    }

    public function paginateForAdmin(?int $schoolId, array $filters, int $perPage = 20): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $platform = (bool) config('awwal_plus.sync');
        $fixed = $platform || FixedTermWeek::enabled();
        $termField = $fixed ? 'term_number' : 'semester_id';
        $weekField = $fixed ? 'week_number' : 'week_id';

        return ($platform ? Skill::query()->whereNull('school_id')->with(['weeks', 'grades']) : $this->scopedQuery($schoolId))
            ->when($platform && ($filters['plus_deletions'] ?? false), fn (Builder $q) => $q->onlyTrashed()
                ->whereIn('sync_status', ['kept_in_plus', 'pending_delete']))
            ->with($fixed ? ['subject:id,name', 'lesson:id,name_ar'] : ['subject:id,name', 'semester:id,name', 'week:id,name', 'lesson:id,name_ar'])
            ->when($filters['q'] ?? null, fn (Builder $q, $term) => $q->where('name', 'like', "%{$term}%"))
            ->when($filters['subject_id'] ?? null, fn (Builder $q, $v) => $q->where('subject_id', $v))
            ->when($filters['grade_level'] ?? null, fn (Builder $q, $v) => $platform
                ? $q->whereHas('grades', fn (Builder $grades) => $grades->where('grade_level', $v))
                : $q->where('grade_level', $v))
            ->when($filters[$termField] ?? null, fn (Builder $q, $v) => $q->where($termField, $v))
            ->when($filters[$weekField] ?? null, fn (Builder $q, $v) => $platform
                ? $q->whereHas('weeks', fn (Builder $weeks) => $weeks->where('week_number', $v))
                : $q->where($weekField, $v))
            ->when($filters['skill_type'] ?? null, fn (Builder $q, $v) => $q->where('skill_type', $v))
            ->when(($filters['status'] ?? null), fn (Builder $q, $v) => $q->where('status', $v))
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function insertMany(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        if (config('awwal_plus.sync')) {
            return DB::transaction(function () use ($rows) {
                $created = [];
                foreach ($rows as $row) {
                    $skill = new Skill($row);
                    $skill->forceFill(['created_at' => $row['created_at'], 'updated_at' => $row['updated_at']])->save();
                    $skill->weeks()->create(['week_number' => $skill->week_number]);
                    $skill->grades()->create(['grade_level' => $skill->grade_level]);
                    $created[] = $skill;
                }

                return $created;
            });
        }
        Skill::query()->insert($rows);

        return [];
    }

    public function find(int $id): ?Skill
    {
        return Skill::query()->with(['subject', 'semester', 'week', 'assignments'])->find($id);
    }

    public function create(array $data): Skill
    {
        if (config('awwal_plus.sync')) {
            return DB::transaction(function () use ($data) {
                $skill = Skill::query()->create(Arr::except($data, ['weeks', 'grade_levels']));
                $this->syncSelections($skill, $data['weeks'], $data['grade_levels']);

                return $skill;
            });
        }

        return Skill::query()->create($data);
    }

    public function update(Skill $skill, array $data): Skill
    {
        if (config('awwal_plus.sync')) {
            return DB::transaction(function () use ($skill, $data) {
                $skill = Skill::query()->lockForUpdate()->findOrFail($skill->id);
                $skill->fill(Arr::except($data, ['weeks', 'grade_levels']));
                $weeks = $data['weeks'];
                $grades = $data['grade_levels'];
                sort($weeks, SORT_NUMERIC);
                sort($grades, SORT_NUMERIC);
                $selectionsChanged = $skill->weekNumbers() !== $weeks || $skill->gradeLevels() !== $grades;
                if ($skill->isDirty() || $selectionsChanged) {
                    // A pull must preserve the edit while the write-through is still pending.
                    $skill->forceFill(['sync_status' => 'failed', 'sync_error' => null, 'updated_at' => now()])->save();
                }
                if ($selectionsChanged) {
                    $this->syncSelections($skill, $weeks, $grades);
                    $skill->unsetRelation('weeks')->unsetRelation('grades');
                }

                return $skill;
            });
        }

        $skill->update($data);

        return $skill->refresh();
    }

    public function delete(Skill $skill): bool
    {
        if (config('awwal_plus.sync')) {
            return DB::transaction(function () use ($skill) {
                $local = Skill::query()->lockForUpdate()->findOrFail($skill->id);
                if ($local->school_id === null && $local->external_platform === 'awwal_plus' && $local->external_id !== null) {
                    Skill::query()->whereKey($local->id)->toBase()->update(['sync_status' => 'pending_delete', 'sync_error' => null]);
                }

                return (bool) $local->delete();
            });
        }

        return (bool) $skill->delete();
    }

    private function syncSelections(Skill $skill, array $weeks, array $grades): void
    {
        $skill->weeks()->delete();
        $skill->weeks()->createMany(array_map(fn ($week) => ['week_number' => $week], $weeks));
        $skill->grades()->delete();
        $skill->grades()->createMany(array_map(fn ($grade) => ['grade_level' => $grade], $grades));
    }

    /**
     * School scope, fail-open only for super-admin (null scope). A scoped query
     * returns the school's own rows plus globally shared rows (school_id null).
     */
    private function scopedQuery(?int $schoolId): Builder
    {
        $query = Skill::query();

        if ($schoolId !== null) {
            $query->where(function (Builder $q) use ($schoolId) {
                $q->where('school_id', $schoolId)->orWhereNull('school_id');
            });
        }

        return $query;
    }
}
