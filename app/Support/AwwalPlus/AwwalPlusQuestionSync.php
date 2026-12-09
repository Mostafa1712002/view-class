<?php

namespace App\Support\AwwalPlus;

use App\Models\BankQuestion;
use App\Models\QuestionBank;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Support\FixedTermWeek;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

final class AwwalPlusQuestionSync
{
    private const PLATFORM = 'awwal_plus';

    private const HASH_FIELDS = [
        'question_text', 'options', 'correct_answer', 'question_image', 'difficulty', 'term',
        'week', 'skill_id', 'subject_id', 'type', 'is_independent', 'exam_type',
    ];

    private const PROTECTED_STATUSES = ['kept_in_plus', 'deleted_here', 'deleted_in_plus'];

    public function __construct(private AwwalPlusSubjectSync $subjects) {}

    /** @param (callable(int, int, float, float): void)|null $progress */
    public function import(int $chunk = 500, ?callable $progress = null): array
    {
        $counts = [
            'plus_total' => 0, 'imported' => 0, 'copies_added' => 0, 'copies_updated' => 0,
            'skipped' => 0, 'skipped_unchanged' => 0, 'excluded' => [], 'issues' => [], 'banks_added' => 0,
            'seconds' => 0.0, 'peak_memory_mb' => 0.0,
        ];
        if (! config('awwal_plus.sync')) {
            return $counts;
        }
        if ($chunk < 1) {
            throw new InvalidArgumentException(__('sprint4.questions.plus.invalid_chunk'));
        }

        $start = microtime(true);
        $plus = $this->subjects->plus();
        $questions = $plus->table('questions')->where('exam_type', 'regular');
        $duplicateFingerprints = (clone $questions)->whereNotNull('fingerprint')
            ->groupBy('fingerprint')->havingRaw('COUNT(*) > 1')->pluck('fingerprint')->flip();
        $plusSubjects = $plus->table('subjects')->pluck('type', 'id');
        $ready = $this->subjects->readySubjects()->where('external_platform', self::PLATFORM)
            ->whereNotNull('external_id')->get(['id', 'external_id', 'name'])->keyBy('external_id');
        $classroomGrades = $this->subjects->classroomGrades($plus);
        $skills = Skill::query()->where('external_platform', self::PLATFORM)
            ->whereNotNull('external_id')->pluck('id', 'external_id');
        $skillWeeks = [];
        foreach ($plus->table('skill_weeks')->join('skills', 'skills.id', '=', 'skill_weeks.skill_id')
            ->get(['skill_weeks.skill_id', 'skill_weeks.week']) as $row) {
            $skillWeeks[$row->skill_id][$row->week] = true;
        }

        $root = self::imageRoot();
        $banks = [];
        $lastId = 0;
        while (true) {
            $rows = (clone $questions)->where('id', '>', $lastId)->orderBy('id')->limit($chunk)
                ->get(array_merge(['id', 'fingerprint', 'updated_at'], self::HASH_FIELDS));
            if ($rows->isEmpty()) {
                break;
            }

            $ids = $rows->pluck('id')->all();
            $classrooms = $plus->table('classroom_question')->whereIntegerInRaw('question_id', $ids)
                ->orderBy('classroom_id')->get(['question_id', 'classroom_id'])->groupBy('question_id');

            DB::transaction(function () use (
                $rows, $ids, $classrooms, $plusSubjects, $ready, $classroomGrades, $skills,
                $skillWeeks, $duplicateFingerprints, $root, &$banks, &$counts,
            ) {
                $this->writeChunk(
                    $rows, $ids, $classrooms, $plusSubjects, $ready, $classroomGrades, $skills,
                    $skillWeeks, $duplicateFingerprints, $root, $banks, $counts,
                );
            });

            $lastId = $rows->last()->id;
            $counts['plus_total'] += $rows->count();
            if ($progress !== null) {
                $progress($counts['plus_total'], $lastId, microtime(true) - $start, self::peakMemoryMb());
            }
        }

        ksort($counts['excluded']);
        ksort($counts['issues']);
        $counts['seconds'] = round(microtime(true) - $start, 2);
        $counts['peak_memory_mb'] = self::peakMemoryMb();

        return $counts;
    }

