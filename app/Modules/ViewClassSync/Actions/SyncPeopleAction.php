<?php

namespace App\Modules\ViewClassSync\Actions;

use App\Models\User;
use App\Modules\ViewClassSync\DTOs\SyncReport;
use App\Modules\ViewClassSync\Repositories\Contracts\ViewClassSyncRepository;
use App\Modules\ViewClassSync\Support\SnapshotReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

/**
 * Teachers, school admins, students and parents → users + roles + links.
 *
 * Safety rules:
 *  - A user is matched by source link, then national id, then username (only when the
 *    national ids agree). A matched user the sync did not create is only linked: its
 *    school, profile fields and password are never touched. Super-admins are never linked.
 *  - Passwords are set on create only: national id, else a random string; both stored
 *    encrypted in plain_password_for_card (same convention as the user controllers).
 */
final class SyncPeopleAction
{
    private const ROLE_ORDER = ['student', 'teacher', 'school-admin', 'staff', 'parent']; // 'staff' = local «موظف» role: access from the job title only

    /** Source roles with no seeded job title: created once, global (school_id NULL), by slug. */
    private const NEW_TITLES = [
        'admin_assistant' => ['مساعد إداري', 'Administrative Assistant'],
        'admissions_officer' => ['مسؤول القبول والتسجيل', 'Admissions Officer'],
        'coordinator' => ['منسق', 'Coordinator'],
        'floor_supervisor' => ['مشرف دور', 'Floor Supervisor'],
    ];

    private bool $dryRun = false;

    private ?string $dryRunHash = null;

    /** @var array<int, ?string> source school id => male|female|both */
    private array $schoolGenders = [];

    public function __construct(private ViewClassSyncRepository $repo) {}

    public function execute(SnapshotReader $src, SyncReport $report, bool $dryRun = false): void
    {
        $this->dryRun = $dryRun;
        $this->schoolGenders = array_map(fn ($s) => $s['gender'] ?? null, $src->schools);

        // Students first so parent ↔ child links can be made in the same pass.
        $people = $src->people;
        uasort($people, fn ($a, $b) => isset($b['roles']['student']) <=> isset($a['roles']['student']) ?: $a['id'] <=> $b['id']);

        foreach ($people as $p) {
            $home = SnapshotReader::homeSchool($p);
            $schoolId = $home ? $this->repo->linkedId('school', $home) : null;
            $entity = $this->mainRole($p);
            if (! $schoolId) {
                $report->note("{$entity}: home school not imported");

                continue;
            }
            try {
                DB::transaction(fn () => $this->syncPerson($src, $p, $home, $schoolId, $entity, $report));
            } catch (Throwable $e) {
                $this->repo->forgetCache(); // links made inside the rolled-back transaction are gone
                // Exception text can carry names / national ids: report the id and type only.
                $report->note("{$entity}: failed (".class_basename($e).')');
                $report->failures[] = "{$entity} source#{$p['id']}: ".class_basename($e).' '.($e->getCode() ?: '')
                    .' at '.basename($e->getFile()).':'.$e->getLine();
            }
        }

        $this->syncTeaching($src, $report);
        $this->staffSkipped($src, $report);
    }

