<?php

namespace App\Modules\ViewClassSync\Support;

use RuntimeException;

/**
 * Reads a my.viewclass.com snapshot and turns it into normalized, de-duplicated
 * records. Pure PHP, no database.
 *
 * Two layouts:
 *  - pull.py: `schools.json`, `<school>/students.json`, … + `questions/<bank>.json`
 *  - full crawl: `<school>/table__<endpoint>.json` (DataTables rows) + `data__<endpoint>.json`
 *    ([ok, payload]); adds the full class list, years, every staff role and the history
 *    tables (read per school by SyncHistoryAction, never held in memory at once).
 *
 * Everything is restricted to the selected schools; with no selection, every
 * school of the account's school picker (selector.json) is used.
 */
final class SnapshotReader
{
    /**
     * Source staff role id => local job title slug. Every one becomes a school-admin
     * (the app's staff model, see AdminController) + admin_school + job title.
     * The last four have no seeded title; the repository creates them (global, by slug).
     */
    public const STAFF_ROLES = [
        4 => 'school_manager', 16 => 'school_manager', // قائد مدرسة, مدير نظام مدرسة
        3 => 'system_assistant', 5 => 'supervisor', 14 => 'vice', 9 => 'activity_lead',
        19 => 'canteen', 6 => 'counselor',
        13 => 'admin_assistant', 23 => 'admissions_officer', 25 => 'coordinator', 7 => 'floor_supervisor',
    ];

    /** قائد مدرسة, مدير نظام مدرسة, وكيل: the only staff roles that get the school-admin role. */
    public const ADMIN_ROLE_IDS = [4, 16, 14];

    public const TEACHER_ROLE_ID = 8;

    public const PARENT_ROLE_ID = 11;

    /**
     * Full-crawl layout: old file name => candidates, first found wins.
     * The `#graduated` / `#all` variants are supersets of the plain ones.
     */
    private const LAYOUT = [
        'students.json' => ['table__student.getAll#graduated.json', 'table__student.getAll.json'],
        'teachers.json' => ['table__users.teacher_datatable#all.json', 'table__users.teacher_datatable.json'],
        'users.json' => ['table__users.users_list#all.json', 'table__users.users_list.json'],
        'parents.json' => ['table__users.parent_datatable.json'],
        'subjects.json' => ['table__materials.schoolsMaterials.json'],
        'books.json' => ['table__books.index.json'],
    ];

    /** @var array<int, array<string, mixed>> source school id => schools.all row */
    public array $schools = [];

    /** @var array{id:int,title:string}|null */
    public ?array $company = null;

    public ?string $seasonTitle = null;

    /** @var array<int, array<string, array{name:string,source_ids:list<int>}>> school id => grade name => grade */
    public array $grades = [];

    /** @var array<int, array{id:int,school:int,grade:string,name:string,capacity?:int,active?:bool}> source class id => class */
    public array $classes = [];

    /** @var array<int, array<string, mixed>> source subject id => subject */
    public array $subjects = [];

    /** @var array<int, array<string, mixed>> source user id => merged person */
    public array $people = [];

    /** @var array<int, array<string, mixed>> source book id => book */
    public array $books = [];

    /** @var array<int, array{bank:array<string,mixed>,schools:list<int>,questions:list<array<string,mixed>>}> */
    public array $banks = [];

    /** @var array<string, int> counters of rows not imported, by reason */
    public array $skipped = [];

    /** @var array<int, array<string, int>> school id => source totals for the report */
    public array $sourceCounts = [];

    /** @var array<int, array<string, true>> staff not imported: source user id => role titles */
    public array $skippedStaffRoles = [];

    /** @var array<int, array{id:int,school:int,title:string,current:bool,seasons:list<array{id:int,title:string,sort:int,current:bool}>}> source year id => year */
    public array $years = [];

    /** @var array<int, int> source role id => power (roles.full_list; higher = more senior) */
    public array $rolePower = [];

    /** Full-crawl layout (table__/data__ files) — the only one with history. */
    public bool $fullLayout = false;

    private string $dir;

    /** @var array<int, array{0:int,1:array<string,mixed>}> graduated rows: source user id => [school, row] */
    private array $graduateRows = [];

