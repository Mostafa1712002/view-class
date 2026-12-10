<?php

namespace App\Support\AwwalPlus;

use App\Models\BankQuestion;
use App\Models\QuestionBank;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

final class AwwalPlusQuestionSync
{
    public const IMPORTED_AT_KEY = 'awwal-plus-questions:imported-at';

    private const PLATFORM = 'awwal_plus';

    private const TERMS = [1 => 'first', 2 => 'second', 3 => 'third'];

    private const HASH_FIELDS = [
        'question_text', 'options', 'correct_answer', 'question_image', 'difficulty', 'term',
        'week', 'skill_id', 'subject_id', 'type', 'is_independent', 'exam_type',
    ];

    private const PROTECTED_STATUSES = ['kept_in_plus', 'deleted_here', 'pending_delete'];

    private static int $muteDepth = 0;

    public function __construct(private AwwalPlusSubjectSync $subjects) {}

    public static function muted(callable $callback): mixed
    {
        self::$muteDepth++;
        try {
            return $callback();
        } finally {
            self::$muteDepth--;
        }
    }

    public static function isMuted(): bool
    {
        return self::$muteDepth > 0;
    }

    public function syncLocal(int $id): array
    {
        $result = Arr::except($this->syncCopy($id), 'counts');
        // The after-commit hook runs before the redirect. Keep its warnings on this request.
        if (($result['status'] === 'failed' || ($result['reason'] ?? null) === 'kept_in_plus') && request()->route() !== null) {
            $results = request()->attributes->get(self::class, []);
            $results[$id] = $result;
            request()->attributes->set(self::class, $results);
        }

        return $result;
    }

    public static function localWarning(?int $id = null): ?string
    {
        $results = request()->attributes->get(self::class, []);
        $messages = [];
        foreach ($id === null ? $results : Arr::only($results, [$id]) as $result) {
            if ($result['status'] === 'failed') {
                $messages[] = $result['message'];
            } elseif (($result['reason'] ?? null) === 'kept_in_plus') {
                $messages[] = $result['detail'] === 'rich_content'
                    ? __('question_banks.awwal_plus_sync.kept_rich_warning')
                    : __('question_banks.awwal_plus_sync.kept_warning', ['reason' => $result['detail']]);
            }
        }

        return $messages === [] ? null : implode(' ', array_unique($messages));
    }

    private function syncCopy(int $id, ?array $conflict = null): array
    {
        if (! config('awwal_plus.sync')) {
            return ['status' => 'local_only', 'reason' => 'disabled'];
        }

        try {
            // A save in a non-keyed bank needs only this lookup. Previously linked copies
            // are included so moving one out of a keyed bank can retire its Plus link.
            $copy = BankQuestion::withTrashed()->with('bank')->where(fn (Builder $query) => $query
                ->whereHas('bank', $this->keyedBanks(...))
                ->orWhere(fn (Builder $linked) => $linked->where('external_platform', self::PLATFORM)->whereNotNull('external_id')))
                ->find($id);
            if ($copy === null) {
                return ['status' => 'local_only', 'reason' => 'not_keyed'];
            }
            if ($copy->external_id !== null && $copy->external_platform !== self::PLATFORM) {
                return ['status' => 'local_only', 'reason' => 'other_platform'];
            }

            return self::muted(fn () => DB::transaction(function () use ($copy, $conflict) {
                // Every operation on an existing Plus id takes the link lock before copy locks.
                $links = $copy->external_id === null ? collect() : $this->lockLinks([(int) $copy->external_id]);
                $local = BankQuestion::withTrashed()->with('bank')->lockForUpdate()->find($copy->id);
                if ($local === null || $local->external_id !== $copy->external_id || $local->external_platform !== $copy->external_platform) {
                    return ['status' => 'local_only', 'reason' => 'copy_changed'];
                }
                $link = $links->get($local->external_id);
                $reason = self::localOnlyReason($local);
                if ($reason === null) {
                    return $this->push($local, $links, $conflict);
                }
                if ($local->external_id !== null) {
                    return $this->retire((int) $local->external_id, $link, $local);
                }

                return ['status' => 'local_only', 'reason' => $reason];
            }));
        } catch (Throwable $exception) {
            return ['status' => 'failed', 'message' => self::recordFailure($id, $exception)];
        }
    }

    public static function recordFailure(int $id, Throwable $exception): string
    {
        $message = 'Question sync failed';
        try {
            $message = app(AwwalPlusSubjectSync::class)->shortError($exception);
            self::muted(fn () => DB::table('bank_questions')->where('id', $id)->update([
                'sync_status' => 'failed', 'sync_error' => $message,
            ]));
        } catch (Throwable $statusError) {
            self::reportFailure($statusError);
        }
        self::reportFailure($exception);

        return $message;
    }

    private static function reportFailure(Throwable $exception): void
    {
        try {
            report($exception);
        } catch (Throwable) {
            // The local write has already committed, even if reporting is unavailable.
        }
    }

    private function keyedBanks(Builder $banks): Builder
    {
        return $banks->where('external_platform', self::PLATFORM)->whereNotNull('external_id');
    }

