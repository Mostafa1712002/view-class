<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exams', fn (Blueprint $table) => $table->unsignedTinyInteger('pass_percentage')->nullable()->after('pass_marks'));

        // Exams already passing at exactly 60% get it as their percentage; the pass mark stays the same.
        // Any other pass mark, or none, keeps a null percentage and is never recalculated.
        DB::table('exams')->whereRaw('pass_marks = ROUND(total_marks * 0.6, 2)')->update(['pass_percentage' => 60]);
    }

    public function down(): void
    {
        Schema::table('exams', fn (Blueprint $table) => $table->dropColumn('pass_percentage'));
    }
};
