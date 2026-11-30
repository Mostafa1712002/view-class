<?php

namespace App\Modules\ViewClassSync\Repositories;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\ClassRoom;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Modules\ViewClassSync\Repositories\Contracts\ViewClassSyncRepository;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

final class EloquentViewClassSyncRepository implements ViewClassSyncRepository
{
    /** @var array<string, array{0:int,1:bool}|false> "entity|external" => [local id, owned] */
    private array $links = [];

    /** @var array<string, int|null> */
    private array $roleIds = [];

    /** @var array<string, int> */
    private array $jobTitles = [];

    public function linkedId(string $entity, string|int $externalId): ?int
    {
        return $this->linkRow($entity, $externalId)[0] ?? null;
    }

    public function isOwned(string $entity, string|int $externalId): bool
    {
        return (bool) ($this->linkRow($entity, $externalId)[1] ?? false);
    }

    private function linkRow(string $entity, string|int $externalId): array|false
    {
        $key = $entity.'|'.$externalId;
        if (! array_key_exists($key, $this->links)) {
            $row = DB::table('source_links')->where([
                'platform' => self::PLATFORM, 'entity' => $entity, 'external_id' => (string) $externalId,
            ])->first(['local_id', 'owned']);
            $this->links[$key] = $row ? [(int) $row->local_id, (bool) $row->owned] : false;
        }

        return $this->links[$key];
    }

    public function link(string $entity, string|int $externalId, int $localId, bool $owned): void
    {
        DB::table('source_links')->updateOrInsert(
            ['platform' => self::PLATFORM, 'entity' => $entity, 'external_id' => (string) $externalId],
            ['local_id' => $localId, 'owned' => $owned, 'updated_at' => now(), 'created_at' => now()],
        );
        $this->links[$entity.'|'.$externalId] = [$localId, $owned];
    }

    public function forgetCache(): void
    {
        $this->links = [];
        $this->jobTitles = []; // may have been created inside the rolled-back transaction
    }

    public function localIdLinked(string $entity, int $localId): bool
    {
        return DB::table('source_links')->where([
            'platform' => self::PLATFORM, 'entity' => $entity, 'local_id' => $localId,
        ])->exists();
    }

    public function syncLinked(string $entity, string|int $externalId, string $modelClass, array $attributes, array $createOnly = []): array
    {
        $id = $this->linkedId($entity, $externalId);
        $model = $id ? $this->query($modelClass)->find($id) : null;

        if (! $model) {
            $model = (new $modelClass)->forceFill($attributes + $createOnly);
            $model->save();
            $this->link($entity, $externalId, $model->getKey(), true);

            return [$model, 'created'];
        }
        if (! $this->isOwned($entity, $externalId)) {
            return [$model, 'linked'];
        }

        return [$model, $this->applyChanges($model, $attributes) ? 'updated' : 'unchanged'];
    }

    public function syncWhere(string $modelClass, array $keys, array $attributes): array
    {
        $model = $this->query($modelClass)->where($keys)->first();
        if (! $model) {
            $model = (new $modelClass)->forceFill($keys + $attributes);
            $model->save();

            return [$model, 'created'];
        }
        if (method_exists($model, 'trashed') && $model->trashed()) {
            return [null, 'skipped']; // deleted locally on purpose: don't resurrect
        }

        return [$model, $this->applyChanges($model, $attributes) ? 'updated' : 'unchanged'];
    }

    public function applyChanges(Model $model, array $attributes): bool
    {
        $changed = false;
        foreach ($attributes as $key => $value) {
            if (! $this->same($model->getAttribute($key), $value)) {
                $model->forceFill([$key => $value]);
                $changed = true;
            }
        }
        if ($changed) {
            $model->save();
        }

        return $changed;
    }

