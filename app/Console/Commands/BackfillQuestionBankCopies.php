<?php

namespace App\Console\Commands;

use App\Models\BankQuestion;
use App\Modules\QuestionBanks\Support\QuestionBankClassification;
use App\Support\FixedTermWeek;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BackfillQuestionBankCopies extends Command
{
    protected $signature = 'question-banks:backfill-copies
        {--apply : Write the missing classification fields}';

    protected $description = 'Backfill missing classification on copied bank questions';

    public function handle(): int
    {
        $apply = $this->option('apply');
        $counts = $apply ? DB::transaction(fn () => $this->backfill(true)) : $this->backfill(false);

        $this->info($apply ? 'Backfill applied' : 'Dry run');
        foreach ($counts as $label => $count) {
            $this->line("$label: $count");
        }

        return self::SUCCESS;
    }

    private function backfill(bool $apply): array
    {
        $counts = ['Scanned' => 0, 'Fixable by source ID' => 0, 'Fixable by content match' => 0, 'Ambiguous' => 0, 'Updated' => 0];
        $weekField = QuestionBankClassification::weekField();
        $fields = array_intersect(['term_number', 'week_number', $weekField], Schema::getColumnListing('bank_questions'));
        $fields = array_unique($fields);
        $repairs = [];

        BankQuestion::query()->with(['bank' => fn ($bank) => $bank->withTrashed()])
            ->where(fn (Builder $query) => $query->whereNotNull('copied_from_question_id')
                ->orWhere(fn (Builder $query) => $query->whereNull('external_id')->whereNull($weekField)->whereNull('skill_id')))
            ->when($apply, fn (Builder $query) => $query->lockForUpdate())
            ->chunkById(500, function ($copies) use ($weekField, $fields, $apply, &$counts, &$repairs) {
                $sources = BankQuestion::withTrashed()->whereKey($copies->pluck('copied_from_question_id')->filter()->unique()->all())
                    ->get()->keyBy('id');
                $classifications = [];

                foreach ($copies as $copy) {
                    $byId = $copy->copied_from_question_id !== null;
                    $source = $byId ? $sources->get($copy->copied_from_question_id) : null;
                    if (! $copy->bank || ($byId && ! $source)) {
                        continue;
                    }

                    $counts['Scanned']++;
                    if (! $byId) {
                        $matches = $this->contentMatches($copy, $weekField);
                        if (count($matches) > 1) {
                            $counts['Ambiguous']++;
                            continue;
                        }
                        $source = $matches[0] ?? null;
                    }
                    if (! $source) {
                        continue;
                    }

                    $classification = $classifications[$copy->question_bank_id] ??= new QuestionBankClassification($copy->bank, $copy->bank->school_id);
                    $missing = $this->missingFields($copy, $source, $classification, $weekField, $fields);
                    if ($missing !== []) {
                        $counts[$byId ? 'Fixable by source ID' : 'Fixable by content match']++;
                        if ($apply) {
                            $repairs[$copy->id] = $missing;
                        }
                    }
                }
            });

        // Match all rows before applying repairs so new classifications cannot create content matches.
        foreach ($repairs as $id => $fields) {
            $counts['Updated'] += BankQuestion::whereKey($id)->toBase()->update($fields);
        }

        return $counts;
    }

    private function contentMatches(BankQuestion $copy, string $weekField): array
    {
        return BankQuestion::withTrashed()
            ->where('question_bank_id', '!=', $copy->question_bank_id)
            ->where('id', '<', $copy->id) // the source is older than its copy
            ->whereHas('bank', fn (Builder $bank) => $bank->withTrashed()->where('school_id', $copy->bank->school_id))
            ->where('type', $copy->type)->where('body_ar', $copy->body_ar)
            ->whereNotNull($weekField)->whereNotNull('skill_id')
            ->cursor()
            // Database collations can consider different question text equal.
            ->filter(fn (BankQuestion $source) => $source->body_ar === $copy->body_ar && $source->answer_data === $copy->answer_data)
            ->take(2)->values()->all();
    }

    private function missingFields(
        BankQuestion $copy,
        BankQuestion $source,
        QuestionBankClassification $classification,
        string $weekField,
        array $fields,
    ): array {
        $missing = [];
        foreach ($fields as $field) {
            $value = $source->{$field};
            if ($copy->{$field} !== null || $value === null) {
                continue;
            }
            // A keyed «الأول بلس» bank owns its term (an empty term already means the bank's term).
            if ($field === 'term_number' && $copy->bank->isKeyedToAwwalPlus()) {
                continue;
            }

            if ($field === $weekField && ! $classification->weeks()->contains('id', $value)) {
                continue;
            }
            if ($field === 'week_number' && FixedTermWeek::weekLabel($value) === null) {
                continue;
            }

            $missing[$field] = $value;
        }

        $week = $copy->{$weekField} ?? $missing[$weekField] ?? null;
        if ($copy->skill_id === null && $source->skill_id !== null && $classification->skillsForWeek($week)->contains('id', $source->skill_id)) {
            $missing['skill_id'] = $source->skill_id;
        }

        return $missing;
    }
}
