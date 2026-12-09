<?php

namespace App\Support\AwwalPlus;

use App\Modules\QuestionBankCore\Models\Skill;
use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class AwwalPlusSkillSync
{
    private const PLATFORM = 'awwal_plus';

    private const TERMS = [1 => 'first', 2 => 'second', 3 => 'third'];

    public function __construct(private AwwalPlusSubjectSync $subjects) {}

    public function pullSkills(): array
    {
        $counts = ['added' => 0, 'updated' => 0, 'deleted' => 0, 'pushed' => 0, 'conflicts' => 0, 'issues' => [
            'plus_skills_missing_subject' => 0,
            'week_rows_missing_skill' => 0,
            'classroom_rows_missing_skill' => 0,
            'questions_missing_skill' => 0,
            'weeks_out_of_range' => 0,
        ]];
        if (! config('awwal_plus.sync')) {
            return $counts;
        }

        // Compare against this local snapshot under row locks before applying Plus data.
        $beforePull = $this->linkedSkills()->with(['weeks', 'grades'])->get()->keyBy('external_id');
        $plus = $this->subjects->plus();
        [$remote, $counts['issues']] = $plus->transaction(fn () => $this->readPlusSkills($plus, $counts['issues']));

        $ids = $remote->keys()->merge($beforePull->keys())->unique();
        foreach ($ids->chunk(500) as $chunk) {
            DB::transaction(function () use ($chunk, $remote, $beforePull, &$counts) {
                $local = $this->linkedSkills()->whereIntegerInRaw('external_id', $chunk)
                    ->with(['weeks', 'grades'])->orderBy('id')->lockForUpdate()->get()->keyBy('external_id');
                $weeks = [];
                $grades = [];

                foreach ($chunk as $id) {
                    $skill = $local->get($id);
                    $data = $remote->get($id);
                    if ($skill?->trashed()) {
                        continue;
                    }
                    if ($skill !== null) {
                        $previous = $beforePull->get($id);
                        if ($previous === null || $previous->getAttributes() !== $skill->getAttributes()
                            || $previous->weekNumbers() !== $skill->weekNumbers()
                            || $previous->gradeLevels() !== $skill->gradeLevels()) {
                            continue;
                        }
                    }
                    if ($data === null) {
                        if ($skill !== null) {
                            $skill->delete();
                            $counts['deleted']++;
                        }

                        continue;
                    }
                    if ($skill?->sync_status === 'failed') {
                        $plusValues = [
                            'id' => $id,
                            'name' => $data['name'],
                            'subject_id' => $data['plus_subject_id'],
                            'term' => $data['plus_term'],
                            'weeks' => $data['weeks'],
                            'grades' => $data['grades'],
                        ];
                        Log::info('Awwal Plus skill values before retrying a local edit', $plusValues);

                        if ($skill->name !== $data['name'] || $skill->subject_id !== $data['subject_id']
                            || $skill->term_number !== $data['term_number'] || $skill->weekNumbers() !== $data['weeks']
                            || $skill->gradeLevels() !== $data['grades']) {
                            AwwalPlusSyncLog::conflict('skills', [
                                'plus_id' => $id, 'skill_id' => $skill->id, 'winner' => 'local',
                                'losing_values' => $plusValues,
                            ]);
                            $counts['conflicts']++;
                        }

                        continue;
                    }

                    $skill ??= new Skill([
                        'school_id' => null, 'status' => 'active', 'skill_type' => 'normal',
                        'external_platform' => self::PLATFORM, 'external_id' => $id,
                    ]);
                    $count = $skill->exists ? 'updated' : 'added';
                    $weeksChanged = ($skill->exists ? $skill->weekNumbers() : []) !== $data['weeks'];
                    $gradesChanged = ($skill->exists ? $skill->gradeLevels() : []) !== $data['grades'];
                    $skill->fill([
                        'name' => $data['name'],
                        'subject_id' => $data['subject_id'],
                        'term_number' => $data['term_number'],
                        'week_number' => $data['weeks'][0] ?? null,
                        'grade_level' => $data['grades'][0] ?? null,
                    ]);
                    if ($skill->isDirty() || $weeksChanged || $gradesChanged) {
                        $now = now();
                        $skill->forceFill([
                            'updated_at' => $now, 'last_synced_at' => $now, 'sync_status' => 'linked', 'sync_error' => null,
                        ])->save();
                        $counts[$count]++;
                    } elseif ($skill->sync_status !== 'linked') {
                        $this->saveStatus($skill, 'linked');
                    }
                    if ($weeksChanged) {
                        $weeks[$skill->id] = $data['weeks'];
                    }
                    if ($gradesChanged) {
                        $grades[$skill->id] = $data['grades'];
                    }
                }

                $this->replaceSelections('skill_weeks', 'week_number', $weeks);
                $this->replaceSelections('skill_grades', 'grade_level', $grades);
            });
        }

        Skill::query()->whereNull('school_id')->where(fn (Builder $query) => $query
            ->whereNull('external_id')->orWhere('sync_status', 'failed'))
            ->eachById(function (Skill $skill) use (&$counts) {
                if ($this->push($skill)) {
                    $counts['pushed']++;
                }
            });
        $this->linkedSkills()->onlyTrashed()->where('sync_status', 'pending_delete')->eachById($this->deleteInPlus(...));

        return $counts;
    }

    private function readPlusSkills(Connection $plus, array $issues): array
    {
        $subjects = $plus->table('subjects')->pluck('type', 'id');
        $ready = $this->subjects->readySubjects()->where('external_platform', self::PLATFORM)
            ->whereNotNull('external_id')->pluck('id', 'external_id');
        $classroomGrades = $this->subjects->classroomGrades($plus);
        $skills = $plus->table('skills')->get(['id', 'name', 'subject_id', 'term'])->keyBy('id');

        $weeks = [];
        foreach ($plus->table('skill_weeks')->get(['skill_id', 'week']) as $row) {
            $valid = $row->week >= 1 && $row->week <= 19;
            $issues['weeks_out_of_range'] += (int) ! $valid;
            if (! $skills->has($row->skill_id)) {
                $issues['week_rows_missing_skill']++;
            } elseif ($valid) {
                $weeks[$row->skill_id][$row->week] = (int) $row->week;
            }
        }

        $grades = [];
        foreach ($plus->table('skill_classroom')->get(['skill_id', 'classroom_id']) as $row) {
            $grade = $classroomGrades[$row->classroom_id] ?? null;
            if (! $skills->has($row->skill_id)) {
                $issues['classroom_rows_missing_skill']++;
            } elseif ($grade !== null) {
                $grades[$row->skill_id][$grade] = $grade;
            }
        }

        $terms = array_flip(self::TERMS);
        $remote = collect();
        foreach ($skills as $skill) {
            $subjectId = $skill->subject_id;
            $hasSubject = $subjectId !== null && $subjects->has($subjectId);
            if ($subjectId !== null && ! $hasSubject) {
                $issues['plus_skills_missing_subject']++;
            }
            if ($hasSubject && PlusSubjectRules::isSpecial($subjects->get($subjectId))) {
                continue;
            }

            $skillWeeks = $weeks[$skill->id] ?? [];
            $skillGrades = $grades[$skill->id] ?? [];
            sort($skillWeeks, SORT_NUMERIC);
            sort($skillGrades, SORT_NUMERIC);
            $remote->put($skill->id, [
                'name' => $skill->name,
                'subject_id' => $hasSubject ? $ready->get($subjectId) : null,
                'term_number' => $terms[$skill->term] ?? null,
                'weeks' => $skillWeeks,
                'grades' => $skillGrades,
                'plus_subject_id' => $subjectId,
                'plus_term' => $skill->term,
            ]);
        }

        $issues['questions_missing_skill'] = $plus->table('questions')->whereNotNull('skill_id')
            ->whereNotIn('skill_id', $plus->table('skills')->select('id'))->count();

        return [$remote, $issues];
    }

    private function linkedSkills(): Builder
    {
        return Skill::withTrashed()->whereNull('school_id')->where('external_platform', self::PLATFORM)
            ->whereNotNull('external_id');
    }

    private function replaceSelections(string $table, string $column, array $selections): void
    {
        if ($selections === []) {
            return;
        }

        DB::table($table)->whereIntegerInRaw('skill_id', array_keys($selections))->delete();
        $rows = [];
        $now = now();
        foreach ($selections as $skillId => $values) {
            foreach ($values as $value) {
                $rows[] = ['skill_id' => $skillId, $column => $value, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    public function push(Skill $skill): bool
    {
        if (! config('awwal_plus.sync') || $skill->school_id !== null || $skill->trashed()) {
            return false;
        }

        return DB::transaction(function () use ($skill) {
            try {
                $local = Skill::query()->whereNull('school_id')->lockForUpdate()->find($skill->id);
                if ($local === null || ($local->external_id !== null && $local->external_platform !== self::PLATFORM)) {
                    return false;
                }
                $subjectId = $this->subjects->readySubjects()->where('external_platform', self::PLATFORM)
                    ->whereKey($local->subject_id)->value('external_id');
                if ($subjectId === null) {
                    throw new RuntimeException(__('sprint4.skills.plus.subject_required', [], 'ar'));
                }
                $term = self::TERMS[$local->term_number] ?? null;
                if ($term === null) {
                    throw new RuntimeException(__('sprint4.skills.plus.term_required', [], 'ar'));
                }

                $local->load(['weeks', 'grades']);
                $plus = $this->subjects->plus();
                $id = $plus->transaction(fn () => $this->writePlusSkill($plus, $local, $subjectId, $term));
            } catch (Throwable $exception) {
                $this->saveStatus($skill, 'failed', $this->subjects->shortError($exception));

                return false;
            }

            $this->saveStatus($skill, 'linked', link: ['external_platform' => self::PLATFORM, 'external_id' => $id]);

            return true;
        });
    }

    private function writePlusSkill(Connection $plus, Skill $skill, int $subjectId, string $term): int
    {
        $now = now('UTC');
        $data = ['name' => $skill->name, 'subject_id' => $subjectId, 'term' => $term, 'updated_at' => $now];
        $id = $skill->external_id;
        if ($id === null) {
            $id = $plus->table('skills')->insertGetId($data + ['created_at' => $now]);
        } else {
            $remote = $plus->table('skills')->where('id', $id);
            if ($remote->lockForUpdate()->first(['id']) === null) {
                throw new RuntimeException(__('sprint4.skills.plus.missing_skill', ['id' => $id], 'ar'));
            }
            $remote->update($data);
        }

        $weekRows = $plus->table('skill_weeks')->where('skill_id', $id)->whereBetween('week', [1, 19]);
        $existing = $weekRows->pluck('week')->all();
        $weeks = $skill->weekNumbers();
        $removed = array_diff($existing, $weeks);
        if ($removed !== []) {
            $weekRows->whereIn('week', $removed)->delete();
        }
        $this->insertPlusSelections($plus, 'skill_weeks', 'week', array_diff($weeks, $existing), $id, $now);

        $classroomGrades = $this->subjects->classroomGrades($plus);
        $classroomRows = $plus->table('skill_classroom')->where('skill_id', $id);
        $existing = $classroomRows->pluck('classroom_id')->all();
        $grades = $skill->gradeLevels();
        $existingGrades = array_filter(array_intersect_key($classroomGrades, array_flip($existing)), fn ($grade) => $grade !== null);
        $newGrades = array_diff($grades, $existingGrades);
        $newClassrooms = array_keys(array_filter($classroomGrades, fn ($grade) => in_array($grade, $newGrades, true)));
        $removed = array_filter($existing, fn ($classroomId) => isset($classroomGrades[$classroomId])
            && ! in_array($classroomGrades[$classroomId], $grades, true));
        if ($removed !== []) {
            $classroomRows->whereIntegerInRaw('classroom_id', $removed)->delete();
        }
        $this->insertPlusSelections($plus, 'skill_classroom', 'classroom_id', $newClassrooms, $id, $now);

        return $id;
    }

    private function insertPlusSelections(Connection $plus, string $table, string $column, array $values, int $id, CarbonInterface $now): void
    {
        foreach (array_chunk($values, 200) as $chunk) {
            $plus->table($table)->insert(array_map(fn ($value) => [
                'skill_id' => $id, $column => $value, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
    }

    public function deleteInPlus(Skill $skill): void
    {
        if (! config('awwal_plus.sync') || $skill->school_id !== null || ! $skill->trashed()
            || $skill->external_platform !== self::PLATFORM || $skill->external_id === null) {
            return;
        }

        DB::transaction(function () use ($skill) {
            $local = $this->linkedSkills()->onlyTrashed()->lockForUpdate()->find($skill->id);
            if ($local === null) {
                return;
            }

            try {
                $plus = $this->subjects->plus();
                $usage = $plus->transaction(fn () => $this->deleteUnusedSkill($plus, $local->external_id));
            } catch (Throwable $exception) {
                $this->saveStatus($skill, 'pending_delete', __('sprint4.skills.plus.delete_failed', [
                    'error' => $this->subjects->shortError($exception),
                ], 'ar'));

                return;
            }

            if ($usage !== []) {
                $this->saveStatus($skill, 'kept_in_plus', __('sprint4.skills.plus.kept', ['usage' => implode('، ', $usage)], 'ar'));
            } else {
                $this->saveStatus($skill, 'linked');
            }
        });
    }

    private function deleteUnusedSkill(Connection $plus, int $id): array
    {
        $remote = $plus->table('skills')->where('id', $id);
        if ($remote->lockForUpdate()->first(['id']) === null) {
            return [];
        }

        $usage = [];
        foreach (config('awwal_plus.skill_usage_tables') as $table) {
            $count = $plus->table($table)->where('skill_id', $id)->count();
            if ($count > 0) {
                $usage[] = "$table ($count)";
            }
        }
        if ($usage === []) {
            $plus->table('skill_weeks')->where('skill_id', $id)->delete();
            $plus->table('skill_classroom')->where('skill_id', $id)->delete();
            $remote->delete();
        }

        return $usage;
    }

    private function saveStatus(Skill $skill, string $status, ?string $error = null, array $link = []): void
    {
        $values = $link + ['sync_status' => $status, 'sync_error' => $error];
        if (in_array($status, ['linked', 'kept_in_plus'], true)) {
            $values['last_synced_at'] = now();
        }

        $skill->newModelQuery()->whereKey($skill->id)->toBase()->update($values);
        $skill->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }
}
