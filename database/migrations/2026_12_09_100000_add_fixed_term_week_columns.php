<?php

use App\Support\FixedTermWeek;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = [
        'question_banks' => ['term_number' => true],
        'bank_questions' => ['term_number' => false, 'week_number' => true],
        'skills' => ['term_number' => false, 'week_number' => true],
        'exams' => ['term_number' => false],
    ];

    public function shouldRun(): bool
    {
        return FixedTermWeek::enabled();
    }

    public function up(): void
    {
        if (! FixedTermWeek::enabled()) {
            return;
        }

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column => $indexed) {
                if (! Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unsignedTinyInteger($column)->nullable());
                }
                if ($indexed && ! Schema::hasIndex($table, $table.'_'.$column.'_index')) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($column));
                }
            }
        }

        $this->backfill('semester_id', 'term_number', 'academic_terms', FixedTermWeek::termNumberFromName(...));
        $this->backfill('week_id', 'week_number', 'study_weeks', FixedTermWeek::weekNumberFromRow(...));
    }

    private function backfill(string $foreignKey, string $column, string $source, callable $numberFromRow): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            if (! array_key_exists($column, $columns)) {
                continue;
            }

            $rows = DB::table($table)->whereNull($column)->whereNotNull($foreignKey);
            $ids = (clone $rows)->distinct()->pluck($foreignKey);
            foreach ($ids->chunk(500) as $chunk) {
                $groups = DB::table($source)->whereIn('id', $chunk)->get(['id', 'name', 'sort_order'])
                    ->groupBy(fn ($row) => $numberFromRow($row->name, $row->sort_order));

                foreach ($groups->except('') as $number => $sourceRows) {
                    (clone $rows)->whereIn($foreignKey, $sourceRows->pluck('id'))->update([$column => $number]);
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column => $indexed) {
                if (Schema::hasColumn($table, $column)) {
                    if ($indexed && Schema::hasIndex($table, $table.'_'.$column.'_index')) {
                        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex([$column]));
                    }
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($column));
                }
            }
        }
    }
};
