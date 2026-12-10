<?php

/*
 * Gives the aptitude banks migrated from the old ViewClass platform a subject: 30 quantitative banks
 * (1,472 questions) and 3 verbal ones (909). Without a subject they were offered in exams of every subject.
 * The exam page matches a bank by the exact subject name, so the two general subjects carry the names the
 * secondary schools use. All 33 banks are also linked to «قدرات» (3593), which one school teaches.
 *
 * The subjects are marked external_platform = viewclass with an id of their own: the Awwal Plus sync creates
 * every general subject without an external id in Plus, and leaves the ones of another platform alone.
 * See README.md in this folder for how to run it.
 */

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

[$root, $mode] = [$argv[1] ?? '', $argv[2] ?? ''];
if (! is_file("$root/artisan") || ! in_array($mode, ['snapshot', 'apply', 'undo'], true)) {
    fwrite(STDERR, "Usage: php aptitude-bank-subjects.php <app root> snapshot|apply|undo\n");
    exit(1);
}
require "$root/vendor/autoload.php";
(require "$root/bootstrap/app.php")->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

const EXTRA_SUBJECT = 3593;
const GROUPS = [
    1 => ['name' => 'نماذج القدرات الكمية', 'banks' => [45, 74], 'questions' => 1472],
    2 => ['name' => 'نماذج القدرات اللفظية', 'banks' => [75, 77], 'questions' => 909],
];

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException("Stopped, nothing changed: $message");
    }
}

/** Old values of every row the fix touches, keyed by id. */
function current_rows(): array
{
    $rows = [];
    foreach (GROUPS as $key => $group) {
        $banks = DB::table('question_banks')->whereBetween('id', $group['banks'])->orderBy('id')->lockForUpdate()
            ->get(['id', 'external_platform', 'grade_level', 'term_number', 'deleted_at', 'subject_id', 'updated_at']);
        $questions = DB::table('bank_questions')->whereIn('question_bank_id', $banks->pluck('id'))->orderBy('id')->lockForUpdate()
            ->get(['id', 'external_platform', 'term_number', 'subject_id', 'updated_at']);
        $links = DB::table('question_bank_subjects')->whereIn('question_bank_id', $banks->pluck('id'))
            ->orderBy('question_bank_id')->orderBy('subject_id')->lockForUpdate()->get(['question_bank_id', 'subject_id']);
        $rows[$key] = json_decode(json_encode(compact('banks', 'questions', 'links')), true);
    }

    return $rows;
}

function subjects(): Illuminate\Database\Query\Builder
{
    return DB::table('subjects')->where('external_platform', 'viewclass')->whereIn('external_id', array_keys(GROUPS));
}

function linked(array $rows, array $subjectIds, string $now): array
{
    foreach ($rows as $key => &$group) {
        foreach (['banks', 'questions'] as $table) {
            foreach ($group[$table] as &$row) {
                $row = array_merge($row, ['subject_id' => $subjectIds[$key], 'updated_at' => $now]);
            }
            unset($row);
        }
        foreach ($group['banks'] as $bank) {
            $ids = [$subjectIds[$key], EXTRA_SUBJECT];
            sort($ids);
            foreach ($ids as $id) {
                $group['links'][] = ['question_bank_id' => $bank['id'], 'subject_id' => $id];
            }
        }
    }

    return $rows;
}

$saved = $mode === 'snapshot' ? null : json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$lock = Cache::lock('awwal-plus-sync', 300);
$lock->block(120);
try {
    DB::transaction(function () use ($mode, $saved) {
        $now = current_rows();
        foreach (GROUPS as $key => $group) {
            $sizes = array_map('count', $now[$key]);
            fwrite(STDERR, "$mode {$group['name']}: ".json_encode($sizes)."\n");
            check($sizes['banks'] === $group['banks'][1] - $group['banks'][0] + 1 && $sizes['questions'] === $group['questions'], 'unexpected number of rows');
        }

        if ($mode === 'undo') {
            $ids = subjects()->pluck('id', 'external_id')->all();
            check(count($ids) === count(GROUPS) && $now === linked($saved['rows'], $ids, $saved['applied_at']), 'a bank or question was edited afterwards; restore it by hand');
            foreach ($saved['rows'] as $group) {
                DB::table('question_bank_subjects')->whereIn('question_bank_id', array_column($group['banks'], 'id'))->delete();
                foreach (['question_banks' => $group['banks'], 'bank_questions' => $group['questions']] as $table => $rows) {
                    foreach ($rows as $row) {
                        DB::table($table)->where('id', $row['id'])->update(['subject_id' => $row['subject_id'], 'updated_at' => $row['updated_at']]);
                    }
                }
            }
            $columns = DB::select("select table_name as t, column_name as c from information_schema.columns
                where table_schema = database() and column_name in ('subject_id', 'template_subject_id')");
            foreach ($columns as $column) {
                check(! DB::table($column->t)->whereIn($column->c, $ids)->exists(), "$column->t already uses one of the new subjects");
            }
            check(subjects()->delete() === count(GROUPS), 'subjects not removed');
            check(current_rows() === $saved['rows'], 'old values not restored');
            fwrite(STDERR, "restored\n");

            return;
        }

        foreach ($now as $group) {
            check($group['links'] === [], 'a bank already has a subject');
            foreach (array_merge($group['banks'], $group['questions']) as $row) {
                check($row['external_platform'] === 'viewclass' && $row['subject_id'] === null && $row['term_number'] === null, "row {$row['id']} is not as expected");
            }
            foreach ($group['banks'] as $bank) {
                check($bank['grade_level'] === 12 && $bank['deleted_at'] === null, "bank {$bank['id']} is not as expected");
            }
        }
        check(! subjects()->exists(), 'the subjects already exist');
        check(! DB::table('subjects')->whereNull('school_id')->whereIn('name', array_column(GROUPS, 'name'))->exists(), 'a general subject has the same name');
        check(DB::table('subjects')->where('id', EXTRA_SUBJECT)->whereNull('deleted_at')->value('name') === 'قدرات', 'the extra subject changed');

        if ($mode === 'snapshot') {
            echo json_encode(['applied_at' => now()->toDateTimeString(), 'rows' => $now], JSON_THROW_ON_ERROR);

            return;
        }
        check($now === $saved['rows'], 'rows changed since the snapshot; take a new one');
        $ids = [];
        foreach (GROUPS as $key => $group) {
            $ids[$key] = DB::table('subjects')->insertGetId([
                'name' => $group['name'], 'source' => 'viewclass', 'is_active' => true, 'grade_levels' => '["12"]',
                'external_platform' => 'viewclass', 'external_id' => $key,
                'created_at' => $saved['applied_at'], 'updated_at' => $saved['applied_at'],
            ]);
        }
        $target = linked($now, $ids, $saved['applied_at']);
        foreach ($target as $key => $group) {
            $values = ['subject_id' => $ids[$key], 'updated_at' => $saved['applied_at']];
            foreach (['question_banks' => $group['banks'], 'bank_questions' => $group['questions']] as $table => $rows) {
                check(DB::table($table)->whereIn('id', array_column($rows, 'id'))->update($values) === count($rows), "$table count differs");
            }
            DB::table('question_bank_subjects')->insert($group['links']);
        }
        check(current_rows() === $target, 'result is not as planned');
        fwrite(STDERR, 'applied, subjects '.json_encode($ids)."\n");
    });
} finally {
    $lock->release();
}
