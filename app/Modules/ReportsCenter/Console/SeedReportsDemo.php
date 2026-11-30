<?php

namespace App\Modules\ReportsCenter\Console;

use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class SeedReportsDemo extends Command
{
    protected $signature = 'vc:reports-demo {--remove : Remove the inventoried demo school} {--force : Allow production use}';

    protected $description = 'Seed one removable demo school for Reports Center';

    private const SUFFIX = ' (تجريبي)';

    private const SCHOOL = 'مدرسة رواني النموذجية'.self::SUFFIX;

    // Reverse this order to remove children before parents.
    private const TABLES = [
        'schools', 'academic_years', 'academic_terms', 'sections', 'classes', 'users', 'role_user',
        'class_student', 'student_profiles', 'parent_student', 'subjects', 'subject_teacher',
        'schedules', 'schedule_periods', 'attendances', 'teacher_attendances', 'qr_scans', 'activity_logs',
        'behavior_groups', 'behaviors', 'behavior_actions', 'behavior_records', 'point_transactions',
        'exams', 'exam_questions', 'student_exams', 'assignments', 'assignment_submissions', 'subject_contents',
        'virtual_classes', 'virtual_class_attendees', 'discussion_rooms', 'discussion_topics', 'discussion_comments',
        'weekly_plans', 'evaluation_forms', 'evaluations',
    ];

    private array $rows = [];

    private CarbonImmutable $now;

    private CarbonImmutable $from;

    public function handle(): int
    {
        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('Production requires --force.');

            return self::FAILURE;
        }

        File::ensureDirectoryExists(storage_path('app'));
        $path = storage_path('app/reports-demo.json');
        $lock = fopen($path.'.lock', 'c');
        if (! $lock) {
            $this->error('Could not open the Reports Center demo lock.');

            return self::FAILURE;
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another Reports Center demo operation is running.');
            }

            $database = DB::connection()->getDatabaseName();
            $previous = $this->inventory($path, $database);
            if ($this->option('remove')) {
                if ($previous !== null) {
                    DB::transaction(fn () => $this->removeRows($previous));
                    if (! File::delete($path)) {
                        throw new RuntimeException('Could not remove the demo inventory file.');
                    }
                }
                $this->info($previous === null ? 'No demo inventory found.' : 'Reports Center demo data removed.');

                return self::SUCCESS;
            }

            $this->rows = [];
            $this->now = CarbonImmutable::now();
            $this->from = $this->now->startOfWeek(CarbonInterface::SUNDAY)->subWeeks(3);
            $code = 'reports-demo-'.Str::lower(Str::random(12));
            $inventory = DB::transaction(function () use ($database, $code, $previous, $path) {
                if ($previous !== null) {
                    $this->removeRows($previous);
                }

                $this->seedSchool($code);
                $inventory = [
                    'database' => $database,
                    'school_id' => $this->rows['schools'][0],
                    'school_code' => $code,
                    'from' => $this->from->toDateString(),
                    'to' => $this->now->toDateString(),
                    'rows' => $this->rows,
                ];
                // Keep the prior inventory available if the process stops before the DB commit.
                $this->writeInventory($path, $inventory + ['previous' => $previous]);

                return $inventory;
            });
            $this->writeInventory($path, $inventory);

            $this->info('School '.$inventory['school_id'].' '.self::SCHOOL);
            $this->line('School admin username: '.$this->username('school-admin', 1));
            $counts = array_map(fn ($table) => [$table, count($this->rows[$table])], array_keys($this->rows));
            $this->table(['Table', 'Rows'], $counts);

            return self::SUCCESS;
        } catch (QueryException $error) {
            $this->error($error->getPrevious()?->getMessage() ?? 'Could not write Reports Center demo data.');

            return self::FAILURE;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            fclose($lock);
        }
    }

    private function writeInventory(string $path, array $inventory): void
    {
        File::replace($path, json_encode($inventory, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n", 0600);
    }

    private function inventory(string $path, string $database): ?array
    {
        if (! File::exists($path)) {
            return null;
        }

        $inventory = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($inventory)) {
            throw new RuntimeException('Invalid Reports Center demo inventory.');
        }

        $prior = $inventory['previous'] ?? null;
        foreach (array_filter([$inventory, $prior], fn ($value) => $value !== null) as $candidate) {
            if (! is_array($candidate) || ($candidate['database'] ?? null) !== $database
                || ! is_int($candidate['school_id'] ?? null) || $candidate['school_id'] < 1
                || ! is_string($candidate['school_code'] ?? null) || ! str_starts_with($candidate['school_code'], 'reports-demo-')
                || ($candidate['rows']['schools'] ?? null) !== [$candidate['school_id']]
                || array_diff(array_keys($candidate['rows']), self::TABLES)) {
                throw new RuntimeException('Invalid Reports Center inventory for this database.');
            }
            foreach ($candidate['rows'] as $ids) {
                if (! is_array($ids) || ! array_is_list($ids) || array_filter($ids, fn ($id) => ! is_int($id) || $id < 1)) {
                    throw new RuntimeException('Invalid row IDs in the Reports Center demo inventory.');
                }
            }
        }

        if ($prior !== null && ! DB::table('schools')->where('id', $inventory['school_id'])->exists()) {
            return $prior;
        }
        unset($inventory['previous']);

        return $inventory;
    }

    private function removeRows(array $inventory): void
    {
        $schoolId = $inventory['school_id'];
        $school = DB::table('schools')->where('id', $schoolId)->lockForUpdate()->first(['name', 'code']);
        if ($school && ($school->code !== $inventory['school_code'] || ! str_ends_with($school->name, self::SUFFIX))) {
            throw new RuntimeException('The inventoried school no longer matches the demo school.');
        }
        $users = DB::table('users')->whereIntegerInRaw('id', $inventory['rows']['users'] ?? [])
            ->lockForUpdate()->get(['school_id', 'email']);
        foreach ($users as $user) {
            if ((int) $user->school_id !== $schoolId || ! str_ends_with($user->email, '@demo.invalid')) {
                throw new RuntimeException('An inventoried user no longer matches the demo school or email domain.');
            }
        }

        // InnoDB can mutate other rows on delete, including SET NULL references.
        $references = DB::table('information_schema.KEY_COLUMN_USAGE as keys')
            ->join('information_schema.REFERENTIAL_CONSTRAINTS as rules', function ($join) {
                $join->on('rules.CONSTRAINT_SCHEMA', '=', 'keys.CONSTRAINT_SCHEMA')
                    ->on('rules.TABLE_NAME', '=', 'keys.TABLE_NAME')
                    ->on('rules.CONSTRAINT_NAME', '=', 'keys.CONSTRAINT_NAME');
            })
            ->where('keys.REFERENCED_TABLE_SCHEMA', $inventory['database'])
            ->whereIn('keys.REFERENCED_TABLE_NAME', array_keys($inventory['rows']))
            ->whereIn('rules.DELETE_RULE', ['CASCADE', 'SET NULL', 'SET DEFAULT'])
            ->get([
                'keys.REFERENCED_TABLE_NAME as parent_table', 'keys.REFERENCED_COLUMN_NAME as parent_column',
                'keys.TABLE_SCHEMA as child_schema', 'keys.TABLE_NAME as child_table', 'keys.COLUMN_NAME as child_column',
            ])->groupBy('parent_table');

        foreach (array_reverse(self::TABLES) as $table) {
            $ids = $inventory['rows'][$table] ?? [];
            if ($ids === []) {
                continue;
            }
            // Lock parent IDs before checking references so new FK rows cannot race the delete.
            $target = DB::table($table)->whereIntegerInRaw('id', $ids);
            $existing = (clone $target)->lockForUpdate()->pluck('id')->all();
            if ($existing === []) {
                continue;
            }
            if ($school === null) {
                throw new RuntimeException('The demo school is missing and its inventory still points to existing rows.');
            }
            foreach ($references->get($table, []) as $reference) {
                $child = DB::table($reference->child_schema.'.'.$reference->child_table)
                    ->whereIn($reference->child_column, DB::table($table)
                        ->whereIntegerInRaw('id', $existing)->select($reference->parent_column));
                if ($child->lockForUpdate()->first([$reference->child_column])) {
                    throw new RuntimeException("Removal would affect rows outside the demo inventory in {$reference->child_table}.");
                }
            }
            $target->delete();
        }
    }

    private function seedSchool(string $code): void
    {
        $roles = DB::table('roles')->whereIn('slug', ['school-admin', 'teacher', 'student', 'parent'])->pluck('id', 'slug');
        if ($roles->count() !== 4) {
            throw new RuntimeException('The school-admin, teacher, student and parent roles are required.');
        }

        $school = $this->insert('schools', ['name' => self::SCHOOL, 'name_ar' => self::SCHOOL, 'code' => $code]);
        $calendar = ['start_date' => $this->from->toDateString(), 'end_date' => $this->from->addMonths(4)->toDateString(), 'is_current' => true];
        $year = $this->insert('academic_years', ['school_id' => $school, 'name' => 'العام الدراسي'.self::SUFFIX] + $calendar);
        $this->insert('academic_terms', ['academic_year_id' => $year, 'name' => 'الفصل الدراسي الأول'.self::SUFFIX] + $calendar);
        $section = $this->insert('sections', [
            'school_id' => $school, 'name' => 'الصف الأول'.self::SUFFIX, 'grade_number' => 1,
        ]);
        $admin = $this->person('school-admin', 1, 51, 'مدير المدرسة', $school, $roles['school-admin']);
        $classes = [];
        $parents = ['عادل منصور', 'مريم خليل'];
        $teacherNames = ['نهى سامي', 'أحمد عادل', 'ريم خالد', 'يوسف حسن'];
        $studentNames = [
            'ليان أحمد', 'محمد علي', 'سارة حسن', 'عمر خالد', 'جنى إبراهيم', 'آدم محمود',
            'نور سامي', 'مالك أشرف', 'ريم يوسف', 'كريم جمال', 'آية ياسر', 'زياد طارق',
            'مها عادل', 'حسن عماد', 'ملك مصطفى', 'ياسين وليد', 'هنا شريف', 'مروان ناصر',
            'بسمة رامي', 'علي هاني', 'نادين كريم', 'طارق ماهر', 'دانا فؤاد', 'سليم أمين',
        ];
        $subjects = [];
        foreach (['اللغة العربية', 'الرياضيات'] as $name) {
            $subjects[] = $this->insert('subjects', ['school_id' => $school, 'name' => $name.self::SUFFIX, 'grade_levels' => '[1]']);
        }
        foreach (['أ', 'ب'] as $index => $letter) {
            $class = $this->insert('classes', [
                'section_id' => $section, 'academic_year_id' => $year, 'name' => "الصف الأول/$letter".self::SUFFIX,
                'number' => $index + 1, 'grade_level' => 1,
            ]);
            $schedule = $this->insert('schedules', ['class_id' => $class, 'academic_year_id' => $year]);
            $parent = $this->person('parent', $index + 1, $index + 41, $parents[$index], $school, $roles['parent'], [
                'gender' => $index === 0 ? 'male' : 'female',
            ]);
            $students = [];
            for ($offset = 0; $offset < 12; $offset++) {
                $number = $index * 12 + $offset + 1;
                $student = $this->person('student', $number, $number, $studentNames[$number - 1], $school, $roles['student'], [
                    'class_room_id' => $class, 'section_id' => $section, 'gender' => $offset % 2 === 0 ? 'female' : 'male',
                ]);
                $students[] = $student;
                $this->insert('class_student', ['class_id' => $class, 'student_id' => $student['id']]);
                $this->insert('student_profiles', ['user_id' => $student['id'], 'academic_id' => 'DEMO-'.sprintf('%03d', $number)]);
                if ($offset < 2) {
                    $this->insert('parent_student', ['student_id' => $student['id'], 'parent_id' => $parent['id'], 'is_primary' => true]);
                }
            }

            $lessons = [];
            foreach ($subjects as $offset => $subject) {
                $number = $index * 2 + $offset + 1;
                $teacher = $this->person('teacher', $number, $number + 30, $teacherNames[$number - 1], $school, $roles['teacher'], [
                    'gender' => $offset === 0 ? 'female' : 'male',
                    'employee_id' => 'DEMO-'.sprintf('%03d', $number),
                ]);
                $this->insert('subject_teacher', [
                    'subject_id' => $subject, 'user_id' => $teacher['id'], 'section_id' => $section, 'academic_year_id' => $year,
                ]);
                $lessons[] = ['teacher' => $teacher, 'subject' => $subject, 'periods' => [$offset + 1, $offset + 3]];
                foreach (range(0, 4) as $weekday) {
                    foreach ([$offset + 1, $offset + 3] as $period) {
                        $this->insert('schedule_periods', [
                            'schedule_id' => $schedule, 'teacher_id' => $teacher['id'], 'subject_id' => $subject,
                            'day_of_week' => $weekday, 'period_number' => $period,
                        ]);
                    }
                }
            }
            $classes[$class] = ['students' => $students, 'lessons' => $lessons];
        }

        $behaviors = $this->behaviorCatalog($school, $admin['id']);
        $form = $this->insert('evaluation_forms', [
            'school_id' => $school, 'created_by' => $admin['id'], 'title' => 'متابعة الأداء التعليمي'.self::SUFFIX,
            'status' => 'published', 'published_at' => $this->from,
        ]);
        foreach ($classes as $class => ['students' => $students, 'lessons' => $lessons]) {
            $this->attendance($school, $year, $class, $admin['id'], $students, $lessons);
            foreach ($students as $student) {
                $this->participation($school, $student, 'student', $lessons[0]['teacher']['id'], $behaviors['student']);
            }
            foreach ($lessons as ['teacher' => $teacher, 'subject' => $subject]) {
                $this->participation($school, $teacher, 'teacher', $admin['id'], $behaviors['teacher']);
                $this->teaching($school, $year, $class, $subject, $teacher, $students);
                foreach ([0, 3] as $week) {
                    $day = $this->from->addWeeks($week);
                    $score = 78 + $this->draw($teacher['fixture'], $day, 'evaluation') % 21;
                    $this->insert('evaluations', [
                        'school_id' => $school, 'form_id' => $form, 'evaluator_id' => $admin['id'],
                        'subject_type' => 'user', 'subject_id' => $teacher['id'], 'status' => 'completed',
                        'total_score' => $score, 'max_score' => 100, 'percentage' => $score,
                        'grade_label' => ($score >= 90 ? 'ممتاز' : 'جيد جدًا').self::SUFFIX,
                        'submitted_at' => $this->at($day, 13),
                    ], $this->at($day, 13));
                }
            }
        }
    }

    private function person(string $role, int $number, int $fixture, string $name, int $school, int $roleId, array $fields = []): array
    {
        $name .= self::SUFFIX;
        $logins = in_array($role, ['student', 'teacher'], true) ? $this->loginTimes($fixture) : [];
        $id = $this->insert('users', $fields + [
            'school_id' => $school, 'name' => $name,
            'email' => "demo-$role-$number@demo.invalid", 'username' => $this->username($role, $number),
            'national_id' => (string) (9990000000 + $fixture),
            'phone' => sprintf('000000%04d', $fixture), 'password' => Hash::make(Str::random(40)),
            'last_login_at' => end($logins) ?: null,
        ]);
        $this->insert('role_user', ['user_id' => $id, 'role_id' => $roleId]);

        return ['id' => $id, 'fixture' => $fixture, 'name' => $name, 'logins' => $logins];
    }

    private function username(string $role, int $number): string
    {
        return 'demo_'.str_replace('-', '_', $role).'_'.$number;
    }

    private function insert(string $table, array $values, ?CarbonImmutable $at = null): int
    {
        $at ??= $this->from;
        $values += ['created_at' => $at];
        if ($table !== 'point_transactions') {
            $values += ['updated_at' => $at];
        }
        $id = (int) DB::table($table)->insertGetId($values);
        $this->rows[$table][] = $id;

        return $id;
    }

    private function schoolDays(): iterable
    {
        for ($day = $this->from; $day->lte($this->now); $day = $day->addDay()) {
            if ($day->dayOfWeek <= CarbonInterface::THURSDAY) {
                yield $day;
            }
        }
    }

    private function at(CarbonImmutable $day, int $hour, int $minute = 0): CarbonImmutable
    {
        return $day->setTime($hour, $minute)->min($this->now);
    }

    private function draw(int $fixture, CarbonImmutable $day, string $metric): int
    {
        // The fixture number stays stable when a reseed allocates new database IDs.
        return hexdec(substr(hash('sha256', $fixture.'/'.$day->toDateString().'/'.$metric), 0, 6)) % 100;
    }

    private function attendance(int $school, int $year, int $class, int $admin, array $students, array $lessons): void
    {
        $placement = ['class_id' => $class, 'academic_year_id' => $year];
        foreach ($this->schoolDays() as $day) {
            $date = ['date' => $day->toDateString()];
            $dayStatuses = [];
            foreach ($students as $student) {
                $status = $dayStatuses[$student['id']] = $this->attendanceStatus($this->draw($student['fixture'], $day, 'day'));
                $at = $this->at($day, 7, $status === 'late' ? 48 : 24);
                $this->studentAttendance($placement + $date + [
                    'student_id' => $student['id'], 'teacher_id' => $lessons[0]['teacher']['id'],
                    'arrival_time' => in_array($status, ['present', 'late'], true) ? $at->toTimeString() : null,
                ], $status, $student['fixture'], $at);
                if (in_array($status, ['present', 'late'], true) && $this->draw($student['fixture'], $day, 'scan') < 65) {
                    foreach ([$at, $this->at($day, 13, 25)] as $scan) {
                        $this->insert('qr_scans', [
                            'school_id' => $school, 'student_id' => $student['id'], 'scan_date' => $date['date'],
                            'scanned_at' => $scan, 'channel' => 'camera', 'result_status' => $status,
                        ], $scan);
                    }
                }
            }
            foreach ($lessons as ['teacher' => $teacher, 'subject' => $subject, 'periods' => $periods]) {
                $owner = ['teacher_id' => $teacher['id']];
                $dayStatus = $this->attendanceStatus($this->draw($teacher['fixture'], $day, 'teacher-day'));
                $this->insert('teacher_attendances', $owner + $date + [
                    'school_id' => $school, 'academic_year_id' => $year, 'recorded_by' => $admin,
                    'status' => $dayStatus, 'notes' => 'سجل الدوام'.self::SUFFIX,
                ], $this->at($day, 8));
                foreach ($periods as $period) {
                    $slot = $placement + $date + $owner + ['period' => $period, 'subject_id' => $subject];
                    $at = $this->at($day, 7 + $period, 15);
                    $status = in_array($dayStatus, ['absent', 'excused'], true) ? $dayStatus
                        : $this->attendanceStatus($this->draw($teacher['fixture'], $day, "teacher-$period"));
                    $this->insert('teacher_attendances', $slot + [
                        'school_id' => $school, 'recorded_by' => $admin, 'status' => $status,
                    ], $at);
                    if (in_array($status, ['absent', 'excused'], true) || $this->draw($teacher['fixture'], $day, "record-$period") < 12) {
                        continue;
                    }
                    foreach ($students as $student) {
                        $status = $dayStatuses[$student['id']];
                        if (! in_array($status, ['absent', 'excused'], true)) {
                            $draw = $this->draw($student['fixture'], $day, "period-$period");
                            $status = $this->attendanceStatus($draw, 4);
                        }
                        $this->studentAttendance($slot + ['student_id' => $student['id']], $status, $student['fixture'], $at);
                    }
                }
            }
        }
    }

    private function attendanceStatus(int $draw, int $absences = 8): string
    {
        return match (true) {
            $draw < intdiv($absences, 2) => 'excused',
            $draw < $absences => 'absent',
            $draw < $absences + 7 => 'late',
            default => 'present',
        };
    }

    private function studentAttendance(array $fields, string $status, int $fixture, CarbonImmutable $at): void
    {
        $absent = in_array($status, ['absent', 'excused'], true);
        $excused = $status === 'excused' || ($status === 'late' && $this->draw($fixture, $at, 'excused-late') < 35);
        $this->insert('attendances', $fields + [
            'status' => $status, 'excuse_status' => $excused ? 'accepted' : null,
            'excuse_text' => $excused ? 'موعد طبي'.self::SUFFIX : null,
            'notified_parent' => $absent && in_array($fixture, [1, 2, 13, 14], true),
            'notes' => match ($status) {
                'late' => 'تأخر عن بداية الدوام'.self::SUFFIX,
                'absent' => 'غياب مسجل'.self::SUFFIX,
                'excused' => 'عذر مقبول'.self::SUFFIX,
                default => null,
            },
        ], $at);
    }

    private function behaviorCatalog(int $school, int $admin): array
    {
        $catalog = [];
        $owner = ['school_id' => $school, 'created_by' => $admin];
        foreach ([
            'student' => ['المشاركة الصفية', 'عدم إحضار الأدوات'],
            'teacher' => ['مبادرة تعليمية', 'تأخر في تسليم الخطة'],
        ] as $scope => $names) {
            foreach ($names as $index => $name) {
                $positive = $index === 0;
                $group = $this->insert('behavior_groups', $owner + [
                    'scope' => $scope, 'type' => $positive ? 'positive' : 'negative',
                    'name' => ($positive ? 'السلوك الإيجابي' : 'السلوك السلبي').self::SUFFIX,
                ]);
                $behavior = $this->insert('behaviors', $owner + ['behavior_group_id' => $group, 'name' => $name.self::SUFFIX]);
                $action = $this->insert('behavior_actions', $owner + [
                    'behavior_id' => $behavior, 'description' => ($positive ? 'شكر وتقدير' : 'تنبيه شفهي').self::SUFFIX,
                    'points' => $positive ? 6 : 2, 'point_type' => $positive ? 'add' : 'deduct',
                ]);
                $catalog[$scope][] = ['behavior_id' => $behavior, 'behavior_action_id' => $action];
            }
        }

        return $catalog;
    }

    private function loginTimes(int $fixture): array
    {
        $logins = [];
        if (! in_array($fixture, [11, 22, 34], true)) {
            foreach ($this->schoolDays() as $day) {
                if ($this->draw($fixture, $day, 'login') < 78) {
                    $logins[] = $this->at($day, 7 + $this->draw($fixture, $day, 'login-hour') % 7);
                }
            }
        }

        return $logins;
    }

    private function participation(int $school, array $person, string $scope, int $recorder, array $behaviors): void
    {
        $user = $person['id'];
        $fixture = $person['fixture'];
        foreach ($person['logins'] as $login) {
            $this->insert('activity_logs', [
                'school_id' => $school, 'user_id' => $user, 'action' => 'login',
                'model_type' => User::class, 'model_id' => $user, 'description' => 'تسجيل دخول: '.$person['name'],
                'ip_address' => '192.0.2.1',
            ], $login);
        }

        foreach (range(0, 3) as $week) {
            $day = $this->from->addWeeks($week);
            foreach ($behaviors as $index => $behavior) {
                $points = $index === 0 ? 4 + $this->draw($fixture, $day, 'points') % 6 : -2;
                $note = ($index === 0 ? 'مشاركة مميزة خلال الأسبوع' : 'متابعة بعد التذكير').self::SUFFIX;
                $at = $this->at($day, 10 + $index);
                $source = $this->insert('behavior_records', $behavior + [
                    'school_id' => $school, 'scope' => $scope, 'subject_user_id' => $user, 'recorded_by' => $recorder,
                    'points' => $points, 'note' => $note, 'needs_followup' => $index === 1,
                    'notified_parent' => $index === 1 && in_array($fixture, [1, 2, 13, 14], true),
                ], $at);
                $this->insert('point_transactions', [
                    'school_id' => $school, 'user_id' => $user, 'rule_key' => 'reports_demo_behavior',
                    'source_type' => 'behavior_record', 'source_id' => $source, 'revision' => 1,
                    'points' => $points, 'kind' => 'award', 'reason' => $note, 'created_by' => $recorder,
                ], $at);
            }
        }
    }

    private function teaching(int $school, int $year, int $class, int $subject, array $teacher, array $students): void
    {
        $lesson = ['teacher_id' => $teacher['id'], 'subject_id' => $subject, 'class_id' => $class];
        $owner = ['school_id' => $school, 'teacher_id' => $teacher['id'], 'subject_id' => $subject];
        foreach (range(0, 3) as $week) {
            $day = $this->from->addWeeks($week);
            $at = $this->at($day, 8);
            $weekLabel = ' - الأسبوع '.($week + 1).self::SUFFIX;
            $exam = $this->insert('exams', $lesson + [
                'academic_year_id' => $year, 'title' => 'اختبار قصير'.$weekLabel, 'type' => 'quiz', 'total_marks' => 10,
                'is_published' => true, 'show_results' => true, 'status' => 'completed',
                'start_time' => $at, 'end_time' => $this->at($day, 9),
            ], $at);
            $this->insert('exam_questions', [
                'exam_id' => $exam, 'question' => 'اذكر مثالًا مما تعلمته في الدرس.'.self::SUFFIX,
                'type' => 'short_answer', 'marks' => 10, 'order' => 1,
            ], $at);
            $assignment = $this->insert('assignments', $lesson + [
                'school_id' => $school, 'academic_year_id' => $year, 'title' => 'واجب تطبيقي'.$weekLabel,
                'max_score' => 20, 'status' => 'published', 'due_date' => $day->addDays(3)->toDateString(),
            ], $at);
            $attachment = 'ورقة عمل'.$weekLabel;
            $attachmentUrl = 'https://demo.invalid/worksheet';
            foreach (['video' => 'شرح الدرس'.$weekLabel, 'attachment' => $attachment, 'link' => 'نشاط تفاعلي'.$weekLabel] as $type => $title) {
                $this->insert('subject_contents', $owner + [
                    'type' => $type, 'title' => $title, 'is_published' => true,
                    'url' => $type === 'attachment' ? $attachmentUrl : "https://demo.invalid/$type",
                ], $at);
            }

            $prepared = ($teacher['fixture'] + $week) % 4 !== 2;
            $this->insert('weekly_plans', $lesson + [
                'lesson_title' => 'مراجعة وتطبيق'.$weekLabel, 'week_start_date' => $day->toDateString(),
                'week_end_date' => $day->addDays(4)->toDateString(), 'is_prepared' => $prepared,
                'prepared_at' => $prepared ? $at : null, 'objectives' => 'مراجعة مفاهيم الوحدة',
                'topics' => 'المفاهيم الأساسية والتطبيقات', 'activities' => 'عمل ثنائي وتطبيق فردي',
                'resources' => 'كتاب الطالب وورقة عمل', 'assessment' => 'متابعة التطبيقات',
                'exams' => 'اختبار قصير', 'homework' => 'حل التمارين',
                'attachments' => json_encode([['title' => $attachment, 'url' => $attachmentUrl]], JSON_THROW_ON_ERROR),
            ], $at);

            $held = ($teacher['fixture'] + $week) % 4 !== 0;
            $virtualAt = $this->at($day, 10);
            $virtual = $this->insert('virtual_classes', $lesson + [
                'school_id' => $school, 'created_by' => $teacher['id'], 'title' => 'لقاء مراجعة'.$weekLabel,
                'scheduled_at' => $virtualAt, 'status' => $held ? 'completed' : 'cancelled',
                'started_at' => $held ? $virtualAt : null, 'platform' => 'external', 'target_type' => 'all',
            ], $at);

            $commenters = array_filter($students, fn ($student) => $this->draw($student['fixture'], $day, 'discussion-'.$teacher['fixture']) < 54);
            $room = $this->insert('discussion_rooms', [
                'school_id' => $school, 'created_by' => $teacher['id'], 'subject_id' => $subject,
                'title' => 'أسئلة الدرس'.$weekLabel, 'scope_type' => 'class', 'scope_id' => $class, 'target_type' => 'all',
                'topics_count' => 1, 'comments_count' => count($commenters),
            ], $at);
            $topic = $this->insert('discussion_topics', [
                'school_id' => $school, 'room_id' => $room, 'created_by' => $teacher['id'],
                'title' => 'تطبيق من واقع الحياة'.$weekLabel, 'body' => 'شارك مثالًا من واقع الحياة.',
                'comments_count' => count($commenters),
            ], $at);
            foreach ($commenters as $student) {
                $this->insert('discussion_comments', [
                    'school_id' => $school, 'topic_id' => $topic, 'user_id' => $student['id'],
                    'body' => 'طبقت الفكرة في التمرين وشاركت النتيجة مع زميلي.',
                ], $this->at($day, 12));
            }

            foreach ($students as $student) {
                $who = ['student_id' => $student['id']];
                $fixture = $student['fixture'];
                $scored = $this->draw($fixture, $day, 'exam-'.$teacher['fixture']);
                $this->insert('student_exams', $who + [
                    'exam_id' => $exam, 'status' => $scored < 84 ? 'graded' : 'not_started',
                    'submitted_at' => $scored < 84 ? $this->at($day, 8, 40) : null,
                    'score' => $scored < 84 ? 6 + $scored % 5 : null,
                ], $this->at($day, 8, 40));

                $submitted = $this->draw($fixture, $day, 'assignment-'.$teacher['fixture']);
                $this->insert('assignment_submissions', $who + [
                    'assignment_id' => $assignment, 'status' => $submitted < 78 ? 'graded' : 'pending',
                    'submitted_at' => $submitted < 78 ? $this->at($day, 11) : null,
                    'score' => $submitted < 78 ? 12 + $submitted % 9 : null,
                    'graded_by' => $submitted < 78 ? $teacher['id'] : null,
                    'graded_at' => $submitted < 78 ? $this->at($day, 13) : null,
                ], $this->at($day, 13));

                if ($held && $this->draw($fixture, $day, 'virtual-'.$teacher['fixture']) < 75) {
                    $this->insert('virtual_class_attendees', $who + [
                        'virtual_class_id' => $virtual, 'school_id' => $school, 'attendance_status' => 'attended',
                        'joined_at' => $virtualAt, 'left_at' => $this->at($day, 10, 42), 'duration_minutes' => 42,
                    ], $virtualAt);
                }
            }
        }
    }
}