    public static function localOnlyReason(BankQuestion $copy): ?string
    {
        return match (true) {
            ! $copy->bank?->isKeyedToAwwalPlus() => 'not_keyed',
            $copy->hasRichContent() => 'rich_content',
            $copy->trashed() => 'deleted',
            $copy->status !== BankQuestion::STATUS_APPROVED => 'not_approved',
            ! in_array($copy->type, ['mcq', 'true_false'], true) => 'unsupported_type',
            $copy->passage_id !== null => 'passage',
            $copy->has_answer_images ?? $copy->answers()->whereNotNull('answer_image')->exists() => 'answer_image',
            default => null,
        };
    }

    private function push(BankQuestion $copy, Collection $links, ?array $conflict): array
    {
        $subjectId = $this->subjects->readySubjects()->whereKey($copy->bank->subject_id)
            ->where('external_platform', self::PLATFORM)->value('external_id');
        if ($subjectId === null) {
            throw new RuntimeException($this->subjectRequired());
        }

        $plus = $this->subjects->plus();
        $uploaded = null;
        try {
            return $plus->transaction(function () use ($plus, $copy, $subjectId, $links, $conflict, &$uploaded) {
                $id = $copy->external_id;
                $columns = array_merge(['id', 'fingerprint', 'updated_at'], self::HASH_FIELDS);
                $remote = $plus->table('questions')->where('id', $id);
                $row = $id === null ? null : $remote->lockForUpdate()->first($columns);
                if ($id !== null && $row === null) {
                    throw new RuntimeException(__('sprint4.questions.plus.missing_question', [], 'ar'));
                }
                $classroomIds = $id === null ? [] : $plus->table('classroom_question')->where('question_id', $id)
                    ->orderBy('classroom_id')->pluck('classroom_id')->all();
                if ($conflict !== null && ($copy->sync_status !== 'failed' || $row === null
                    || $row->updated_at !== $conflict['updated_at'] || $this->hash($row, $classroomIds) !== $conflict['hash'])) {
                    return ['status' => 'local_only', 'reason' => 'copy_changed'];
                }

                $classroomGrades = $this->subjects->classroomGrades($plus);
                $grade = $copy->bank->grade_level;
                $addClassrooms = $grade !== null && ! in_array($grade, $this->grades($classroomIds, $classroomGrades), true)
                    ? array_keys(array_filter($classroomGrades, fn ($value) => $value === $grade)) : [];
                $baseline = json_decode($links->get($id)?->baseline ?? '{}', true);
                $data = $this->plusChanges($copy, $row, (int) $subjectId, $baseline, $uploaded);
                $now = now('UTC');

                if ($row === null || $data !== [] || $addClassrooms !== []) {
                    $data['fingerprint'] = $this->fingerprint($data + (array) $row);
                    $data['updated_at'] = $now;
                    if ($row === null) {
                        $id = $plus->table('questions')->insertGetId($data + ['created_at' => $now]);
                        DB::table('bank_questions')->where('id', $copy->id)->update([
                            'external_platform' => self::PLATFORM, 'external_id' => (string) $id,
                        ]);
                    } else {
                        $remote->update($data);
                    }
                }
                if ($addClassrooms !== []) {
                    $plus->table('classroom_question')->insert(array_map(fn ($classroomId) => [
                        'question_id' => $id, 'classroom_id' => $classroomId, 'created_at' => $now, 'updated_at' => $now,
                    ], $addClassrooms));
                }

                $row = $plus->table('questions')->where('id', $id)->first($columns);
                $context = $this->writerContext($plus, $row, $classroomGrades);
                $counts = self::writeCounts();
                $banks = [];
                $noConflicts = null;
                $this->writeChunk($plus, collect([$row]), $links, $context, $banks, $counts, $noConflicts, $copy, $conflict !== null);

                return ['status' => 'linked', 'counts' => Arr::only($counts, ['copies_added', 'copies_updated', 'moved'])];
            });
        } catch (Throwable $exception) {
            if ($uploaded !== null) {
                @unlink($uploaded);
            }

            throw $exception;
        }
    }

    private function subjectRequired(): string
    {
        return __('sprint4.questions.plus.subject_required', [], 'ar');
    }