    private function writeChunk(
        Collection $rows, array $ids, Collection $classrooms, Collection $plusSubjects, Collection $ready,
        array $classroomGrades, Collection $skills, array $skillWeeks, Collection $duplicateFingerprints,
        ?string $root, array &$banks, array &$counts,
    ): void {
        $externalIds = array_map('strval', $ids);
        $links = DB::table('awwal_plus_questions')->whereIntegerInRaw('plus_id', $ids)
            ->lockForUpdate()->get(['plus_id', 'plus_hash', 'status'])->keyBy('plus_id');
        $copies = DB::table('bank_questions')->where('external_platform', self::PLATFORM)
            ->whereIn('external_id', $externalIds)->lockForUpdate()
            ->get(['id', 'external_id', 'question_bank_id', 'deleted_at', 'status'])
            ->groupBy('external_id')->map(fn (Collection $copies) => $copies->keyBy('question_bank_id'));

        $now = now();
        $inserts = $linkRows = [];
        foreach ($rows as $row) {
            $previous = $links->get($row->id);
            if (in_array($previous?->status, self::PROTECTED_STATUSES, true)) {
                $counts['skipped']++;

                continue;
            }
            $classroomIds = $classrooms->get($row->id)?->pluck('classroom_id')->map(fn ($id) => (string) $id)->all() ?? [];
            $hash = md5(serialize([Arr::only((array) $row, self::HASH_FIELDS), $classroomIds]));
            if ($previous?->plus_hash === $hash && in_array($previous->status, ['linked', 'excluded'], true)) {
                $counts['skipped_unchanged']++;
                $counts['skipped']++;

                continue;
            }

            $subject = $ready->get($row->subject_id);
            $reason = $this->exclusion($row, $plusSubjects, $subject);
            $issues = [];
            $baseline = null;
            if ($reason !== null) {
                $counts['excluded'][$reason] = ($counts['excluded'][$reason] ?? 0) + 1;
            } else {
                $baseline = $this->mapQuestion($row, $skills, $skillWeeks, $duplicateFingerprints, $issues);
                $baseline['grades'] = $this->grades($classroomIds, $classroomGrades);
                $written = $this->writeCopies(
                    $row->id, $subject, $baseline, $copies->get($row->id), $root, $now,
                    $banks, $counts, $issues, $inserts,
                );
                $counts[$written ? 'imported' : 'skipped']++;
            }

            $issues = array_unique($issues);
            sort($issues, SORT_STRING);
            foreach ($issues as $issue) {
                $counts['issues'][$issue] = ($counts['issues'][$issue] ?? 0) + 1;
            }
            $linkRows[] = [
                'plus_id' => $row->id, 'status' => $reason === null ? 'linked' : 'excluded',
                'reason' => $reason, 'issues' => $issues === [] ? null : self::json($issues),
                'plus_updated_at' => $row->updated_at, 'classroom_crc' => self::classroomCrc($classroomIds),
                'plus_hash' => $hash, 'baseline' => $baseline === null ? null : self::json($baseline),
                'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ];
        }

        foreach (array_chunk($inserts, 100) as $batch) {
            DB::table('bank_questions')->insert($batch);
        }
        foreach (array_chunk($linkRows, 100) as $batch) {
            DB::table('awwal_plus_questions')->upsert($batch, ['plus_id'], [
                'status', 'reason', 'issues', 'plus_updated_at', 'classroom_crc', 'plus_hash', 'baseline',
                'synced_at', 'updated_at',
            ]);
        }
    }

    private function writeCopies(
        int $plusId, Subject $subject, array $baseline, ?Collection $copies, ?string $root, CarbonInterface $now,
        array &$banks, array &$counts, array &$issues, array &$inserts,
    ): bool {
        $original = $baseline['question_image'];
        $image = $this->resolveImage($root, $original);
        if ($original !== null && $image === null) {
            $issues[] = 'image_missing';
        }

        $values = Arr::only($baseline, ['body_ar', 'type', 'difficulty', 'week_number', 'skill_id']) + [
            'answer_data' => self::json($baseline['answer_data']),
            'status' => BankQuestion::STATUS_APPROVED, 'source' => QuestionBank::SOURCE_AWWAL_PLUS,
            'points' => 1, 'external_platform' => self::PLATFORM, 'external_id' => (string) $plusId,
            'sync_status' => 'linked', 'last_synced_at' => $now, 'metadata' => null, 'updated_at' => $now,
        ];
        $written = false;
        foreach ($baseline['grades'] as $grade) {
            foreach ($baseline['terms'] as $term) {
                $key = 's'.$subject->external_id.'-g'.($grade ?? 'x').'-t'.($term ?? 'x');
                $bankId = $banks[$key] ??= $this->bankId($key, $subject, $grade, $term, $counts);
                $copy = $copies?->get($bankId);
                if ($copy !== null && ($copy->deleted_at !== null || $copy->status !== BankQuestion::STATUS_APPROVED)) {
                    continue;
                }

                $attachment = $this->copyImage($image, $original, $bankId, $plusId);
                if ($image !== null && $attachment === null) {
                    $issues[] = 'image_missing';
                }
                $data = $values + [
                    'question_bank_id' => $bankId, 'term_number' => $term, 'attachment_path' => $attachment,
                    'question_content_type' => match (true) {
                        $attachment === null => 'text',
                        $baseline['body_ar'] === '' => 'image',
                        default => 'mixed',
                    },
                ];
                if ($copy === null) {
                    $inserts[] = $data + ['created_at' => $now];
                    $counts['copies_added']++;
                } else {
                    DB::table('bank_questions')->where('id', $copy->id)->update($data);
                    $counts['copies_updated']++;
                }
                $written = true;
            }
        }

        return $written;
    }

    /** Matches COUNT(*), COALESCE(SUM(classroom_id), 0), and BIT_XOR(CRC32(classroom_id)) in MySQL. */
    public static function classroomCrc(array $ids): string
    {
        $xor = 0;
        foreach ($ids as $id) {
            $xor ^= crc32((string) $id);
        }

        return count($ids).':'.array_sum($ids).':'.$xor;
    }

    public static function imageRoot(): ?string
    {
        $configured = config('awwal_plus.questions_path');
        $root = $configured ? realpath($configured) : false;

        return $root !== false && is_dir($root) && is_readable($root) ? $root : null;
    }

    private function exclusion(stdClass $row, Collection $plusSubjects, ?Subject $subject): ?string
    {
        return match (true) {
            $row->is_independent === 'passage' => 'passage',
            ! $plusSubjects->has($row->subject_id) => 'missing_subject',
            PlusSubjectRules::isSpecial($plusSubjects->get($row->subject_id)) => 'special_subject',
            $subject === null => 'unlinked_subject',
            default => null,
        };
    }

    private function grades(array $classroomIds, array $classroomGrades): array
    {
        $grades = [];
        foreach ($classroomIds as $id) {
            $grade = $classroomGrades[$id] ?? null;
            if ($grade !== null) {
                $grades[$grade] = $grade;
            }
        }
        sort($grades, SORT_NUMERIC);

        return $grades ?: [null];
    }

    private function bankId(string $key, Subject $subject, ?int $grade, ?int $term, array &$counts): int
    {
        $banks = DB::table('question_banks');
        $id = (clone $banks)->where('external_platform', self::PLATFORM)->where('external_id', $key)->value('id');
        if ($id !== null) {
            return $id;
        }

        $grades = __('question_banks.grades', [], 'ar');
        $gradeLabel = $grades[$grade] ?? 'غير محدد الصف';
        $termLabel = FixedTermWeek::termLabel($term) ?? 'غير محدد الفصل';
        $now = now();
        $id = $banks->insertGetId([
            'external_platform' => self::PLATFORM, 'external_id' => $key,
            'school_id' => null, 'name_ar' => "$subject->name - $gradeLabel - $termLabel",
            'is_owner_bank' => true, 'is_library' => false, 'visibility' => QuestionBank::VISIBILITY_PUBLIC,
            'bank_type' => 'public', 'status' => QuestionBank::STATUS_ACTIVE, 'source' => QuestionBank::SOURCE_AWWAL_PLUS,
            'category_type' => null, 'subject_id' => $subject->id, 'grade_level' => $grade, 'term_number' => $term,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('question_bank_subjects')->insert(['question_bank_id' => $id, 'subject_id' => $subject->id]);
        $counts['banks_added']++;

        return $id;
    }

    private function mapQuestion(
        stdClass $row, Collection $skills, array $skillWeeks, Collection $duplicateFingerprints, array &$issues,
    ): array {
        $type = $row->type === 'true_false' ? 'true_false' : 'mcq';
        $difficulty = array_search($row->difficulty, BankQuestion::DIFFICULTIES, true);
        if ($difficulty === false) {
            $issues[] = 'unknown_difficulty';
        }
        $week = filter_var($row->week, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 19]]);
        if ($row->week !== null && $week === false) {
            $issues[] = 'week_out_of_range';
        }
        $skill = $row->skill_id === null ? null : $skills->get($row->skill_id);
        if ($row->skill_id !== null && $skill === null) {
            $issues[] = 'missing_skill';
        }
        $weeks = $skillWeeks[$row->skill_id] ?? [];
        if ($weeks !== [] && ! isset($weeks[$row->week])) {
            $issues[] = 'week_not_in_skill';
        }
        if ($row->fingerprint !== null && $duplicateFingerprints->has($row->fingerprint)) {
            $issues[] = 'duplicate_fingerprint';
        }

        return [
            'body_ar' => $this->body($row->question_text, $issues),
            'type' => $type,
            'answer_data' => $this->answers($row, $type, $issues),
            'difficulty' => $difficulty ?: 2,
            'week_number' => $week === false ? null : $week,
            'skill_id' => $skill,
            'question_image' => $row->question_image === '' ? null : $row->question_image,
            'terms' => match ($row->term) {
                'first' => [1],
                'second' => [2],
                'third' => [3],
                'both' => [1, 2],
                default => [null],
            },
        ];
    }

    private function body(?string $raw, array &$issues): string
    {
        $decoded = json_decode($raw ?? '[]');
        $text = is_array($decoded) ? ($decoded[0] ?? '') : $decoded;
        if (! is_string($text)) {
            $issues[] = 'invalid_text';
            $text = $raw ?? '';
        }
        $text = trim($text);
        if (str_starts_with($text, '["') && str_ends_with($text, '"]')) {
            $text = substr($text, 2, -2);
        }

        return trim(str_replace('<br />', "\n", $text));
    }

    private function answers(stdClass $row, string $type, array &$issues): array
    {
        if ($type === 'true_false') {
            $correct = match ((string) $row->correct_answer) {
                '1' => 'true',
                '0' => 'false',
                default => null,
            };
            if ($correct === null) {
                $issues[] = 'no_correct';
            }

            return ['correct' => $correct];
        }

        $decoded = json_decode($row->options ?? '[]');
        if (! is_array($decoded)) {
            $issues[] = 'invalid_options';
        }
        $options = $correct = [];
        foreach (is_array($decoded) ? $decoded : [] as $index => $option) {
            $text = $option->text ?? null;
            if (! is_string($text)) {
                $issues[] = 'invalid_options';
            }
            $options[] = is_scalar($text) ? (string) $text : '';
            if (filter_var($option->is_correct ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $correct[] = $index;
            }
        }
        if ($correct === []) {
            $issues[] = 'no_correct';
        } elseif (count($correct) > 1) {
            $issues[] = 'multiple_correct';
        }

        return ['options' => $options, 'correct' => $correct[0] ?? null];
    }

    private function resolveImage(?string $root, ?string $path): ?string
    {
        if ($root === null || $path === null || str_contains($path, "\0")) {
            return null;
        }

        $prefix = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $real = realpath($prefix.$path);

        return $real !== false && str_starts_with($real, $prefix) && is_file($real) && is_readable($real) ? $real : null;
    }

    private function copyImage(?string $source, ?string $original, int $bankId, int $plusId): ?string
    {
        if ($source === null || ! ($stream = @fopen($source, 'rb'))) {
            return null;
        }

        $path = "bank-questions/$bankId/plus-$plusId-".basename($original);
        try {
            if (! Storage::disk('public')->put($path, $stream)) {
                throw new RuntimeException(__('sprint4.questions.plus.image_write_failed', ['path' => $path]));
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $path;
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    private static function peakMemoryMb(): float
    {
        return round(memory_get_peak_usage(true) / 1048576, 2);
    }
}