    /**
     * @param  list<int>  $schoolIds  empty = all schools of the picker
     * @param  list<int>  $bankIds  empty = all banks
     */
    public function __construct(string $dir, array $schoolIds = [], array $bankIds = [])
    {
        $this->dir = rtrim($dir, '/');
        $this->fullLayout = ! is_file($this->dir.'/schools.json') && (bool) glob($this->dir.'/*/table__schools.all.json');
        if (! is_file($this->dir.'/selector.json') || (! $this->fullLayout && ! is_file($this->dir.'/schools.json'))) {
            throw new RuntimeException('Not a snapshot directory (selector.json / schools.json missing).');
        }

        $this->readSchools($schoolIds);
        foreach (array_keys($this->schools) as $sid) {
            $this->readSchool($sid);
        }
        $this->readGraduates();
        $this->readBanks($bankIds);
        ksort($this->people);
    }

    /**
     * Role permission matrices (`roles/<source school id>.json`, the raw
     * GET /api/request/schools.permissions answer) of the selected schools.
     *
     * @return array<int, array<int, list<array{0:string,1:string}>>> school id => source role id => granted [group, action]
     */
    public function roleMatrices(): array
    {
        $out = [];
        foreach (array_keys($this->schools) as $sid) {
            $file = "{$this->dir}/roles/{$sid}.json";
            if (! is_file($file)) {
                continue;
            }
            foreach (json_decode((string) file_get_contents($file), true)[1] ?? [] as $role) {
                $granted = [];
                foreach ($role['permissions_group'] ?? [] as $g) {
                    foreach ($g['permissions'] ?? [] as $p) {
                        if ((int) ($p['permition_id_value'] ?? 0) === 1) {
                            $granted[] = [(string) $g['group_key'], trim((string) $p['permition'])];
                        }
                    }
                }
                $out[$sid][(int) $role['role_id']] = $granted;
            }
        }

        return $out;
    }

    /** DataTables rows of one school's endpoint (full layout), [] when absent. */
    public function table(int $sid, string $endpoint): array
    {
        return $this->json("{$sid}/table__{$endpoint}.json");
    }

    /** Payload of a `data__` file (stored as [ok, payload]), null when absent. */
    public function data(int $sid, string $endpoint): mixed
    {
        return $this->json("{$sid}/data__{$endpoint}.json")[1] ?? null;
    }