    private function plusChanges(BankQuestion $copy, ?stdClass $row, int $subjectId, array $baseline, ?string &$uploaded): array
    {
        $data = [];
        $isNew = $row === null;
        foreach (['body_ar', 'type', 'difficulty', 'week_number'] as $field) {
            if (! $isNew && $copy->$field === ($baseline[$field] ?? null) && array_key_exists($field, $baseline)) {
                continue;
            }
            $data += match ($field) {
                'body_ar' => ['question_text' => self::json([$copy->body_ar])],
                'type' => ['type' => $copy->type === 'mcq' ? 'multiple_choice' : 'true_false'],
                'difficulty' => ['difficulty' => BankQuestion::DIFFICULTIES[$copy->difficulty] ?? 'medium'],
                'week_number' => ['week' => $copy->week_number],
            };
        }
        $answer = $this->comparableAnswer($copy->type, $copy->answer_data);
        if (isset($data['type']) || $answer !== $this->comparableAnswer($copy->type, $baseline['answer_data'] ?? null)) {
            $correct = $answer['correct'];
            $options = [];
            foreach ($answer['options'] as $index => $text) {
                $options[] = ['text' => $text, 'is_correct' => $correct === $index];
            }
            $data += $copy->type === 'mcq'
                ? ['options' => self::json($options), 'correct_answer' => null]
                : ['options' => null, 'correct_answer' => (int) ($correct === 'true')];
        }

        $skillId = $copy->skill_id === null ? null : Skill::whereKey($copy->skill_id)
            ->where('external_platform', self::PLATFORM)->value('external_id');
        if ($isNew || ($skillId !== null && $copy->skill_id != ($baseline['skill_id'] ?? null))) {
            $data['skill_id'] = $skillId;
        }
        $term = self::TERMS[$copy->term_number ?: $copy->bank->term_number] ?? null;
        if ($isNew || ($row->term !== $term && ! ($row->term === 'both' && in_array($term, ['first', 'second'], true)))) {
            $data['term'] = $term;
        }

        $attachment = $copy->metadata['plus_attachment'] ?? null;
        $previousImage = $baseline['question_image'] ?? null;
        if (! array_key_exists('plus_attachment', $copy->metadata ?? []) && $previousImage !== null
            && $copy->attachment_path === $this->attachmentPath($previousImage, $copy->question_bank_id, (int) $copy->external_id)) {
            $attachment = $copy->attachment_path;
        }
        if ($isNew || $copy->attachment_path !== $attachment) {
            $data['question_image'] = $copy->attachment_path ? $this->uploadImage($copy->attachment_path, $uploaded) : null;
        }

        return $isNew ? $data + ['subject_id' => $subjectId, 'is_independent' => 'independent', 'exam_type' => 'regular'] : $data;
    }

    private function comparableAnswer(string $type, ?array $answer): array
    {
        $correct = $answer['correct'] ?? null;
        if ($type === 'true_false') {
            $correct = match ($correct) {
                true, 1, '1', 'true' => 'true',
                false, 0, '0', 'false' => 'false',
                default => null,
            };
        } else {
            $correct = is_numeric($correct) ? (int) $correct : null;
        }

        return ['correct' => $correct, 'options' => array_values($answer['options'] ?? [])];
    }

