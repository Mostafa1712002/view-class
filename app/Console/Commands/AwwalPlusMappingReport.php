<?php

namespace App\Console\Commands;

use App\Modules\SpecialPrograms\Actions\Import\AlAwwalLevelMap;
use App\Support\FixedTermWeek;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;
use PDO;
use PDOException;
use Pdo\Mysql;
use RuntimeException;

class AwwalPlusMappingReport extends Command
{
    protected $signature = 'awwal-plus:mapping-report
        {--host= : مضيف قاعدة الأول بلس}
        {--port= : منفذ قاعدة الأول بلس}
        {--database= : اسم قاعدة الأول بلس}
        {--username= : اسم مستخدم قاعدة الأول بلس}
        {--password= : كلمة مرور قاعدة الأول بلس}
        {--json= : مسار ملف التقرير}';

    protected $description = 'عرض تقرير مطابقة بيانات الأول بلس مع فيوكلاس دون تعديل قواعد البيانات';

    private const TERMS = ['first' => 1, 'second' => 2, 'third' => 3];

    public function handle(AlAwwalLevelMap $levelMap): int
    {
        $database = $this->option('database') ?: env('ALAWWAL_DB_DATABASE');
        if (! $database) {
            $this->error('حدد اسم قاعدة الأول بلس عبر --database أو ALAWWAL_DB_DATABASE.');

            return self::FAILURE;
        }

        config()->set('database.connections.alawwal', [
            'driver' => 'mysql',
            'host' => $this->option('host') ?: env('ALAWWAL_DB_HOST', '127.0.0.1'),
            'port' => $this->option('port') ?: env('ALAWWAL_DB_PORT', 3306),
            'database' => $database,
            'username' => $this->option('username') ?: env('ALAWWAL_DB_USERNAME'),
            'password' => $this->option('password') ?? env('ALAWWAL_DB_PASSWORD'),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => false,
            'options' => [Mysql::ATTR_USE_BUFFERED_QUERY => false],
        ]);

        try {
            $viewClass = DB::connection()->getPdo();
            $plus = DB::connection('alawwal')->getPdo();

            $report = $this->readOnly($viewClass, fn () => $this->readOnly(
                $plus, fn () => $this->buildReport($plus, $viewClass, $levelMap)
            ));

            $path = $this->option('json') ?: storage_path('logs/awwal-plus-mapping-'.now()->format('Ymd-His').'.json');
            $json = json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n";
            if (@file_put_contents($path, $json) !== strlen($json)) {
                throw new RuntimeException("تعذرت كتابة ملف التقرير: {$path}");
            }
        } catch (JsonException | RuntimeException $ex) {
            $this->error($ex->getMessage());

            return self::FAILURE;
        }

        $this->printSummary($report);
        $this->info("تم حفظ التقرير في {$path}");

        return self::SUCCESS;
    }

