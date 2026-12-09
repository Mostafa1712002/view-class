<?php

namespace App\Support\AwwalPlus;

use App\Models\Subject;
use App\Modules\SpecialPrograms\Actions\Import\AlAwwalLevelMap;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class AwwalPlusSubjectSync
{
    public const LAST_RUN_KEY = 'awwal-plus-sync:last-run';

    public const SUBJECT_USAGE_TABLES = [
        'questions', 'skills', 'teacher_section_subject', 'teachers', 'exams', 'teacher_exams',
        'quizzes', 'diagnostic_exams', 'print_exams', 'parent_level_tests', 'student_trainings',
        'solved_trainings', 'student_program_progress', 'student_program_questions',
        'qiyas_exam_subjects', 'nafis_exam_subjects', 'tahsili_exam_subjects', 'islamic_exam_subjects',
    ];

    private const PLATFORM = 'awwal_plus';

    public function __construct(private AlAwwalLevelMap $levelMap) {}

    public function pull(bool $withSkills = false, string $trigger = 'command'): array
    {
        $lock = Cache::lock('awwal-plus-sync', 300);
        if (! $lock->get()) {
            return ['busy' => true];
        }

        $log = new AwwalPlusSyncLog;
        try {
            $counts = $log->run('subjects', $trigger, $this->syncSubjects(...));
            if ($withSkills && config('awwal_plus.sync') && Schema::hasColumn('skills', 'external_platform')) {
                $counts['skills'] = $log->run('skills', $trigger, fn () => app(AwwalPlusSkillSync::class)->pullSkills());
            }
            if ($withSkills && config('awwal_plus.sync') && Cache::has(AwwalPlusQuestionSync::IMPORTED_AT_KEY)
                && Schema::hasTable('awwal_plus_questions')) {
                $counts['questions'] = $log->run('questions', $trigger, fn () => app(AwwalPlusQuestionSync::class)->pull());
            }

            $summary = ['time' => now()->toDateTimeString()] + $counts;
            $previous = Cache::get(self::LAST_RUN_KEY, []);
            if (isset($counts['skills'])) {
                $summary['skills']['time'] = $summary['time'];
            } elseif (isset($previous['skills'])) {
                $summary['skills'] = $previous['skills'];
            }
            if (isset($counts['questions'])) {
                $summary['questions']['time'] = $summary['time'];
            } elseif (isset($previous['questions'])) {
                $summary['questions'] = $previous['questions'];
            }
            Cache::forever(self::LAST_RUN_KEY, $summary);

            return $counts;
        } finally {
            $log->prune();
            $lock->release();
        }
    }

    private function syncSubjects(): array
    {
        $plus = $this->plus();
        $counts = DB::transaction(fn () => $this->pullSubjects($plus));
        $counts['pushed'] = 0;

        foreach ($this->readySubjects()->whereNull('external_id')->get() as $subject) {
            if ($this->push($subject)) {
                $counts['pushed']++;
            }
        }

        foreach ($this->readySubjects()->onlyTrashed()->where('sync_status', 'pending_delete')->get() as $subject) {
            $this->deleteInPlus($subject);
        }

        return $counts;
    }

    private function pullSubjects(Connection $plus): array
    {
        $ready = $this->readySubjects()->withTrashed()->orderBy('id')->lockForUpdate()->get();
        $linked = $ready->where('external_platform', self::PLATFORM)->whereNotNull('external_id')->keyBy('external_id');
        $unlinked = $ready->whereNull('external_id')->whereNull('deleted_at')
            ->groupBy(fn (Subject $subject) => PlusSubjectRules::normalizeName($subject->name));

        [$regular, $subjectGrades] = $plus->transaction(function () use ($plus) {
            $regular = $plus->table('subjects')->orderBy('id')->get(['id', 'name', 'type'])
                ->reject(fn ($subject) => PlusSubjectRules::isSpecial($subject->type))
                ->keyBy('id');

            $classroomGrades = $this->classroomGrades($plus);
            $subjectGrades = [];
            foreach ($plus->table('classroom_subject')->get(['subject_id', 'classroom_id']) as $link) {
                $grade = $classroomGrades[$link->classroom_id] ?? null;
                if ($grade !== null) {
                    $subjectGrades[$link->subject_id][$grade] = (string) $grade;
                }
            }

            return [$regular, $subjectGrades];
        });

        $counts = ['added' => 0, 'updated' => 0, 'deleted' => 0];

        foreach ($regular as $remote) {
            $subject = $linked->get($remote->id);
            if ($subject?->trashed()) {
                continue;
            }

            $grades = array_values($subjectGrades[$remote->id] ?? []);
            sort($grades, SORT_NUMERIC);

            $subject ??= $unlinked->get(PlusSubjectRules::normalizeName($remote->name))?->shift();
            $subject ??= new Subject(['school_id' => null, 'source' => 'viewclass', 'is_active' => true]);
            $count = $subject->exists ? 'updated' : 'added';

            $subject->forceFill([
                'name' => $remote->name,
                'grade_levels' => $grades === [] ? null : $grades,
                'external_platform' => self::PLATFORM,
                'external_id' => $remote->id,
            ]);

            if ($subject->isDirty()) {
                $this->saveStatus($subject, 'linked');
                $counts[$count]++;
            }
        }

        foreach ($linked as $externalId => $subject) {
            if (! $regular->has($externalId) && ! $subject->trashed()) {
                $subject->delete();
                $counts['deleted']++;
            }
        }

        return $counts;
    }

    public function push(Subject $subject): bool
    {
        if ($subject->school_id !== null || $subject->trashed()) {
            return false;
        }

        try {
            return DB::transaction(function () use ($subject) {
                $ready = $this->readySubjects()->lockForUpdate()->find($subject->getKey());
                if ($ready === null) {
                    return false;
                }
                if ($ready->external_id !== null) {
                    return $ready->external_platform === self::PLATFORM;
                }

                $plus = $this->plus();
                $externalId = $plus->transaction(function () use ($plus, $ready) {
                    $candidates = $plus->table('subjects')->where('name', $ready->name)
                        ->orderBy('id')->lockForUpdate()->get(['id', 'name', 'type']);
                    $linkedIds = $this->readySubjects()->withTrashed()->where('external_platform', self::PLATFORM)
                        ->whereIn('external_id', $candidates->pluck('id'))
                        ->pluck('external_id')->flip();
                    $match = $candidates->first(fn ($candidate) => $candidate->name === $ready->name
                        && ! PlusSubjectRules::isSpecial($candidate->type)
                        && ! $linkedIds->has($candidate->id));

                    $now = now();
                    $externalId = $match->id ?? $plus->table('subjects')->insertGetId([
                        'name' => $ready->name,
                        'type' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $grades = array_map('strval', $ready->grade_levels ?? []);
                    $existing = $plus->table('classroom_subject')->where('subject_id', $externalId)
                        ->pluck('classroom_id')->flip();

                    $links = [];
                    foreach ($this->classroomGrades($plus) as $classroomId => $grade) {
                        if ($grade !== null && in_array((string) $grade, $grades, true) && ! $existing->has($classroomId)) {
                            $links[] = [
                                'subject_id' => $externalId,
                                'classroom_id' => $classroomId,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }
                    if ($links !== []) {
                        $plus->table('classroom_subject')->insert($links);
                    }

                    return $externalId;
                });

                $ready->forceFill(['external_platform' => self::PLATFORM, 'external_id' => $externalId]);
                $this->saveStatus($ready, 'linked');

                return true;
            });
        } catch (Throwable $exception) {
            $this->readySubjects()->whereKey($subject->getKey())->whereNull('external_id')->update([
                'sync_status' => 'failed',
                'sync_error' => $this->shortError($exception),
            ]);

            return false;
        }
    }

    public function updateInPlus(Subject $subject, string $name, ?array $grades): bool
    {
        if (! config('awwal_plus.sync') || $subject->school_id !== null || $subject->trashed()
            || $subject->external_platform !== self::PLATFORM || $subject->external_id === null) {
            return false;
        }

        if ($grades !== null) {
            $grades = array_values(array_unique(array_map('strval', $grades)));
            sort($grades, SORT_NUMERIC);
        }

        try {
            $plus = $this->plus();
            $plus->transaction(function () use ($plus, $subject, $name, $grades) {
                $id = $subject->external_id;
                $remote = $plus->table('subjects')->where('id', $id);
                $current = $remote->lockForUpdate()->first(['name']);
                if ($current === null) {
                    throw new RuntimeException('المادة المرتبطة غير موجودة في الأول بلس.');
                }

                $now = now('UTC');
                if ($current->name !== $name) {
                    $remote->update(['name' => $name, 'updated_at' => $now]);
                }
                if (empty($grades)) {
                    return;
                }

                $grades = array_map('intval', $grades);
                $classroomGrades = $this->classroomGrades($plus);
                $classroomRows = $plus->table('classroom_subject')->where('subject_id', $id);
                $existing = $classroomRows->pluck('classroom_id')->all();
                $existingGrades = array_filter(array_intersect_key($classroomGrades, array_flip($existing)), fn ($grade) => $grade !== null);
                $newGrades = array_diff($grades, $existingGrades);
                $newClassrooms = array_keys(array_filter($classroomGrades, fn ($grade) => in_array($grade, $newGrades, true)));
                $removed = array_filter($existing, fn ($classroomId) => isset($classroomGrades[$classroomId])
                    && ! in_array($classroomGrades[$classroomId], $grades, true));
                if ($removed !== []) {
                    $classroomRows->whereIntegerInRaw('classroom_id', $removed)->delete();
                }

                foreach (array_chunk($newClassrooms, 200) as $chunk) {
                    $plus->table('classroom_subject')->insert(array_map(fn ($classroomId) => [
                        'subject_id' => $id, 'classroom_id' => $classroomId, 'created_at' => $now, 'updated_at' => $now,
                    ], $chunk));
                }
            });

            $updated = clone $subject;
            $updated->fill(['name' => $name, 'grade_levels' => $grades]);
            DB::transaction(fn () => $this->saveStatus($updated, 'linked'));

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function deleteInPlus(Subject $subject): void
    {
        if ($subject->school_id !== null || ! $subject->trashed()
            || $subject->external_platform !== self::PLATFORM || $subject->external_id === null) {
            return;
        }

        try {
            $plus = $this->plus();
            $usage = $plus->transaction(function () use ($plus, $subject) {
                $id = $subject->external_id;
                $remote = $plus->table('subjects')->where('id', $id);
                if ($remote->lockForUpdate()->first(['id']) === null) {
                    return [];
                }

                $usage = [];
                $schema = $plus->getSchemaBuilder();
                foreach (self::SUBJECT_USAGE_TABLES as $table) {
                    if ($schema->hasTable($table)) {
                        $count = $plus->table($table)->where('subject_id', $id)->count();
                        if ($count > 0) {
                            $usage[] = "$table ($count)";
                        }
                    }
                }
                if ($usage !== []) {
                    return $usage;
                }

                $plus->table('classroom_subject')->where('subject_id', $id)->delete();
                $remote->delete();

                return [];
            });
        } catch (Throwable $exception) {
            $this->saveStatus($subject, 'pending_delete', __('sprint4.subjects.plus.pending_delete', [
                'error' => $this->shortError($exception),
            ]));

            return;
        }

        if ($usage !== []) {
            $this->saveStatus($subject, 'kept_in_plus', __('sprint4.subjects.plus.kept', [
                'usage' => implode('، ', $usage),
            ], 'ar'));
        } else {
            $this->saveStatus($subject, 'linked');
        }
    }

    public function plus(): Connection
    {
        return DB::connection(config('awwal_plus.connection'));
    }

    public function readySubjects(): Builder
    {
        return Subject::query()->whereNull('school_id');
    }

    public function classroomGrades(Connection $plus): array
    {
        return $plus->table('classrooms as c')
            ->join('grades as g', 'g.id', '=', 'c.Grade_id')
            ->get(['c.id', 'c.Name_Class', 'g.school_type_id'])
            ->mapWithKeys(fn ($classroom) => [
                $classroom->id => $this->levelMap->grade((int) $classroom->school_type_id, (string) $classroom->Name_Class),
            ])
            ->all();
    }

    private function saveStatus(Subject $subject, string $status, ?string $error = null): void
    {
        $subject->forceFill(['sync_status' => $status, 'sync_error' => $error]);
        if ($status !== 'pending_delete') {
            $subject->last_synced_at = now();
        }
        $nameChanged = $subject->exists && $subject->isDirty('name');
        $subject->save();

        if ($nameChanged && $subject->wasChanged('name') && $subject->external_platform === self::PLATFORM
            && $subject->external_id !== null) {
            AwwalPlusQuestionSync::renameBanksToSubject($subject->id);
        }
    }

    public static function shortError(Throwable $exception): string
    {
        $cause = $exception instanceof QueryException ? ($exception->getPrevious() ?? $exception) : $exception;

        return Str::limit($cause->getMessage(), 250);
    }
}
