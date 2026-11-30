<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('schools', 'can_add_awwal_plus')) {
            Schema::table('schools', fn (Blueprint $table) => $table->boolean('can_add_awwal_plus')->default(false));
        }

        if (! Schema::hasColumn('users', 'is_awwal_plus_reviewer')) {
            Schema::table('users', fn (Blueprint $table) => $table->boolean('is_awwal_plus_reviewer')->default(false));
        }

        if (! Schema::hasColumn('bank_questions', 'copied_from_question_id')) {
            Schema::table('bank_questions', fn (Blueprint $table) => $table->unsignedBigInteger('copied_from_question_id')->nullable());
        }

        if (! Schema::hasIndex('bank_questions', 'bank_questions_copied_from_question_id_index')) {
            Schema::table('bank_questions', fn (Blueprint $table) => $table->index('copied_from_question_id'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('bank_questions', 'bank_questions_copied_from_question_id_index')) {
            Schema::table('bank_questions', fn (Blueprint $table) => $table->dropIndex(['copied_from_question_id']));
        }

        if (Schema::hasColumn('bank_questions', 'copied_from_question_id')) {
            Schema::table('bank_questions', fn (Blueprint $table) => $table->dropColumn('copied_from_question_id'));
        }

        if (Schema::hasColumn('users', 'is_awwal_plus_reviewer')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_awwal_plus_reviewer'));
        }

        if (Schema::hasColumn('schools', 'can_add_awwal_plus')) {
            Schema::table('schools', fn (Blueprint $table) => $table->dropColumn('can_add_awwal_plus'));
        }
    }
};