    private function fingerprint(array $data): string
    {
        $text = json_decode($data['question_text'] ?? '[]', true);

        return md5(json_encode([
            'question_text' => is_array($text) ? $text : [$text ?? $data['question_text'] ?? ''],
            'term' => $data['term'], 'subject_id' => (int) $data['subject_id'],
            'week' => $data['week'] === null ? null : (int) $data['week'],
            'skill_id' => $data['skill_id'] === null ? null : (int) $data['skill_id'],
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    private function uploadImage(string $source, ?string &$uploaded): string
    {
        $root = self::imageRoot();
        $dir = $root.'/uploads/questions';
        $extension = pathinfo($source, PATHINFO_EXTENSION) ?: 'img';
        $path = 'uploads/questions/'.uniqid('question_'.time().'_').'.'.$extension;
        if ($root === null || (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir))
            || ! str_starts_with((string) realpath($dir), rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)
            || ! is_writable($dir)) {
            throw new RuntimeException(__('sprint4.questions.plus.unwritable_path', [], 'ar'));
        }

        $input = Storage::disk('public')->readStream($source);
        if (! is_resource($input)) {
            throw new RuntimeException(__('sprint4.questions.plus.image_read_failed', ['path' => $source], 'ar'));
        }
        try {
            $file = $root.'/'.$path;
            if (($output = @fopen($file, 'xb')) === false) {
                throw new RuntimeException(__('sprint4.questions.plus.image_write_failed', ['path' => $path], 'ar'));
            }
            $uploaded = $file;
            try {
                if (@stream_copy_to_stream($input, $output) !== fstat($input)['size']) {
                    throw new RuntimeException(__('sprint4.questions.plus.image_write_failed', ['path' => $path], 'ar'));
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }

        return $path;
    }

    private function retire(int $id, ?stdClass $link, ?BankQuestion $copy = null): array
    {
        $copies = $this->linkedCopies()->where('external_id', (string) $id);
        if ($copy !== null) {
            (clone $copies)->whereKey($copy->id)->toBase()->update(['sync_status' => 'deleted_here', 'sync_error' => null]);
        }
        if (in_array($link?->status, ['kept_in_plus', 'deleted_here', 'deleted_in_plus'], true)) {
            return ['status' => 'local_only', 'reason' => $link->status]
                + ($link->status === 'kept_in_plus' ? ['detail' => $link->reason] : []);
        }
        // A locking read also sees sibling saves committed while this transaction waited for the link.
        $sibling = (clone $copies)->whereNull('deleted_at')->where('status', BankQuestion::STATUS_APPROVED)
            ->where(fn (Builder $query) => $query->whereNull('sync_status')->orWhere('sync_status', '!=', 'deleted_here'))
            ->whereHas('bank', $this->keyedBanks(...))->orderBy('id')->lockForUpdate()->first(['id']);
        if ($sibling !== null) {
            if ($link?->status === 'pending_delete') {
                DB::table('awwal_plus_questions')->where('plus_id', $id)->update([
                    'status' => 'linked', 'reason' => null, 'updated_at' => now(),
                ]);
            }

            return ['status' => 'local_only', 'reason' => 'linked_sibling'];
        }

        $error = null;
        if ($copy?->hasRichContent()) {
            // Formatting here is no reason to take the question away from Plus.
            $status = 'kept_in_plus';
            $reason = 'rich_content';
        } else {
            try {
                $plus = $this->subjects->plus();
                $usage = $plus->transaction(fn () => $this->deleteUnusedQuestion($plus, $id));
                $status = $usage === [] ? 'deleted_here' : 'kept_in_plus';
                $reason = $usage === [] ? null : implode('، ', $usage);
            } catch (Throwable $exception) {
                $status = 'pending_delete';
                $reason = $error = __('sprint4.questions.plus.delete_failed', ['error' => $this->subjects->shortError($exception)], 'ar');
                self::reportFailure($exception);
            }
        }

        $now = now();
        DB::table('awwal_plus_questions')->upsert([[
            'plus_id' => $id, 'status' => $status, 'reason' => $reason,
            'created_at' => $now, 'updated_at' => $now,
        ]], ['plus_id'], ['status', 'reason', 'updated_at']);
        $copies->where('sync_status', 'deleted_here')->toBase()->update(['sync_error' => $error]);

        return $error === null
            ? ['status' => 'local_only', 'reason' => $status] + ($status === 'kept_in_plus' ? ['detail' => $reason] : [])
            : ['status' => 'failed', 'message' => $error];
    }

    private function deleteUnusedQuestion(Connection $plus, int $id): array
    {
        $question = $plus->table('questions')->where('id', $id);
        if ($question->lockForUpdate()->first(['id']) === null) {
            return [];
        }

        $usage = [];
        $error = null;
        foreach (config('awwal_plus.question_usage_tables') as $table) {
            try {
                $count = $plus->table($table)->where('question_id', $id)->count();
                if ($count > 0) {
                    $usage[] = "$table ($count)";
                }
            } catch (Throwable $exception) {
                $error ??= $exception;
            }
        }
        if ($error !== null) {
            throw $error;
        }
        if ($usage === []) {
            $plus->table('classroom_question')->where('question_id', $id)->delete();
            $question->delete();
        }

        return $usage;
    }

    public function pull(): array
    {
        if (! Cache::has(self::IMPORTED_AT_KEY)) {
            return ['skipped' => 'not_imported'];
        }
        if (! config('awwal_plus.sync')) {
            return ['skipped' => 'disabled'];
        }

        return self::muted($this->pullQuestions(...));
    }

    private function pullQuestions(): array
    {
        $start = microtime(true);
        $plus = $this->subjects->plus();
        $questions = $this->regularQuestions($plus);
        [$timestamps, $checksums] = $plus->transaction(fn () => [
            $questions->pluck('updated_at', 'id'), $this->classroomChecksums($plus),
        ]);
        $links = DB::table('awwal_plus_questions')->get(['plus_id', 'status', 'plus_updated_at', 'classroom_crc'])->keyBy('plus_id');
        $result = [
            'checked' => $timestamps->count(), 'changed' => 0, 'copies_added' => 0, 'copies_updated' => 0,
            'archived_deleted_in_plus' => 0, 'moved' => 0, 'conflicts' => 0, 'pushed' => 0,
            'failed' => 0, 'kept_in_plus' => 0, 'seconds' => 0.0,
        ];
        $counts = $result + self::writeCounts();
        $changed = $timestamps->filter(fn ($updatedAt, $id) => $this->hasChanged($links->get($id), $updatedAt, $checksums[$id] ?? '0:0:0'));
        $conflictPushes = [];
        if ($changed->isNotEmpty()) {
            $context = $this->writerContext($plus);
            $banks = [];
            foreach ($changed->keys()->chunk(500) as $chunk) {
                DB::transaction(function () use ($plus, $questions, $chunk, $context, &$banks, &$counts, &$conflictPushes) {
                    $links = $this->lockLinks($chunk->all());
                    $plus->transaction(function () use ($plus, $questions, $chunk, $context, $links, &$banks, &$counts, &$conflictPushes) {
                        $rows = (clone $questions)->whereIntegerInRaw('id', $chunk)->orderBy('id')
                            ->get(array_merge(['id', 'fingerprint', 'updated_at'], self::HASH_FIELDS));
                        $this->writeChunk($plus, $rows, $links, $context, $banks, $counts, $conflictPushes);
                    });
                });
            }
        }

        $missing = $links->filter(fn ($link, $id) => ! $timestamps->has($id)
            && in_array($link->status, ['linked', 'excluded', 'pending_delete'], true));
        foreach ($missing->keys()->chunk(500) as $chunk) {
            $counts['archived_deleted_in_plus'] += $this->archiveMissing($questions, $chunk->all());
        }

        $conflictIds = [];
        foreach ($conflictPushes as $id => $conflict) {
            $this->countResult($counts, $this->syncCopy($id, $conflict));
            $conflictIds[$conflict['plus_id']] = true;
        }
        BankQuestion::where('status', BankQuestion::STATUS_APPROVED)->whereIn('type', ['mcq', 'true_false'])
            ->whereNull('passage_id')->whereHas('bank', $this->keyedBanks(...))
            ->whereDoesntHave('answers', fn (Builder $answers) => $answers->whereNotNull('answer_image'))
            ->where(fn (Builder $copies) => $copies->whereNull('external_id')->orWhere('sync_status', 'failed'))
            ->eachById(function (BankQuestion $copy) use (&$counts, $conflictIds) {
                if (! isset($conflictIds[$copy->external_id])) {
                    $this->countResult($counts, $this->syncCopy($copy->id));
                }
            });
        DB::table('awwal_plus_questions')->where('status', 'pending_delete')->eachById(function ($pending) use (&$counts) {
            $outcome = DB::transaction(function () use ($pending) {
                $link = $this->lockLinks([$pending->plus_id])->get($pending->plus_id);

                return $link?->status === 'pending_delete' ? $this->retire($pending->plus_id, $link) : [];
            });
            $this->countResult($counts, $outcome);
        });
        $counts['seconds'] = round(microtime(true) - $start, 2);

        return Arr::only($counts, array_keys($result));
    }

    private function hasChanged(?stdClass $link, ?string $updatedAt, string $crc): bool
    {
        return $link === null || (! in_array($link->status, self::PROTECTED_STATUSES, true)
            && ($link->plus_updated_at !== $updatedAt || $link->classroom_crc !== $crc || $link->status === 'failed'));
    }

    private function classroomChecksums(Connection $plus): array
    {
        $classrooms = $plus->table('classroom_question');
        if ($plus->getDriverName() === 'mysql' || $plus->getDriverName() === 'mariadb') {
            return $classrooms->groupBy('question_id')->selectRaw(
                'question_id, COUNT(*) AS total, COALESCE(SUM(classroom_id), 0) AS sum_ids, BIT_XOR(CRC32(classroom_id)) AS xor_ids'
            )->get()->mapWithKeys(fn ($row) => [$row->question_id => "$row->total:$row->sum_ids:$row->xor_ids"])->all();
        }

        $checksums = $ids = [];
        $questionId = null;
        foreach ($classrooms->select(['question_id', 'classroom_id'])->orderBy('question_id')->orderBy('classroom_id')->lazy(2000) as $row) {
            if ($questionId !== $row->question_id && $ids !== []) {
                $checksums[$questionId] = self::classroomCrc($ids);
                $ids = [];
            }
            $questionId = $row->question_id;
            $ids[] = $row->classroom_id;
        }
        if ($ids !== []) {
            $checksums[$questionId] = self::classroomCrc($ids);
        }

        return $checksums;
    }

    private function archiveMissing(QueryBuilder $questions, array $ids): int
    {
        return DB::transaction(function () use ($questions, $ids) {
            $links = $this->lockLinks($ids)->whereIn('status', ['linked', 'excluded', 'pending_delete']);
            $present = (clone $questions)->whereIntegerInRaw('id', $ids)->pluck('id')->flip();
            $missing = $links->diffKeys($present)->keys()->all();
            $now = now();
            DB::table('awwal_plus_questions')->whereIntegerInRaw('plus_id', $missing)->update([
                'status' => 'deleted_in_plus', 'reason' => null, 'synced_at' => $now, 'updated_at' => $now,
            ]);

            return $this->linkedCopies()->whereIn('external_id', array_map('strval', $missing))->whereNull('deleted_at')
                ->where('status', BankQuestion::STATUS_APPROVED)
                ->where(fn (Builder $query) => $query->whereNull('sync_status')->orWhere('sync_status', '!=', 'deleted_here'))
                ->toBase()->update($this->archiveValues('deleted_in_plus', $now));
        });
    }

    private function resolveConflicts(stdClass $row, array $classroomIds, string $hash, Collection $copies, array &$pushes, array &$counts): bool
    {
        $failed = $copies->filter(fn (BankQuestion $copy) => $copy->sync_status === 'failed' && $this->canRefresh($copy, true));
        if ($failed->isEmpty()) {
            return false;
        }
        $local = $failed->sortByDesc(fn (BankQuestion $copy) => $copy->getRawOriginal('updated_at'))->first();
        $localTime = CarbonImmutable::parse($local->getRawOriginal('updated_at'), config('app.timezone'));
        $plusTime = $row->updated_at === null ? null : CarbonImmutable::parse($row->updated_at, 'UTC');
        $localWins = ($plusTime === null || $localTime->gt($plusTime)) && self::localOnlyReason($local) === null;
        if ($localWins) {
            $pushes[$local->id] = ['plus_id' => $row->id, 'hash' => $hash, 'updated_at' => $row->updated_at];
        }
        foreach ($failed as $copy) {
            $plusLoses = $localWins && $copy->id === $local->id;
            $entry = [
                'plus_id' => $row->id, 'copy_id' => $copy->id, 'winner' => $localWins ? 'local' : 'plus',
                'losing_values' => $plusLoses ? (array) $row + ['classroom_ids' => $classroomIds] : $copy->only([
                    'body_ar', 'type', 'answer_data', 'difficulty', 'term_number', 'week_number', 'skill_id', 'attachment_path', 'updated_at',
                ]),
            ];
            Log::warning('Awwal Plus question conflict', $entry);
            AwwalPlusSyncLog::conflict('questions', $entry);
            $counts['conflicts']++;
        }

        return $localWins;
    }

    private function countResult(array &$counts, array $result): void
    {
        $counts['pushed'] += (int) (($result['status'] ?? null) === 'linked');
        $counts['failed'] += (int) (($result['status'] ?? null) === 'failed');
        $counts['kept_in_plus'] += (int) (($result['reason'] ?? null) === 'kept_in_plus');
        foreach ($result['counts'] ?? [] as $key => $value) {
            $counts[$key] += $value;
        }
    }

    private static function writeCounts(): array
    {
        return [
            'imported' => 0, 'copies_added' => 0, 'copies_updated' => 0, 'moved' => 0,
            'skipped' => 0, 'skipped_unchanged' => 0, 'excluded' => [], 'issues' => [], 'banks_added' => 0,
        ];
    }

    /** @param (callable(int, int, float, float): void)|null $progress */
    public function import(int $chunk = 500, ?callable $progress = null): array
    {
        $counts = ['plus_total' => 0] + self::writeCounts() + ['seconds' => 0.0, 'peak_memory_mb' => 0.0];
        if (! config('awwal_plus.sync')) {
            return $counts;
        }
        if ($chunk < 1) {
            throw new InvalidArgumentException(__('sprint4.questions.plus.invalid_chunk'));
        }

        $start = microtime(true);
        $plus = $this->subjects->plus();
        $questions = $this->regularQuestions($plus);
        $context = $this->writerContext($plus);
        $banks = [];
        $lastId = 0;
        while (true) {
            $rows = (clone $questions)->where('id', '>', $lastId)->orderBy('id')->limit($chunk)
                ->get(array_merge(['id', 'fingerprint', 'updated_at'], self::HASH_FIELDS));
            if ($rows->isEmpty()) {
                break;
            }

            $write = function () use ($plus, $rows, $context, &$banks, &$counts) {
                $links = $this->lockLinks($rows->pluck('id')->all());
                $this->writeChunk($plus, $rows, $links, $context, $banks, $counts);
            };
            self::muted(fn () => DB::transaction($write));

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

    private function regularQuestions(Connection $plus): QueryBuilder
    {
        return $plus->table('questions')->where('exam_type', 'regular');
    }

    private function lockLinks(array $ids): Collection
    {
        return DB::table('awwal_plus_questions')->whereIntegerInRaw('plus_id', $ids)
            ->orderBy('plus_id')->lockForUpdate()->get()->keyBy('plus_id');
    }

    private function linkedCopies(): Builder
    {
        return BankQuestion::withTrashed()->where('external_platform', self::PLATFORM)->whereNotNull('external_id');
    }

    private function writerContext(Connection $plus, ?stdClass $row = null, ?array $classroomGrades = null): array
    {
        $fingerprints = $this->regularQuestions($plus)->whereNotNull('fingerprint');
        $plusSubjects = $plus->table('subjects');
        $ready = $this->subjects->readySubjects()->where('external_platform', self::PLATFORM)->whereNotNull('external_id');
        $skills = Skill::query()->where('external_platform', self::PLATFORM)->whereNotNull('external_id');
        $weeks = $plus->table('skill_weeks')->join('skills', 'skills.id', '=', 'skill_weeks.skill_id');
        if ($row !== null) {
            $fingerprints->where('fingerprint', $row->fingerprint);
            $plusSubjects->where('id', $row->subject_id);
            $ready->where('external_id', $row->subject_id);
            $skills->where('external_id', $row->skill_id);
            $weeks->where('skill_weeks.skill_id', $row->skill_id);
        }
        $skillWeeks = [];
        foreach ($weeks->get(['skill_weeks.skill_id', 'skill_weeks.week']) as $week) {
            $skillWeeks[$week->skill_id][$week->week] = true;
        }

        return [
            'plusSubjects' => $plusSubjects->pluck('type', 'id'),
            'ready' => $ready->get(['id', 'external_id', 'name'])->keyBy('external_id'),
            'classroomGrades' => $classroomGrades ?? $this->subjects->classroomGrades($plus),
            'skills' => $skills->pluck('id', 'external_id'),
            'skillWeeks' => $skillWeeks,
            'duplicateFingerprints' => $fingerprints->groupBy('fingerprint')->havingRaw('COUNT(*) > 1')->pluck('fingerprint')->flip(),
            'root' => self::imageRoot(),
        ];
    }

    private function classrooms(Connection $plus, array $ids): Collection
    {
        return $plus->table('classroom_question')->whereIntegerInRaw('question_id', $ids)
            ->orderBy('classroom_id')->get(['question_id', 'classroom_id'])->groupBy('question_id');
    }

    private function writeChunk(
        Connection $plus, Collection $rows, Collection $links, array $context, array &$banks, array &$counts,
        ?array &$conflictPushes = null, ?BankQuestion $pushed = null, bool $resolveFailed = false,
    ): void {
        $ids = $rows->pluck('id')->all();
        $classrooms = $this->classrooms($plus, $ids);
        $copies = $this->linkedCopies()->whereIn('external_id', array_map('strval', $ids))
            ->orderBy('id')->lockForUpdate()->get()
            ->groupBy('external_id')->map(fn (Collection $copies) => $copies->keyBy('question_bank_id'));

        $now = now();
        $inserts = $linkRows = [];
        foreach ($rows as $row) {
            $previous = $links->get($row->id);
            if ($pushed === null && in_array($previous?->status, self::PROTECTED_STATUSES, true)) {
                $counts['skipped']++;

                continue;
            }
            $classroomIds = $classrooms->get($row->id)?->pluck('classroom_id')->map(fn ($id) => (string) $id)->all() ?? [];
            $hash = $this->hash($row, $classroomIds);
            $crc = self::classroomCrc($classroomIds);
            $questionCopies = $copies->get($row->id, collect());
            $applyFailed = $resolveFailed;
            if ($conflictPushes !== null) {
                if (! $this->hasChanged($previous, $row->updated_at, $crc)) {
                    continue;
                }
                $counts['changed']++;
                $applyFailed = $previous?->plus_hash !== $hash;
                if ($applyFailed && $this->resolveConflicts($row, $classroomIds, $hash, $questionCopies, $conflictPushes, $counts)) {
                    continue;
                }
            } elseif ($pushed === null && $previous?->plus_hash === $hash && in_array($previous->status, ['linked', 'excluded'], true)) {
                $counts['skipped_unchanged']++;
                $counts['skipped']++;

                continue;
            }

            $subject = $context['ready']->get($row->subject_id);
            $reason = $this->exclusion($row, $context['plusSubjects'], $subject);
            $issues = [];
            $baseline = null;
            if ($reason === null) {
                $baseline = $this->mapQuestion($row, $context['skills'], $context['skillWeeks'], $context['duplicateFingerprints'], $issues);
                $baseline['grades'] = $this->grades($classroomIds, $context['classroomGrades']);
            } else {
                $counts['excluded'][$reason] = ($counts['excluded'][$reason] ?? 0) + 1;
            }
            if ($pushed !== null && $reason !== null) {
                throw new RuntimeException($this->subjectRequired());
            }
            $written = $this->writeCopies(
                $row->id, $subject, $baseline, $questionCopies, $context['root'], $now,
                $banks, $counts, $issues, $inserts, $pushed, $applyFailed,
            );
            if ($reason === null) {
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
                'plus_updated_at' => $row->updated_at, 'classroom_crc' => $crc,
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

    private function hash(stdClass $row, array $classroomIds): string
    {
        return md5(serialize([Arr::only((array) $row, self::HASH_FIELDS), array_map('strval', $classroomIds)]));
    }

    private function writeCopies(
        int $plusId, ?Subject $subject, ?array $baseline, Collection $copies, ?string $root, CarbonInterface $now,
        array &$banks, array &$counts, array &$issues, array &$inserts, ?BankQuestion $pushed, bool $applyFailed,
    ): bool {
        $original = $baseline['question_image'] ?? null;
        $image = $this->resolveImage($root, $original);
        if ($original !== null && $image === null) {
            $issues[] = 'image_missing';
        }

        $targets = [];
        foreach ($baseline['grades'] ?? [] as $grade) {
            foreach ($baseline['terms'] as $term) {
                $key = 's'.$subject->external_id.'-g'.($grade ?? 'x').'-t'.($term ?? 'x');
                $bankId = $banks[$key] ??= $this->bankId($key, $subject, $grade, $term, $counts);
                $targets[$bankId] = $term;
            }
        }
        if ($pushed !== null && ! array_key_exists($pushed->question_bank_id, $targets)) {
            $targets[$pushed->question_bank_id] = $pushed->term_number;
        }

        $written = false;
        foreach ($targets as $bankId => $term) {
            $copy = $copies->get($bankId);
            if ($copy !== null && $copy->id !== $pushed?->id && ! $this->canRefresh($copy, $applyFailed)) {
                continue;
            }

            $attachment = $this->copyImage($image, $original, $bankId, $plusId);
            if ($image !== null && $attachment === null) {
                $issues[] = 'image_missing';
            }
            $metadata = $copy?->metadata ?? [];
            if ($original !== null || array_key_exists('plus_attachment', $metadata)) {
                $metadata['plus_attachment'] = $attachment;
            }
            $data = Arr::only($baseline, ['body_ar', 'type', 'difficulty', 'week_number', 'skill_id']) + [
                'answer_data' => self::json($baseline['answer_data']), 'question_bank_id' => $bankId,
                'term_number' => $term, 'attachment_path' => $attachment,
                'question_content_type' => match (true) {
                    $attachment === null => 'text',
                    $baseline['body_ar'] === '' => 'image',
                    default => 'mixed',
                },
                'external_platform' => self::PLATFORM, 'external_id' => (string) $plusId,
                'sync_status' => 'linked', 'sync_error' => null, 'last_synced_at' => $now,
                'metadata' => $metadata === [] ? null : self::json($metadata), 'updated_at' => $now,
            ];
            if ($copy === null) {
                $inserts[] = $data + ['created_at' => $now, 'source' => QuestionBank::SOURCE_AWWAL_PLUS,
                    'status' => BankQuestion::STATUS_APPROVED, 'points' => 1];
                $counts['copies_added']++;
            } else {
                if ($copy->sync_status === 'moved') {
                    $data += ['status' => BankQuestion::STATUS_APPROVED, 'archived_at' => null];
                }
                DB::table('bank_questions')->where('id', $copy->id)->update($data);
                $this->refreshAnswerRows($copy, $baseline);
                $counts['copies_updated']++;
            }
            $written = true;
        }

        // Eloquent except() filters by model key; copies are keyed by bank id here.
        foreach ($copies->toBase()->except(array_keys($targets)) as $copy) {
            if ($copy->status === BankQuestion::STATUS_APPROVED && $this->canRefresh($copy, $applyFailed)) {
                $this->archiveCopy($copy, 'moved', $now);
                $counts['moved']++;
            }
        }

        return $written;
    }

    private function canRefresh(BankQuestion $copy, bool $applyFailed): bool
    {
        return ! $copy->trashed() && $copy->sync_status !== 'deleted_here'
            && ($copy->status === BankQuestion::STATUS_APPROVED || $copy->sync_status === 'moved')
            && ($applyFailed || $copy->sync_status !== 'failed');
    }

    private function archiveCopy(BankQuestion $copy, string $status, CarbonInterface $now): void
    {
        DB::table('bank_questions')->where('id', $copy->id)->update($this->archiveValues($status, $now));
    }

    private function archiveValues(string $status, CarbonInterface $now): array
    {
        return [
            'status' => BankQuestion::STATUS_ARCHIVED, 'archived_at' => $now, 'sync_status' => $status,
            'sync_error' => null, 'last_synced_at' => $now, 'updated_at' => $now,
        ];
    }

    private function refreshAnswerRows(BankQuestion $copy, array $baseline): void
    {
        // Legacy copies use answer_data alone. QB-core copies also read normalized rows.
        if ($copy->type === $baseline['type'] && $this->comparableAnswer($copy->type, $copy->answer_data)
            === $this->comparableAnswer($baseline['type'], $baseline['answer_data'])) {
            return;
        }
        if (! $copy->answers()->exists()) {
            return;
        }

        $answer = $baseline['answer_data'];
        $correct = $answer['correct'];
        $options = $answer['options'] ?? ['صح', 'خطأ'];
        if ($baseline['type'] === 'true_false') {
            $correct = match ($correct) {
                'true' => 0,
                'false' => 1,
                default => null,
            };
        }
        $copy->answers()->delete();
        foreach ($options as $index => $text) {
            $copy->answers()->create([
                'answer_text' => $text, 'answer_content_type' => 'text', 'is_correct' => $index === $correct, 'sort_order' => $index,
            ]);
        }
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

    public static function renameBanksToSubject(?int $subjectId = null): int
    {
        $banks = DB::table('question_banks')->where('question_banks.external_platform', self::PLATFORM)
            ->whereNotNull('question_banks.external_id');
        if ($subjectId !== null) {
            $banks->where('question_banks.subject_id', $subjectId);
        }

        $changed = 0;
        $now = now();
        $linked = (clone $banks)->join('subjects', 'subjects.id', '=', 'question_banks.subject_id')
            ->select('question_banks.id', 'question_banks.name_ar', 'subjects.name');

        foreach ($linked->lazyById(500, 'question_banks.id', 'id') as $bank) {
            if ($bank->name_ar !== $bank->name) {
                $changed += (clone $banks)->where('id', $bank->id)->update([
                    'name_ar' => $bank->name, 'updated_at' => $now,
                ]);
            }
        }

        return $changed;
    }

    private function bankId(string $key, Subject $subject, ?int $grade, ?int $term, array &$counts): int
    {
        $banks = DB::table('question_banks');
        $id = (clone $banks)->where('external_platform', self::PLATFORM)->where('external_id', $key)->value('id');
        if ($id !== null) {
            return $id;
        }

        // Serialize creation for different questions targeting the same new bank.
        $name = $this->subjects->readySubjects()->whereKey($subject->id)->lockForUpdate()->first(['name'])?->name ?? $subject->name;
        $id = (clone $banks)->where('external_platform', self::PLATFORM)->where('external_id', $key)->lockForUpdate()->value('id');
        if ($id !== null) {
            return $id;
        }

        $now = now();
        $id = $banks->insertGetId([
            'external_platform' => self::PLATFORM, 'external_id' => $key,
            'school_id' => null, 'name_ar' => $name,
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

        $path = $this->attachmentPath($original, $bankId, $plusId);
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

    private function attachmentPath(string $original, int $bankId, int $plusId): string
    {
        return "bank-questions/$bankId/plus-$plusId-".basename($original);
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