    private function readOnly(PDO $pdo, Closure $read): array
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || $pdo->inTransaction()) {
            throw new RuntimeException('يتطلب التقرير اتصال MySQL أو MariaDB دون معاملة مفتوحة.');
        }
        $pdo->exec('START TRANSACTION READ ONLY');

        try {
            return $read();
        } finally {
            $pdo->exec('ROLLBACK');
        }
    }

    private function buildReport(PDO $plus, PDO $viewClass, AlAwwalLevelMap $levelMap): array
    {
        $this->verifySchema($plus, 'الأول بلس', [
            'subjects' => ['id', 'name', 'type'],
            'grades' => ['id', 'school_type_id'],
            'classrooms' => ['id', 'Name_Class', 'Grade_id'],
            'classroom_subject' => ['classroom_id', 'subject_id'],
            'skills' => ['id', 'name', 'subject_id', 'term'],
            'skill_weeks' => ['skill_id', 'week'],
            'skill_classroom' => ['skill_id', 'classroom_id'],
            'questions' => ['id', 'subject_id', 'skill_id', 'term', 'week', 'type', 'exam_type', 'question_image', 'fingerprint'],
            'classroom_question' => ['classroom_id', 'question_id'],
        ]);
        $this->verifySchema($viewClass, 'فيوكلاس', [
            'subjects' => ['id', 'name', 'school_id', 'deleted_at'],
            'academic_terms' => ['id', 'name', 'sort_order'],
            'study_weeks' => ['id', 'name', 'sort_order'],
            'skills' => ['id'],
        ]);

        $classroomGrades = [];
        foreach ($this->rows($plus, 'SELECT c.id, c.Name_Class, g.school_type_id FROM classrooms c JOIN grades g ON g.id = c.Grade_id') as $row) {
            $classroomGrades[$row['id']] = $levelMap->grade((int) $row['school_type_id'], (string) $row['Name_Class']);
        }

        $skillWeeks = [];
        foreach ($this->rows($plus, 'SELECT id FROM skills') as $row) {
            $skillWeeks[$row['id']] = [];
        }
        $orphanSkillWeeks = 0;
        foreach ($this->rows($plus, 'SELECT skill_id, week FROM skill_weeks') as $row) {
            if (! isset($skillWeeks[$row['skill_id']])) {
                $orphanSkillWeeks++;

                continue;
            }
            if ($row['week'] !== null) {
                $skillWeeks[$row['skill_id']][$row['week']] = true;
            }
        }
        $skillGrades = $this->gradesByOwner(
            $plus, 'SELECT skill_id AS owner_id, classroom_id FROM skill_classroom', $classroomGrades
        );
        $multiWeek = count(array_filter($skillWeeks, fn ($weeks) => count($weeks) > 1));
        $multiGrade = 0;
        foreach (array_keys($skillWeeks) as $id) {
            $multiGrade += count($skillGrades[$id] ?? []) > 1;
        }

        return [
            'subjects' => $this->subjects($plus, $viewClass, $classroomGrades),
            'terms' => [
                'plus_questions' => $this->termDistribution($plus, 'questions'),
                'plus_skills' => $this->termDistribution($plus, 'skills'),
                'viewclass' => $this->calendarMapping(
                    $viewClass, 'academic_terms', [1, 2, 3], FixedTermWeek::termNumberFromName(...)
                ),
            ],
            'weeks' => [
                'plus_questions' => $this->weekDistribution($plus),
                'plus_skills_with_multiple_weeks' => $multiWeek,
                'viewclass' => $this->calendarMapping(
                    $viewClass, 'study_weeks', array_keys(FixedTermWeek::weeks()), FixedTermWeek::weekNumberFromRow(...)
                ),
            ],
            'skills' => [
                'plus_total' => count($skillWeeks),
                'plus_with_multiple_weeks' => $multiWeek,
                'plus_with_multiple_grades' => $multiGrade,
                'plus_orphan_skill_week_rows' => $orphanSkillWeeks,
                'viewclass_total' => (int) $viewClass->query('SELECT COUNT(*) FROM skills')->fetchColumn(),
            ],
            'banks' => $this->banks($plus, $classroomGrades, $skillWeeks),
        ];
    }

    private function verifySchema(PDO $pdo, string $label, array $schema): void
    {
        foreach ($schema as $table => $required) {
            try {
                $columns = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
            } catch (PDOException $ex) {
                if (($ex->errorInfo[1] ?? null) === 1146) {
                    throw new RuntimeException("جدول {$table} مفقود في قاعدة {$label}.", previous: $ex);
                }

                throw $ex;
            }
            $missing = array_diff($required, $columns);
            if ($missing) {
                throw new RuntimeException("أعمدة مفقودة في جدول {$table} في قاعدة {$label}: ".implode(', ', $missing));
            }
        }
    }

    private function rows(PDO $pdo, string $sql): iterable
    {
        $statement = $pdo->query($sql);

        try {
            while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
                yield $row;
            }
        } finally {
            $statement->closeCursor();
        }
    }

    private function gradesByOwner(PDO $pdo, string $sql, array $classroomGrades): array
    {
        $grades = [];
        foreach ($this->rows($pdo, $sql) as $row) {
            $grade = $classroomGrades[$row['classroom_id']] ?? null;
            if ($grade !== null) {
                $grades[$row['owner_id']][$grade] = $grade;
            }
        }

        return $grades;
    }

    public static function normalizeName(string $name): string
    {
        $name = strtr(preg_replace('/[\p{M}ـ]/u', '', $name), [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه',
        ]);

        return trim(preg_replace('/\s+/u', ' ', $name));
    }

    private function subjects(PDO $plus, PDO $viewClass, array $classroomGrades): array
    {
        $subjectGrades = $this->gradesByOwner(
            $plus, 'SELECT subject_id AS owner_id, classroom_id FROM classroom_subject', $classroomGrades
        );
        $ready = [];
        foreach ($this->rows($viewClass, 'SELECT id, name FROM subjects WHERE school_id IS NULL AND deleted_at IS NULL ORDER BY id') as $row) {
            $ready[self::normalizeName((string) $row['name'])][] = $row;
        }
        $schoolNames = [];
        foreach ($this->rows($viewClass, 'SELECT DISTINCT CAST(name AS BINARY) AS name FROM subjects WHERE school_id IS NOT NULL AND deleted_at IS NULL ORDER BY name') as $row) {
            $schoolNames[self::normalizeName((string) $row['name'])][] = ['name' => $row['name']];
        }

        $types = [];
        $subjects = [];
        $withoutGrade = 0;
        $matches = ['ready' => ['exact' => 0, 'none' => 0], 'school_names' => ['exact' => 0, 'none' => 0]];
        foreach ($this->rows($plus, 'SELECT id, name, type FROM subjects ORDER BY id') as $row) {
            $type = strtolower(trim((string) $row['type']));
            $special = in_array($type, ['nafis', 'tahsili', 'qiyas', 'ql', 'qq'], true) || str_starts_with($type, 'islamic');
            $typeKey = $row['type'] === null ? '' : ':'.$row['type'];
            $types[$typeKey] ??= ['type' => $row['type'], 'special' => $special, 'count' => 0];
            $types[$typeKey]['count']++;
            if ($special) {
                continue;
            }

            $grades = array_values($subjectGrades[$row['id']] ?? []);
            sort($grades);
            $withoutGrade += $grades === [];
            $normalized = self::normalizeName((string) $row['name']);
            $row['grades'] = $grades;
            $row['normalized_name'] = $normalized;
            foreach (['ready' => $ready, 'school_names' => $schoolNames] as $source => $index) {
                $candidates = $normalized === '' ? [] : ($index[$normalized] ?? []);
                $status = $candidates ? 'exact' : 'none';
                $row[$source] = ['status' => $status, 'best' => $candidates[0] ?? null, 'candidates' => $candidates];
                $matches[$source][$status]++;
            }
            $subjects[] = $row;
        }

        return [
            'types' => array_values($types),
            'regular_total' => count($subjects),
            'without_grade' => $withoutGrade,
            'matches' => $matches,
            'regular_subjects' => $subjects,
        ];
    }

    private function termDistribution(PDO $pdo, string $table): array
    {
        $terms = ['' => ['term' => null, 'term_number' => null, 'count' => 0]];
        foreach (self::TERMS as $term => $number) {
            $terms[':'.$term] = ['term' => $term, 'term_number' => $number, 'count' => 0];
        }
        foreach ($this->rows($pdo, "SELECT term, COUNT(*) AS total FROM `{$table}` GROUP BY term ORDER BY term") as $row) {
            $term = $row['term'];
            $key = $term === null ? '' : ':'.$term;
            $terms[$key] = ['term' => $term, 'term_number' => self::TERMS[$term] ?? null, 'count' => (int) $row['total']];
        }

        return array_values($terms);
    }

    private function weekDistribution(PDO $pdo): array
    {
        $weeks = array_fill_keys(array_keys(FixedTermWeek::weeks()), 0);
        $distribution = ['by_week' => $weeks, 'null' => 0, 'out_of_range' => 0, 'out_of_range_values' => []];
        foreach ($this->rows($pdo, 'SELECT week, COUNT(*) AS total FROM questions GROUP BY week ORDER BY week') as $row) {
            $week = $row['week'];
            $count = (int) $row['total'];
            if ($week === null) {
                $distribution['null'] = $count;
            } elseif (array_key_exists($week, $weeks)) {
                $distribution['by_week'][$week] = $count;
            } else {
                $distribution['out_of_range'] += $count;
                $distribution['out_of_range_values'][] = ['week' => $week, 'count' => $count];
            }
        }

        return $distribution;
    }

    private function calendarMapping(PDO $pdo, string $table, array $numbers, Closure $map): array
    {
        $counts = array_fill_keys($numbers, 0);
        $unmapped = [];
        foreach ($this->rows($pdo, "SELECT id, name, sort_order FROM `{$table}` ORDER BY id") as $row) {
            $number = $map($row['name'], $row['sort_order']);
            if ($number === null) {
                $unmapped[] = $row;
            } else {
                $counts[$number]++;
            }
        }

        return ['mapped_counts' => $counts, 'unmapped_count' => count($unmapped), 'unmapped' => $unmapped];
    }

    private function banks(PDO $plus, array $classroomGrades, array $skillWeeks): array
    {
        $stats = [
            'regular_questions' => 0,
            'with_multiple_grades' => 0,
            'without_grade' => 0,
            'with_missing_skill' => 0,
            'week_not_in_skill_weeks' => 0,
            'with_image' => 0,
        ];
        $groups = [];
        foreach ($this->regularQuestions($plus, $classroomGrades) as [$row, $grades]) {
            $stats['regular_questions']++;
            $stats['without_grade'] += $grades === [];
            $stats['with_multiple_grades'] += count($grades) > 1;
            $stats['with_image'] += (bool) $row['has_image'];

            $skill = $row['skill_id'];
            if ($skill !== null) {
                if (! isset($skillWeeks[$skill])) {
                    $stats['with_missing_skill']++;
                } elseif ($row['week'] !== null && ! isset($skillWeeks[$skill][$row['week']])) {
                    $stats['week_not_in_skill_weeks']++;
                }
            }

            foreach ($grades as $grade) {
                $key = json_encode([$row['subject_id'], $grade, $row['term']], JSON_THROW_ON_ERROR);
                $groups[$key] ??= [
                    'subject_id' => $row['subject_id'],
                    'grade' => $grade,
                    'term' => $row['term'],
                    'term_number' => self::TERMS[$row['term']] ?? null,
                    'questions' => 0,
                ];
                $groups[$key]['questions']++;
            }
        }

        $duplicates = $plus->query(<<<'SQL'
            SELECT COUNT(*) AS groups_count, COALESCE(SUM(total), 0) AS questions
            FROM (
                SELECT COUNT(*) AS total
                FROM questions
                WHERE exam_type = 'regular' AND fingerprint IS NOT NULL AND TRIM(fingerprint) <> ''
                GROUP BY CAST(fingerprint AS BINARY)
                HAVING COUNT(*) > 1
            ) duplicates
            SQL)->fetch(PDO::FETCH_ASSOC);

        return $stats + [
            'duplicate_fingerprints' => [
                'groups' => (int) $duplicates['groups_count'],
                'questions' => (int) $duplicates['questions'],
                'excess_questions' => (int) $duplicates['questions'] - (int) $duplicates['groups_count'],
            ],
            'bank_group_count' => count($groups),
            'bank_groups' => array_values($groups),
        ];
    }

    private function regularQuestions(PDO $plus, array $classroomGrades): iterable
    {
        $question = null;
        $grades = [];
        foreach ($this->rows($plus, <<<'SQL'
            SELECT q.id, q.subject_id, q.skill_id, q.term, q.week,
                   TRIM(q.question_image) <> '' AS has_image, cq.classroom_id
            FROM questions q
            LEFT JOIN classroom_question cq ON cq.question_id = q.id
            WHERE q.exam_type = 'regular'
            ORDER BY q.id, cq.classroom_id
            SQL) as $row) {
            if ($question === null || $row['id'] !== $question['id']) {
                if ($question !== null) {
                    yield [$question, $grades];
                }
                $question = $row;
                $grades = [];
            }
            $grade = $classroomGrades[$row['classroom_id']] ?? null;
            if ($grade !== null) {
                $grades[$grade] = $grade;
            }
        }
        if ($question !== null) {
            yield [$question, $grades];
        }
    }

    private function printSummary(array $report): void
    {
        $subjects = $report['subjects'];
        $skills = $report['skills'];
        $banks = $report['banks'];

        $this->table(['المواد', 'العدد'], [
            ['المواد العادية في الأول بلس', $subjects['regular_total']],
            ['مواد دون صف محدد', $subjects['without_grade']],
            ['مواد مطابقة لمواد فيوكلاس الجاهزة', $subjects['matches']['ready']['exact']],
            ['مواد مطابقة لأسماء مواد المدارس', $subjects['matches']['school_names']['exact']],
        ]);

        $terms = [];
        foreach (['plus_questions' => 'الأسئلة', 'plus_skills' => 'المهارات'] as $key => $source) {
            foreach ($report['terms'][$key] as $term) {
                $label = FixedTermWeek::termLabel($term['term_number']) ?? $term['term'] ?? 'دون فصل';
                $terms[] = [$source, $label, $term['count']];
            }
        }
        $this->table(['بيانات الأول بلس', 'الفصل الدراسي', 'العدد'], $terms);

        $this->table(['الفصول والأسابيع', 'العدد'], [
            ['فصول فيوكلاس غير المطابقة', $report['terms']['viewclass']['unmapped_count']],
            ['أسابيع فيوكلاس غير المطابقة', $report['weeks']['viewclass']['unmapped_count']],
            ['أسئلة الأول بلس دون أسبوع', $report['weeks']['plus_questions']['null']],
            ['أسئلة الأول بلس بأسبوع خارج النطاق', $report['weeks']['plus_questions']['out_of_range']],
        ]);

        $this->table(['المهارات', 'العدد'], [
            ['مهارات الأول بلس', $skills['plus_total']],
            ['مهارات فيوكلاس', $skills['viewclass_total']],
            ['مهارات مرتبطة بأكثر من أسبوع', $skills['plus_with_multiple_weeks']],
            ['مهارات مرتبطة بأكثر من صف', $skills['plus_with_multiple_grades']],
            ['روابط أسابيع تشير إلى مهارات مفقودة', $skills['plus_orphan_skill_week_rows']],
        ]);

        $this->table(['بنوك الأسئلة', 'العدد'], [
            ['الأسئلة العادية', $banks['regular_questions']],
            ['مجموعات البنوك', $banks['bank_group_count']],
            ['أسئلة مرتبطة بأكثر من صف', $banks['with_multiple_grades']],
            ['أسئلة دون صف محدد', $banks['without_grade']],
            ['أسئلة مرتبطة بمهارات مفقودة', $banks['with_missing_skill']],
            ['أسئلة بأسبوع خارج أسابيع مهارتها', $banks['week_not_in_skill_weeks']],
            ['البصمات المكررة', $banks['duplicate_fingerprints']['groups']],
            ['أسئلة تحتوي على صور', $banks['with_image']],
        ]);
    }
}
