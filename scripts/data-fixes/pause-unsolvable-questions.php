<?php

/*
 * Pauses 49 bank questions that cannot be solved because their picture or options are missing.
 * Nothing is deleted, here or in Awwal Plus. See README.md in this folder for how to run it.
 *
 * 37 came from Awwal Plus. Archiving those through the app would also delete them in Plus, so
 * the rows are changed directly and their link is marked kept_in_plus: the sync then leaves the
 * copy archived and the Plus question alone. Approving the question again links it back.
 * 12 belong to the special programs, whose exams look at sp_questions.is_active only.
 */

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

[$root, $mode] = [$argv[1] ?? '', $argv[2] ?? ''];
if (! is_file("$root/artisan") || ! in_array($mode, ['snapshot', 'apply', 'undo'], true)) {
    fwrite(STDERR, "Usage: php pause-unsolvable-questions.php <app root> snapshot|apply|undo\n");
    exit(1);
}
require "$root/vendor/autoload.php";
(require "$root/bootstrap/app.php")->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

const REASON = 'السؤال موقوف: الصورة أو الخيارات ناقصة';
const IDS = [
    'awwal_plus' => [
        14431, 14521, 15125, 15143, 20629, 20648, 22625, 22649, 27360, 27480, 27481, 27482,
        27483, 27485, 27583, 27870, 27907, 27908, 27910, 28030, 28540, 28541, 28542, 28545,
        28546, 28547, 28548, 28549, 28550, 28551, 28552, 34262, 34401, 35184, 35187, 35890,
        36528,
    ],
    'al_awwal' => [
        781, 2390, 2473, 2552, 2576, 2602, 2856, 2897, 3207, 3792, 4493, 7143,
    ],
];

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException("Stopped, nothing changed: $message");
    }
}

/** Full rows as strings, so a saved copy and a fresh read compare equal. */
function rows(string $table, string $key, array $ids): array
{
    return DB::table($table)->whereIn($key, $ids)->orderBy('id')->lockForUpdate()->get()
        ->map(fn ($row) => array_map(fn ($value) => $value === null ? null : (string) $value, (array) $row))->all();
}

function current_rows(): array
{
    $questions = rows('bank_questions', 'id', array_merge(...array_values(IDS)));
    $plusIds = array_column(array_filter($questions, fn ($row) => $row['external_platform'] === 'awwal_plus'), 'external_id');

    return [
        'bank_questions' => $questions,
        'awwal_plus_questions' => rows('awwal_plus_questions', 'plus_id', $plusIds),
        'sp_questions' => rows('sp_questions', 'bank_question_id', IDS['al_awwal']),
    ];
}

function paused(array $tables, string $now): array
{
    foreach ($tables['bank_questions'] as &$row) {
        $row = array_merge($row, ['status' => 'archived', 'archived_at' => $now, 'updated_at' => $now, 'sync_status' => null, 'sync_error' => null]);
    }
    foreach ($tables['awwal_plus_questions'] as &$link) {
        $link = array_merge($link, ['status' => 'kept_in_plus', 'reason' => REASON, 'updated_at' => $now]);
    }
    foreach ($tables['sp_questions'] as &$question) {
        $question = array_merge($question, ['is_active' => '0', 'updated_at' => $now]);
    }

    return $tables;
}

function write(array $from, array $to): array
{
    $counts = [];
    foreach ($to as $table => $rows) {
        $counts[$table] = 0;
        foreach ($rows as $i => $row) {
            $counts[$table] += DB::table($table)->where('id', $row['id'])->update(array_diff_assoc_null($row, $from[$table][$i]));
        }
        check($counts[$table] === count($rows), "$table changed {$counts[$table]} of ".count($rows));
    }

    return $counts;
}

function array_diff_assoc_null(array $new, array $old): array
{
    return array_filter($new, fn ($value, $column) => $value !== $old[$column], ARRAY_FILTER_USE_BOTH);
}

$saved = $mode === 'snapshot' ? null : json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$lock = Cache::lock('awwal-plus-sync', 300);
$lock->block(120);
try {
    DB::transaction(function () use ($mode, $saved) {
        $now = current_rows();
        $sizes = array_map('count', $now);
        fwrite(STDERR, "$mode: ".json_encode($sizes)."\n");
        check($sizes === ['bank_questions' => 49, 'awwal_plus_questions' => 37, 'sp_questions' => 12], 'unexpected number of rows');

        if ($mode === 'undo') {
            check($now === paused($saved['rows'], $saved['paused_at']), 'a question was edited after the pause; restore it by hand');
            fwrite(STDERR, 'restored '.json_encode(write($now, $saved['rows']))."\n");

            return;
        }
        foreach ($now['bank_questions'] as $row) {
            check($row['status'] === 'approved' && $row['deleted_at'] === null, "question {$row['id']} is not approved");
            check(in_array((int) $row['id'], IDS[$row['external_platform']] ?? [], true), "question {$row['id']} has another source");
        }
        check(array_unique(array_column($now['awwal_plus_questions'], 'status')) === ['linked'], 'a Plus link is not linked');
        check(array_unique(array_column($now['sp_questions'], 'is_active')) === ['1'], 'a special-program question is already off');
        if ($mode === 'snapshot') {
            echo json_encode(['paused_at' => now()->toDateTimeString(), 'rows' => $now], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            return;
        }
        check($now === $saved['rows'], 'rows changed since the snapshot; take a new one');
        fwrite(STDERR, 'paused '.json_encode(write($now, paused($now, $saved['paused_at'])))."\n");
    });
} finally {
    $lock->release();
}