    private function syncPerson(SnapshotReader $src, array $p, int $home, int $schoolId, string $entity, SyncReport $report): void
    {
        [$user, $status, $owned] = $this->resolveUser($p, $report, $entity, $home);

        $jobTitleId = $this->jobTitleId($src, $p);
        if ($owned) {
            [$sectionId, $classId] = $this->homeClass($p, $home);
            $attrs = $this->profileAttributes($p, $home) + ['school_id' => $schoolId];
            if (isset($p['roles']['student'])) {
                $attrs += ['section_id' => $sectionId, 'class_room_id' => $classId];
            }
            if ($p['graduated_at']) {
                // The app's graduate = graduated_at (Promotion) + inactive (StudentController filters/counts).
                $attrs += ['graduated_at' => $p['graduated_at'], 'is_active' => false, 'status' => 'inactive'];
            }
            if ($jobTitleId) {
                $attrs['job_title_id'] = $jobTitleId;
            }
            if ($this->repo->applyChanges($user, $attrs) && $status !== 'created') {
                $status = 'updated';
            }
        }
        $report->add($home, $entity, $status);

        foreach (array_keys($p['roles']) as $role) {
            $this->repo->ensureRole($user->id, $role);
        }

        foreach (array_keys($p['teacher_schools']) as $sid) {
            if ($localSchool = $this->repo->linkedId('school', $sid)) {
                $this->repo->ensurePivot('teacher_assignments', [
                    'user_id' => $user->id, 'school_id' => $localSchool, 'role_id' => $this->repo->roleId('teacher'), 'job_title_id' => null,
                ]);
            }
        }
        foreach (array_keys($p['admin_schools']) as $sid) {
            if ($localSchool = $this->repo->linkedId('school', $sid)) {
                $this->repo->ensurePivot('admin_school', ['admin_id' => $user->id, 'school_id' => $localSchool]);
                // Per-school titles (users.job_title_id holds one): same rows as the teacher permissions screen.
                foreach (array_keys($p['staff_roles'][$sid] ?? []) as $roleId) {
                    $this->repo->ensurePivot('teacher_assignments', [
                        'user_id' => $user->id, 'school_id' => $localSchool, 'role_id' => $this->repo->roleId('school-admin'),
                        'job_title_id' => $this->repo->jobTitleId(SnapshotReader::STAFF_ROLES[$roleId], self::NEW_TITLES[SnapshotReader::STAFF_ROLES[$roleId]] ?? null),
                    ]);
                }
            }
        }

        if (isset($p['roles']['student'])) {
            $keep = [];
            foreach ($p['enrolments'] as $e) {
                if ($e['class'] && ($classId = $this->repo->linkedId('class', $e['class']))) {
                    $keep[] = $classId;
                    $this->repo->ensurePivot('class_student', ['class_id' => $classId, 'student_id' => $user->id]);
                }
            }
            $this->repo->pruneEnrolments($user->id, $keep);
            if (! $keep) {
                $report->note('students without a class (none in the source)');
            }
            if ($owned && $p['profile']) {
                $this->repo->syncStudentProfile($user->id, $p['profile']);
            }
        }

        foreach ($p['children'] as $childSourceId => $relation) {
            $childId = $this->repo->linkedId('user', $childSourceId);
            if (! $childId || ! isset($src->people[$childSourceId]['roles']['student'])) {
                $report->note('parent links skipped (child not imported: graduated or other school)');

                continue;
            }
            $linked = $this->repo->ensurePivot('parent_student', ['parent_id' => $user->id, 'student_id' => $childId], [
                'relationship' => $relation, 'is_primary' => $relation === 'father', 'can_receive_notifications' => true,
            ]);
            $report->add($home, 'parent_link', $linked ? 'created' : 'unchanged');
        }
    }

    /**
     * @return array{0: User, 1: string, 2: bool} user + created|unchanged|linked + owned by the sync
     */
    private function resolveUser(array $p, SyncReport $report, string $entity, int $home): array
    {
        if ($id = $this->repo->linkedId('user', $p['id'])) {
            if ($user = $this->repo->findUser($id)) {
                return [$user, 'unchanged', $this->repo->isOwned('user', $p['id'])];
            }
        }

        $match = $p['national_id'] ? $this->repo->findUserByNationalId($p['national_id']) : null;
        if (! $match && $p['username'] && ($byName = $this->repo->findUserByUsername($p['username']))) {
            if ((string) $byName->national_id === (string) $p['national_id']) {
                $match = $byName;
            } else {
                $report->note('username taken by another person → new user with a suffixed username');
            }
        }
        if ($match && ($this->repo->localIdLinked('user', $match->id) || $this->repo->isSuperAdmin($match))) {
            $report->note('national id / username shared with another imported or admin user → separate user');
            $match = null;
        }
        if ($match) {
            $this->repo->link('user', $p['id'], $match->id, false);

            return [$match, 'linked', false];
        }

        $plain = $p['national_id'] ?: Str::random(10);
        if (! $p['national_id']) {
            $report->note("{$entity}: no national id → random password (on the user card)");
        }
        $username = $this->freeUsername($p['username'] ?: 'vc'.$p['id']);
        $email = $p['email'] && ! $this->repo->emailTaken($p['email']) ? $p['email'] : $this->freeEmail($username);

        $user = $this->repo->createUser($this->profileAttributes($p, $home) + [
            'school_id' => $this->repo->linkedId('school', $home),
            'username' => $username,
            'email' => $email,
            'password' => $this->hash($plain),
            'plain_password_for_card' => encrypt($plain),
            'is_active' => true,
            'status' => 'active',
            'language' => 'ar',
            'language_preference' => 'ar',
            'timezone' => 'Asia/Riyadh',
        ]);
        $this->repo->link('user', $p['id'], $user->id, true);

        return [$user, 'created', true];
    }

    /** Fields kept in sync on every run for users the sync owns. */
    private function profileAttributes(array $p, int $home): array
    {
        $name = $p['name'] ?: 'ولي أمر';
        $schoolGender = $this->homeSchoolGender($p, $home);

        return [
            'name' => mb_substr($name, 0, 255),
            'name_ar' => mb_substr($name, 0, 255),
            'name_en' => $p['name_en'],
            'first_name' => $p['first_name'],
            'father_name' => $p['father_name'],
            'grandfather_name' => $p['grandfather_name'],
            'family_name' => $p['family_name'],
            'national_id' => $p['national_id'],
            'phone' => $p['phone'],
            'gender' => $p['gender'] ?? $schoolGender,
            'date_of_birth' => $p['birth_date'],
            'specialization' => $p['specialization'],
            'employee_id' => $p['employee_id'],
        ];
    }