    /**
     * Value equality that ignores MySQL's storage quirks: JSON key order,
     * decimal "1.00" vs 1, tinyint vs bool, date vs "Y-m-d".
     */
    private function same(mixed $current, mixed $new): bool
    {
        $norm = function (mixed $v): mixed {
            if ($v instanceof DateTimeInterface) {
                return $v->format('H:i:s') === '00:00:00' ? $v->format('Y-m-d') : $v->format('Y-m-d H:i:s');
            }
            if (is_array($v)) {
                $sort = function (array $a) use (&$sort): array {
                    if (! array_is_list($a)) {
                        ksort($a);
                    }

                    return array_map(fn ($x) => is_array($x) ? $sort($x) : $x, $a);
                };

                return json_encode($sort($v), JSON_UNESCAPED_UNICODE);
            }

            return is_bool($v) ? (int) $v : $v;
        };
        if ($current instanceof DateTimeInterface && is_string($new)) {
            return $current->format(strlen($new) > 10 ? 'Y-m-d H:i:s' : 'Y-m-d') === $new;
        }
        $a = $norm($current);
        $b = $norm($new);
        if (is_string($a) && is_string($b)) {
            return $a === $b;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }

    private function query(string $modelClass)
    {
        $q = $modelClass::query();

        return in_array(SoftDeletes::class, class_uses_recursive($modelClass), true) ? $q->withTrashed() : $q;
    }

    public function findUser(int $id): ?User
    {
        return User::withTrashed()->find($id);
    }

    public function findUserByNationalId(string $nationalId): ?User
    {
        return User::withTrashed()->where('national_id', $nationalId)->orderBy('id')->first();
    }

    public function findUserByUsername(string $username): ?User
    {
        return User::withTrashed()->where('username', $username)->first();
    }

    public function usernameTaken(string $username): bool
    {
        return User::withTrashed()->where('username', $username)->exists();
    }

    public function emailTaken(string $email): bool
    {
        return User::withTrashed()->where('email', $email)->exists();
    }

    public function isSuperAdmin(User $user): bool
    {
        return $user->roles()->where('slug', 'super-admin')->exists();
    }

    public function createUser(array $attributes): User
    {
        $user = (new User)->forceFill($attributes);
        $user->save();

        return $user;
    }

    public function roleId(string $slug): ?int
    {
        return $this->roleIds[$slug] ??= Role::where('slug', $slug)->value('id');
    }

    public function ensureRole(int $userId, string $slug): bool
    {
        $roleId = $this->roleId($slug);

        return $roleId !== null && $this->ensurePivot('role_user', ['user_id' => $userId, 'role_id' => $roleId]);
    }

    public function ensurePivot(string $table, array $keys, array $extra = []): bool
    {
        if (DB::table($table)->where($keys)->exists()) {
            return false;
        }
        return DB::table($table)->insert($keys + $extra + ['created_at' => now(), 'updated_at' => now()]);
    }

    public function pruneEnrolments(int $studentId, array $keepClassIds): int
    {
        $managed = DB::table('source_links')->where(['platform' => self::PLATFORM, 'entity' => 'class'])->select('local_id');

        return DB::table('class_student')
            ->where('student_id', $studentId)
            ->whereIn('class_id', $managed)
            ->whereNotIn('class_id', $keepClassIds ?: [0])
            ->delete();
    }

    public function syncStudentProfile(int $userId, array $attributes): string
    {
        $profile = StudentProfile::where('user_id', $userId)->first();
        if (! $profile) {
            (new StudentProfile)->forceFill(['user_id' => $userId] + $attributes)->save();

            return 'created';
        }

        return $this->applyChanges($profile, $attributes) ? 'updated' : 'unchanged';
    }

    public function currentYearId(int $schoolId, string $name, string $start, string $end, string $termName): array
    {
        $status = 'unchanged';
        $year = AcademicYear::where('school_id', $schoolId)->where('is_current', true)->orderByDesc('id')->first();
        if (! $year) {
            $year = (new AcademicYear)->forceFill([
                'school_id' => $schoolId, 'name' => $name, 'start_date' => $start, 'end_date' => $end, 'is_current' => true,
            ]);
            $year->save();
            $status = 'created';
        }
        if (! AcademicTerm::where('academic_year_id', $year->id)->where('is_current', true)->exists()) {
            (new AcademicTerm)->forceFill([
                'academic_year_id' => $year->id, 'name' => $termName, 'is_current' => true, 'sort_order' => 1,
            ])->save();
            $status = 'created';
        }

        return [$year->id, $status];
    }

    public function classYearId(int $classId): ?int
    {
        return ClassRoom::whereKey($classId)->value('academic_year_id');
    }

    public function currentTermId(int $yearId): ?int
    {
        return AcademicTerm::where('academic_year_id', $yearId)->where('is_current', true)->value('id');
    }

    public function jobTitleId(string $slug, ?array $names = null): ?int
    {
        if (isset($this->jobTitles[$slug])) {
            return $this->jobTitles[$slug];
        }
        $id = DB::table('job_titles')->whereNull('school_id')->where('slug', $slug)->value('id');
        if (! $id && $names) {
            $id = DB::table('job_titles')->insertGetId([
                'school_id' => null, 'slug' => $slug, 'name_ar' => $names[0], 'name_en' => $names[1], 'is_active' => true,
                'sort_order' => (int) DB::table('job_titles')->whereNull('school_id')->max('sort_order') + 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id ? $this->jobTitles[$slug] = (int) $id : null;
    }

    public function syncJobTitlePermissions(int $jobTitleId, array $slugs): bool
    {
        $want = DB::table('permissions')->whereIn('slug', $slugs)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $have = DB::table('job_title_permissions')->where('job_title_id', $jobTitleId)->orderBy('permission_id')
            ->pluck('permission_id')->map(fn ($id) => (int) $id)->all();
        if ($want === $have) {
            return false;
        }
        DB::table('job_title_permissions')->where('job_title_id', $jobTitleId)->delete();
        DB::table('job_title_permissions')->insert(array_map(fn ($id) => [
            'job_title_id' => $jobTitleId, 'permission_id' => $id, 'scope' => 'school', 'created_at' => now(), 'updated_at' => now(),
        ], $want));

        return true;
    }

    public function attendanceKeys(array $classIds): array
    {
        $keys = [];
        foreach (array_chunk($classIds, 200) as $chunk) {
            DB::table('attendances')->whereIn('class_id', $chunk)
                ->select(['id', 'student_id', 'class_id', 'date', 'period'])
                ->orderBy('id')->chunk(20000, function ($rows) use (&$keys) {
                    foreach ($rows as $r) {
                        $keys[$r->student_id.'|'.$r->class_id.'|'.substr((string) $r->date, 0, 10).'|'.$r->period] = true;
                    }
                });
        }

        return $keys;
    }

    public function insertIgnore(string $table, array $rows): int
    {
        $n = 0;
        foreach (array_chunk($rows, 1000) as $chunk) {
            $n += DB::table($table)->insertOrIgnore($chunk);
        }

        return $n;
    }

    public function linkMany(string $entity, array $map): void
    {
        $rows = [];
        foreach ($map as $external => $local) {
            $rows[] = ['platform' => self::PLATFORM, 'entity' => $entity, 'external_id' => (string) $external,
                'local_id' => $local, 'owned' => true, 'created_at' => now(), 'updated_at' => now()];
            $this->links[$entity.'|'.$external] = [$local, true];
        }
        $this->insertIgnore('source_links', $rows);
    }

    public function schoolYears(int $schoolId): array
    {
        return AcademicYear::where('school_id', $schoolId)->get(['id', 'start_date', 'end_date'])
            ->map(fn ($y) => ['id' => (int) $y->id, 'start' => $y->start_date->format('Y-m-d'), 'end' => $y->end_date->format('Y-m-d')])
            ->all();
    }

    public function syncAnswers(Model $question, array $rows): bool
    {
        $current = $question->answers()->get(['answer_text', 'answer_image', 'answer_content_type', 'is_correct', 'sort_order'])
            ->map(fn ($a) => [
                'answer_text' => $a->answer_text, 'answer_image' => $a->answer_image,
                'answer_content_type' => $a->answer_content_type, 'is_correct' => (bool) $a->is_correct, 'sort_order' => (int) $a->sort_order,
            ])->all();
        $wanted = array_map(fn ($r) => [
            'answer_text' => $r['answer_text'], 'answer_image' => $r['answer_image'],
            'answer_content_type' => $r['answer_content_type'], 'is_correct' => (bool) $r['is_correct'], 'sort_order' => (int) $r['sort_order'],
        ], $rows);
        if ($current === $wanted) {
            return false;
        }
        $question->answers()->delete();
        foreach ($rows as $row) {
            $question->answers()->create($row);
        }

        return true;
    }
}