    private function json(string $path): array
    {
        $file = $this->dir.'/'.$path;
        if (! is_file($file) && $this->fullLayout) {
            if ($path === 'schools.json') {
                $file = (string) (glob($this->dir.'/*/table__schools.all.json')[0] ?? ''); // same table in every school dir
            } elseif (preg_match('#^(\d+)/(.+)$#', $path, $m) && isset(self::LAYOUT[$m[2]])) {
                foreach (self::LAYOUT[$m[2]] as $candidate) {
                    if (is_file($file = "{$this->dir}/{$m[1]}/{$candidate}")) {
                        break;
                    }
                }
            }
        }
        if (! is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (! is_array($data)) {
            throw new RuntimeException("Invalid JSON: {$path}");
        }

        return $data;
    }

    private function readSchools(array $only): void
    {
        $selector = $this->json('selector.json');
        $all = collect($this->json('schools.json'))->keyBy('id');
        $picker = collect($selector['schools'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();

        foreach ($picker as $id) {
            if (($only && ! in_array($id, $only, true)) || ! $all->has($id)) {
                continue;
            }
            $this->schools[$id] = $all[$id];
        }

        $group = $selector['schools_groups'][0] ?? null;
        if ($group) {
            $this->company = ['id' => (int) $group['id'], 'title' => trim((string) $group['title'])];
        }
        foreach ($selector['seasons'] ?? [] as $season) {
            if ((int) $season['id'] === (int) ($selector['season_id'] ?? 0)) {
                $this->seasonTitle = trim((string) $season['title']);
            }
        }
    }

    private function readSchool(int $sid): void
    {
        $students = $this->json("{$sid}/students.json");
        $subjects = $this->json("{$sid}/subjects.json");
        $this->sourceCounts[$sid] = [
            'students_count' => (int) ($this->schools[$sid]['students_count'] ?? 0),
            'student_rows' => count($students),
        ];

        foreach ($students as $s) {
            if ($s['graduated'] !== null) {
                // Decided after every school is read: a graduate here may be active elsewhere.
                $this->graduateRows[(int) $s['id']] ??= [$sid, $s];

                continue;
            }
            if (! empty($s['grade_id'])) {
                $this->addGrade($sid, (string) $s['grade'], (int) $s['grade_id']);
                $this->classes[(int) $s['class_id']] ??= [
                    'id' => (int) $s['class_id'], 'school' => $sid,
                    'grade' => trim((string) $s['grade']), 'name' => trim((string) $s['class']) ?: (string) $s['class_id'],
                ];
            }
            $this->addStudent($sid, $s);
        }

        // Full grade/class list, empty classes included (full layout only).
        foreach ($this->data($sid, 'schools.getClasses')['data'] ?? [] as $c) {
            $grade = trim((string) ($c['school_grade_id'] ?? '')); // the grade *name*, despite the key
            if ($grade === '') {
                $this->skip('classes without a grade name');

                continue;
            }
            $this->addGrade($sid, $grade, (int) $c['grade_id']);
            $this->classes[(int) $c['id']] ??= [
                'id' => (int) $c['id'], 'school' => $sid, 'grade' => $grade,
                'name' => trim((string) $c['title']) ?: (string) $c['id'],
            ];
            $this->classes[(int) $c['id']]['capacity'] = (int) ($c['capacity'] ?? 0);
            $this->classes[(int) $c['id']]['active'] = ($c['is_active'] ?? 'yes') === 'yes';
        }

        foreach ($this->data($sid, 'years.getList')['years'] ?? [] as $y) {
            $seasons = array_map(fn ($se) => [
                'id' => (int) $se['id'], 'title' => trim((string) $se['title']),
                'sort' => (int) ($se['sort_order'] ?? 0), 'current' => ($se['is_current'] ?? 'no') === 'yes',
            ], $y['seasons'] ?? []);
            $this->years[(int) $y['id']] = [
                'id' => (int) $y['id'], 'school' => $sid, 'title' => trim((string) $y['title']), 'seasons' => $seasons,
                'current' => in_array(true, array_column($seasons, 'current'), true),
            ];
        }
        foreach ((array) $this->data($sid, 'roles.full_list') as $r) {
            $this->rolePower[(int) $r['id']] = (int) ($r['power'] ?? 0);
        }

        foreach ($subjects as $sub) {
            $grade = trim((string) $sub['grade']);
            if ($grade !== '') {
                $this->addGrade($sid, $grade, null);
            }
            $this->subjects[(int) $sub['id']] = [
                'id' => (int) $sub['id'], 'school' => $sid, 'grade' => $grade,
                'title' => trim((string) $sub['title']), 'title_en' => trim((string) ($sub['title_en'] ?? '')) ?: null,
                'order' => (int) ($sub['order'] ?? 0),
                'lectures' => array_map(fn ($l) => ['class' => (int) $l['class_id'], 'teacher' => (int) $l['user_id']], $sub['teacherLecture'] ?? []),
            ];
        }

        foreach ($this->json("{$sid}/teachers.json") as $t) {
            $p = &$this->person((int) $t['id'], 'teacher', $this->personAttrs($t));
            $p['teacher_schools'][$sid] = true;
            $p['specialization'] ??= $this->str($t['teacher']['speciality'] ?? null);
            $p['employee_id'] ??= $this->str($t['teacher']['job_number'] ?? null);
            unset($p);
        }

        foreach ($this->json("{$sid}/users.json") as $u) {
            $staff = []; // school => [source role id => true]
            $teaches = [];
            foreach ($u['roles'] ?? [] as $r) {
                $roleId = (int) $r['role_id'];
                $school = (int) $r['school_id'];
                if (! isset($this->schools[$school])) {
                    continue;
                }
                if (isset(self::STAFF_ROLES[$roleId])) {
                    $staff[$school][$roleId] = true;
                } elseif ($roleId === self::TEACHER_ROLE_ID) {
                    $teaches[$school] = true;
                } elseif ($roleId !== self::PARENT_ROLE_ID) { // parents come from the parents list
                    $this->skippedStaffRoles[(int) $u['id']][(string) $r['role_title']] = true;
                }
            }
            $attrs = ['name' => $this->str($u['name']), 'username' => $this->str($u['username'])];
            if ($teaches) {
                $p = &$this->person((int) $u['id'], 'teacher', $attrs);
                $p['teacher_schools'] += $teaches;
                unset($p);
            }
            if ($staff) {
                // Only manager/leader/vice become school-admins; other staff get a job title and no role.
                $adminSchools = array_filter($staff, fn ($roles) => array_intersect_key($roles, array_flip(self::ADMIN_ROLE_IDS)));
                $p = &$this->person((int) $u['id'], $adminSchools ? 'school-admin' : 'staff', $attrs);
                $p['admin_schools'] += array_fill_keys(array_keys($adminSchools), true);
                $p['staff_schools'] += array_fill_keys(array_keys($staff), true);
                foreach ($staff as $school => $roles) {
                    $p['staff_roles'][$school] = ($p['staff_roles'][$school] ?? []) + $roles;
                }
                unset($p);
            }
        }

        foreach ($this->json("{$sid}/parents.json") as $pa) {
            $isMother = collect($pa['childs'] ?? [])->contains('relation', 'mother');
            $p = &$this->person((int) $pa['id'], 'parent', $this->personAttrs($pa) + ['gender' => $isMother ? 'female' : 'male']);
            $p['parent_schools'][$sid] = true;
            foreach ($pa['childs'] ?? [] as $c) {
                $p['children'][(int) $c['id']] ??= $c['relation'] === 'mother' ? 'mother' : 'father';
            }
            unset($p);
        }

        foreach ($this->json("{$sid}/books.json") as $b) {
            $this->books[(int) $b['id']] = [
                'id' => (int) $b['id'], 'school' => $sid, 'subject' => (int) $b['subject_id'],
                'grade' => trim((string) ($b['school_grade'] ?? '')),
                'title' => trim((string) $b['title']), 'description' => $this->str($b['description'] ?? null),
                'url' => $this->str($b['book'] ?? null),
            ];
        }
    }

    /**
     * Graduated students → users with the student role, flagged graduated, no class.
     * Someone graduated in one school but active in another stays an active student.
     */
    private function readGraduates(): void
    {
        foreach ($this->graduateRows as $id => [$sid, $s]) {
            if (isset($this->people[$id]['enrolments']) && $this->people[$id]['enrolments']) {
                $this->skip('graduated rows of students active in another school');

                continue;
            }
            $s['grade_id'] = $s['class_id'] = null;
            $this->addStudent($sid, $s);
            $at = $this->str($s['graduated']['created_at'] ?? null);
            $this->people[$id]['graduated_at'] = $at ? substr(str_replace('T', ' ', $at), 0, 19) : '2000-01-01 00:00:00';
        }
        $this->graduateRows = [];
    }

    private function addGrade(int $sid, string $name, ?int $sourceId): void
    {
        $name = trim($name);
        $this->grades[$sid][$name] ??= ['name' => $name, 'source_ids' => []];
        if ($sourceId && ! in_array($sourceId, $this->grades[$sid][$name]['source_ids'], true)) {
            $this->grades[$sid][$name]['source_ids'][] = $sourceId;
        }
    }

    private function addStudent(int $sid, array $s): void
    {
        $attrs = $this->personAttrs($s) + [
            'gender' => in_array($s['gender'] ?? null, ['male', 'female'], true) ? $s['gender'] : null,
            'birth_date' => $this->date($s['birthdate'] ?? null),
            'profile' => array_filter([
                'first_name' => $this->str($s['first_name'] ?? null),
                'father_name' => $this->str($s['father_name'] ?? null),
                'grandfather_name' => $this->str($s['grand_father_name'] ?? null),
                'last_name' => $this->str($s['last_name'] ?? null),
                'academic_id' => $this->str($s['academic_id'] ?? null),
                'fingerprint_id' => $this->str($s['fingerprint_id'] ?? null),
                'passport_number' => $this->str($s['passport_number'] ?? null),
                'previous_school' => $this->str($s['old_school'] ?? null),
                'admission_year' => preg_match('/(19|20)\d{2}/', (string) ($s['acceptance_year'] ?? ''), $m) ? (int) $m[0] : null,
                'father_national_id' => $this->str($s['father_identity_number'] ?? null),
                'mother_national_id' => $this->str($s['mother_identity_number'] ?? null),
            ], fn ($v) => $v !== null),
        ];
        $p = &$this->person((int) $s['id'], 'student', $attrs);
        $p['enrolments'][$sid] = ['grade' => empty($s['grade_id']) ? null : trim((string) $s['grade']), 'class' => empty($s['class_id']) ? null : (int) $s['class_id']];
        unset($p);

        foreach (['father', 'mother'] as $rel) {
            $pid = (int) ($s["{$rel}_id"] ?? 0);
            if (! $pid) {
                continue;
            }
            // Built from the child's row; parents.json (read later) fills real attributes.
            $parent = &$this->person($pid, 'parent', [
                'username' => $this->str($s["{$rel}_user_name"] ?? null),
                'national_id' => $this->str($s["{$rel}_identity_number"] ?? null),
                'phone' => $this->str($s["{$rel}_mobile_number"] ?? null),
                'name' => $rel === 'father'
                    ? $this->join([$s['father_name'] ?? null, $s['grand_father_name'] ?? null, $s['last_name'] ?? null])
                    : null,
                'gender' => $rel === 'father' ? 'male' : 'female',
            ], weak: true);
            $parent['parent_schools'][$sid] = true;
            $parent['children'][(int) $s['id']] = $rel;
            unset($parent);
        }
    }

    /**
     * Get-or-create the merged record of one source user and add a role.
     * Attributes already set win, except over "weak" ones derived from a child's row.
     */
    private function &person(int $id, string $role, array $attrs, bool $weak = false): array
    {
        $this->people[$id] ??= [
            'id' => $id, 'roles' => [], 'weak' => true,
            'teacher_schools' => [], 'admin_schools' => [], 'staff_schools' => [], 'parent_schools' => [],
            'enrolments' => [], 'children' => [], 'profile' => [], 'staff_roles' => [], 'graduated_at' => null,
            'name' => null, 'name_en' => null, 'first_name' => null, 'father_name' => null,
            'grandfather_name' => null, 'family_name' => null, 'national_id' => null, 'username' => null,
            'email' => null, 'phone' => null, 'gender' => null, 'birth_date' => null,
            'specialization' => null, 'employee_id' => null,
        ];
        $p = &$this->people[$id];
        $p['roles'][$role] = true;

        $override = $p['weak'] && ! $weak;
        // Every person column is varchar(255); the source has free-text fields far longer.
        $cut = fn ($v) => is_string($v) ? mb_substr($v, 0, 255) : $v;
        foreach ($attrs as $k => $v) {
            $v = is_array($v) ? array_map($cut, $v) : $cut($v);
            if ($v !== null && $v !== [] && ($override || $p[$k] === null || $p[$k] === [])) {
                $p[$k] = $v;
            }
        }
        if (! $weak) {
            $p['weak'] = false;
        }

        return $p;
    }

    private function personAttrs(array $r): array
    {
        $email = $this->str($r['email'] ?? null);

        return [
            'name' => $this->str($r['name'] ?? null)
                ?? $this->join([$r['first_name'] ?? null, $r['father_name'] ?? null, $r['grand_father_name'] ?? null, $r['last_name'] ?? null]),
            'name_en' => $this->str($r['en_name'] ?? null),
            'first_name' => $this->str($r['first_name'] ?? null),
            'father_name' => $this->str($r['father_name'] ?? null),
            'grandfather_name' => $this->str($r['grand_father_name'] ?? null),
            'family_name' => $this->str($r['last_name'] ?? null),
            'national_id' => $this->str($r['identity_number'] ?? null),
            'username' => $this->str($r['username'] ?? null),
            'email' => $email && filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_strtolower($email) : null,
            'phone' => $this->str($r['mobile_number'] ?? null),
        ];
    }

    private function readBanks(array $only): void
    {
        // ponytail: the full crawl lists banks but has no questions; banks come from a pull.py snapshot only.
        if ($this->fullLayout) {
            return;
        }
        foreach (array_keys($this->schools) as $sid) {
            foreach ($this->json("{$sid}/question_banks.json") as $b) {
                $id = (int) $b['id'];
                if ($only && ! in_array($id, $only, true)) {
                    continue;
                }
                $this->banks[$id] ??= ['bank' => $b, 'schools' => [], 'questions' => []];
                $this->banks[$id]['schools'][] = $sid;
            }
        }
        foreach ($this->banks as $id => &$bank) {
            $bank['questions'] = $this->json("questions/{$id}.json");
        }
        unset($bank);
        ksort($this->banks);
    }

    /** Lowest source school a person belongs to, by role priority. */
    public static function homeSchool(array $p): ?int
    {
        foreach (['enrolments', 'teacher_schools', 'admin_schools', 'staff_schools', 'parent_schools'] as $key) {
            if ($p[$key]) {
                return min(array_keys($p[$key]));
            }
        }

        return null;
    }

    private function skip(string $reason): void
    {
        $this->skipped[$reason] = ($this->skipped[$reason] ?? 0) + 1;
    }

    private function str(mixed $v): ?string
    {
        $v = is_scalar($v) ? trim((string) $v) : '';

        return $v === '' ? null : $v;
    }

    private function join(array $parts): ?string
    {
        return $this->str(implode(' ', array_filter(array_map(fn ($p) => $this->str($p), $parts))));
    }

    private function date(mixed $v): ?string
    {
        $v = $this->str($v);

        return $v && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }
}
