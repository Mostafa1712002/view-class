<?php

use App\Support\FixedTermWeek;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function shouldRun(): bool
    {
        return FixedTermWeek::enabled();
    }

    public function up(): void
    {
        if (! FixedTermWeek::enabled()) {
            return;
        }

        if (! Schema::hasColumn('books', 'term_number')) {
            Schema::table('books', fn (Blueprint $table) => $table->unsignedTinyInteger('term_number')->nullable());
        }
        if (! Schema::hasIndex('books', 'books_term_number_index')) {
            Schema::table('books', fn (Blueprint $table) => $table->index('term_number'));
        }

        $books = DB::table('books')->whereNull('term_number');
        $termIds = (clone $books)->whereNotNull('academic_term_id')->distinct()->pluck('academic_term_id');
        foreach ($termIds->chunk(500) as $ids) {
            $terms = DB::table('academic_terms')->whereIn('id', $ids)->get(['id', 'name', 'sort_order'])
                ->groupBy(fn ($term) => FixedTermWeek::termNumberFromName($term->name, $term->sort_order));

            foreach ($terms->except('') as $number => $rows) {
                (clone $books)->whereIn('academic_term_id', $rows->pluck('id'))->update(['term_number' => $number]);
            }
        }

        $books->update(['term_number' => 1]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('books', 'term_number')) {
            if (Schema::hasIndex('books', 'books_term_number_index')) {
                Schema::table('books', fn (Blueprint $table) => $table->dropIndex(['term_number']));
            }
            Schema::table('books', fn (Blueprint $table) => $table->dropColumn('term_number'));
        }
    }
};