    /** Staff/teachers have no gender in the source: a girls' school → female. */
    private function homeSchoolGender(array $p, int $home): string
    {
        return ($this->schoolGenders[$home] ?? null) === 'female' ? 'female' : 'male';
    }

    /** @return array{0:?int,1:?int} section id + class id of the student's home school */
    private function homeClass(array $p, int $home): array
    {
        $e = $p['enrolments'][$home] ?? null;
        if (! $e || ! $e['class']) {
            return [null, null];
        }

        return [$this->repo->linkedId('grade', $home.':'.$e['grade']), $this->repo->linkedId('class', $e['class'])];
    }

    /** subjects.teacherLecture → subject_teacher (subject, teacher, grade, year) + class_teacher. */
    private function syncTeaching(SnapshotReader $src, SyncReport $report): void
    {
        foreach ($src->subjects as $subId => $sub) {
            $subjectId = $this->repo->linkedId('subject', $subId);
            foreach ($sub['lectures'] as $l) {
                $teacherId = $this->repo->linkedId('user', $l['teacher']);
                $class = $src->classes[$l['class']] ?? null;
                $classId = $this->repo->linkedId('class', $l['class']);
                if (! $subjectId || ! $teacherId || ! $class || ! $classId) {
                    $report->note('teaching links skipped (teacher or class not in the snapshot)');

                    continue;
                }
                $sectionId = $this->repo->linkedId('grade', $class['school'].':'.$class['grade']);
                $yearId = $this->repo->classYearId($classId);
                $a = $this->repo->ensurePivot('subject_teacher', ['subject_id' => $subjectId, 'user_id' => $teacherId, 'section_id' => $sectionId, 'academic_year_id' => $yearId]);
                $b = $this->repo->ensurePivot('class_teacher', ['class_id' => $classId, 'teacher_id' => $teacherId]);
                $report->add($sub['school'], 'teaching_link', $a || $b ? 'created' : 'unchanged');
            }
        }
    }

    private function staffSkipped(SnapshotReader $src, SyncReport $report): void
    {
        foreach ($src->skippedStaffRoles as $sourceId => $titles) {
            if (isset($src->people[$sourceId])) {
                continue; // imported under another role (teacher / parent / admin)
            }
            foreach (array_keys($titles) as $title) {
                $report->note("staff not imported, role «{$title}»");
            }
        }
    }

    /** One title per user: the most senior source role (roles.full_list power) across its schools. */
    private function jobTitleId(SnapshotReader $src, array $p): ?int
    {
        $best = null;
        foreach ($p['staff_roles'] as $roles) {
            foreach (array_keys($roles) as $roleId) {
                if ($best === null || [$src->rolePower[$roleId] ?? 0, -$roleId] > [$src->rolePower[$best] ?? 0, -$best]) {
                    $best = $roleId;
                }
            }
        }
        if ($best === null) {
            return null;
        }
        $slug = SnapshotReader::STAFF_ROLES[$best];

        return $this->repo->jobTitleId($slug, self::NEW_TITLES[$slug] ?? null);
    }

    private function mainRole(array $p): string
    {
        if ($p['graduated_at']) {
            return 'graduate';
        }
        foreach (self::ROLE_ORDER as $role) {
            if (isset($p['roles'][$role])) {
                return $role;
            }
        }

        return 'user';
    }

    private function freeUsername(string $base): string
    {
        $base = mb_substr(preg_replace('/\s+/u', '', $base) ?: 'vc', 0, 180);
        $candidate = $base;
        for ($i = 1; $this->repo->usernameTaken($candidate); $i++) {
            $candidate = $base.'-'.$i;
        }

        return $candidate;
    }

    private function freeEmail(string $username): string
    {
        $local = preg_replace('/[^A-Za-z0-9._-]/', '', $username) ?: 'user';
        $candidate = $local.'@viewclass.local';
        for ($i = 1; $this->repo->emailTaken($candidate); $i++) {
            $candidate = $local.'-'.$i.'@viewclass.local';
        }

        return $candidate;
    }

    private function hash(string $plain): string
    {
        // Dry run never commits: one throw-away hash instead of thousands of bcrypt rounds.
        return $this->dryRun
            ? ($this->dryRunHash ??= Hash::make(Str::random(16)))
            // Cost 10 (CLAUDE.md minimum) keeps thousands of new users fast; never above the
            // configured cost, or the "hashed" cast rejects the value.
            : Hash::make($plain, ['rounds' => min(10, (int) config('hashing.bcrypt.rounds', 12))]);
    }
}
