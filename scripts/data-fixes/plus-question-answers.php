<?php

/*
 * Corrects ten Awwal Plus questions whose right answer was lost: the Plus edit page dropped the option «0» and
 * the correct mark moved to another option or disappeared. Runs on the Plus app, not on ViewClass; the scheduled
 * sync then brings the correction here. A missing «0» goes last, so positions saved with past answers still hold.
 * No exam, answer or grade is touched. See README.md in this folder for how to run it.
 */

use Illuminate\Support\Facades\DB;

[$root, $mode] = [$argv[1] ?? '', $argv[2] ?? ''];
if (! is_file("$root/artisan") || ! in_array($mode, ['snapshot', 'apply', 'undo'], true)) {
    fwrite(STDERR, "Usage: php plus-question-answers.php <Plus app root> snapshot|apply|undo\n");
    exit(1);
}
require "$root/vendor/autoload.php";
(require "$root/bootstrap/app.php")->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// id => [options now, the one marked correct now, the right answer]
const QUESTIONS = [
    6378 => [['3-', '2+', '1+'], '2+', '0'],     // oxidation number of the noble gases
    6394 => [['+1', '-1', '+2'], '+1', '0'],     // sum of the oxidation numbers in C6H12O6
    11801 => [['6', '7', '8'], null, '8'],       // 8 + 0
    11808 => [['1', '2', '3'], '1', '0'],        // 8 - 8
    11827 => [['1', '2', '3'], '3', '2'],        // 8 + .... = 10
    11843 => [['15', '19'], null, '0'],          // 19 - 19
    11888 => [['4', '3'], '4', '0'],             // 5 - 5
    12783 => [['8', '1', '7'], null, '7'],       // 7 choose 6, in the picture
    21790 => [['3', '5'], '3', '0'],             // 9 - 9
    27196 => [['3', '4'], '3', '0'],             // number of sides of a circle
];

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException("Stopped, nothing changed: $message");
    }
}

function options(array $texts, ?string $correct): string
{
    return json_encode(array_map(fn ($text) => ['text' => $text, 'is_correct' => $text === $correct], $texts));
}

function current_rows(): array
{
    return DB::table('questions')->whereIn('id', array_keys(QUESTIONS))->orderBy('id')->lockForUpdate()
        ->get(['id', 'type', 'options', 'updated_at'])->map(fn ($row) => (array) $row)->all();
}

function corrected(array $rows, string $now): array
{
    return array_map(function ($row) use ($now) {
        [$texts, , $answer] = QUESTIONS[$row['id']];

        return array_merge($row, ['options' => options(array_values(array_unique([...$texts, $answer])), $answer), 'updated_at' => $now]);
    }, $rows);
}

function write(array $rows): void
{
    $changed = 0;
    foreach ($rows as $row) {
        $changed += DB::table('questions')->where('id', $row['id'])->update(['options' => $row['options'], 'updated_at' => $row['updated_at']]);
    }
    check($changed === count(QUESTIONS) && current_rows() === $rows, "$changed rows changed");
    fwrite(STDERR, "$changed questions written\n");
}

$saved = $mode === 'snapshot' ? null : json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
DB::transaction(function () use ($mode, $saved) {
    $now = current_rows();
    check(count($now) === count(QUESTIONS), count($now).' questions found');
    if ($mode === 'undo') {
        check($now === corrected($saved['rows'], $saved['applied_at']), 'a question was edited afterwards; restore it by hand');
        // A later time than the correction, so the sync carries the old values back as well.
        write(array_map(fn ($row) => array_merge($row, ['updated_at' => gmdate('Y-m-d H:i:s')]), $saved['rows']));

        return;
    }
    foreach ($now as $row) {
        [$texts, $marked] = QUESTIONS[$row['id']];
        check($row['type'] === 'multiple_choice' && $row['options'] === options($texts, $marked), "question {$row['id']} changed");
    }
    if ($mode === 'snapshot') {
        foreach (corrected($now, '') as $i => $row) {
            fwrite(STDERR, "{$row['id']}: {$now[$i]['options']} => {$row['options']}\n");
        }
        echo json_encode(['applied_at' => gmdate('Y-m-d H:i:s'), 'rows' => $now], JSON_THROW_ON_ERROR);

        return;
    }
    check($now === $saved['rows'], 'rows changed since the snapshot; take a new one');
    write(corrected($now, $saved['applied_at']));
});
