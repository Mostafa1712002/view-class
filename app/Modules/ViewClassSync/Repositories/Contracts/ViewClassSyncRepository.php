<?php

namespace App\Modules\ViewClassSync\Repositories\Contracts;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * All database access of the my.viewclass.com sync. Every write is idempotent:
 * re-running with the same snapshot changes nothing.
 */
interface ViewClassSyncRepository
{
    public const PLATFORM = 'viewclass';

    /** Local id linked to a source row, or null. */
    public function linkedId(string $entity, string|int $externalId): ?int;

    /** True when the sync created the linked local row (only those are overwritten). */
    public function isOwned(string $entity, string|int $externalId): bool;

    public function link(string $entity, string|int $externalId, int $localId, bool $owned): void;

    /** Drop the in-memory link cache (after a rolled-back transaction). */
    public function forgetCache(): void;

    /** True when another source row already points at this local row. */
    public function localIdLinked(string $entity, int $localId): bool;

    /**
     * Create-or-update the local row linked to a source row.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string,mixed>  $attributes  written on create and (when owned) on update
     * @param  array<string,mixed>  $createOnly  written on create only
     * @return array{0: Model, 1: string} model + created|updated|unchanged|linked (not owned: left as is)
     */
    public function syncLinked(string $entity, string|int $externalId, string $modelClass, array $attributes, array $createOnly = []): array;

    /**
     * Create-or-update a row found by exact column values (question banks / questions).
     *
     * @param  class-string<Model>  $modelClass
     * @return array{0: Model|null, 1: string} model + created|updated|unchanged|skipped (soft-deleted locally)
     */
    public function syncWhere(string $modelClass, array $keys, array $attributes): array;

    /** Write only the attributes whose value really changed. Returns true when saved. */
    public function applyChanges(Model $model, array $attributes): bool;

    public function findUser(int $id): ?User;

    public function findUserByNationalId(string $nationalId): ?User;

    public function findUserByUsername(string $username): ?User;

    public function usernameTaken(string $username): bool;

    public function emailTaken(string $email): bool;

    public function isSuperAdmin(User $user): bool;

    public function createUser(array $attributes): User;

    public function ensureRole(int $userId, string $slug): bool;

    public function roleId(string $slug): ?int;

    /** Insert a pivot row unless one with the same key columns exists. */
    public function ensurePivot(string $table, array $keys, array $extra = []): bool;

    /** Remove the student from sync-managed classes it no longer belongs to. */
    public function pruneEnrolments(int $studentId, array $keepClassIds): int;

    public function syncStudentProfile(int $userId, array $attributes): string;

    /**
     * The school's current academic year (+ a current term), created when missing.
     *
     * @return array{0: int, 1: string} year id + created|unchanged
     */
    public function currentYearId(int $schoolId, string $name, string $start, string $end, string $termName): array;

    public function currentTermId(int $yearId): ?int;

    public function classYearId(int $classId): ?int;

    /** Replace a question's answer rows when they differ. Returns true when replaced. */
    public function syncAnswers(Model $question, array $rows): bool;

    /** Global job title id by slug; created (school_id NULL) when missing and $names [ar, en] are given. */
    public function jobTitleId(string $slug, ?array $names = null): ?int;

    /** Make a job title hold exactly these permission slugs (scope school). Returns true when it changed. */
    public function syncJobTitlePermissions(int $jobTitleId, array $slugs): bool;

    /** @return array<string, true> "student|class|date|period" of the attendance rows of these classes ('' = daily) */
    public function attendanceKeys(array $classIds): array;

    /** Bulk insert, rows that hit a unique key are ignored. Returns rows inserted. */
    public function insertIgnore(string $table, array $rows): int;

    /** @param array<string|int, int> $map external id => local id, all owned */
    public function linkMany(string $entity, array $map): void;

    /** @return list<array{id:int,start:string,end:string}> academic years of a school */
    public function schoolYears(int $schoolId): array;
}
