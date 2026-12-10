<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_exams', function (Blueprint $table) {
            $table->dateTime('clock_started_at')->nullable();
            $table->boolean('time_ended')->default(false);
        });
        Schema::table('student_answers', function (Blueprint $table) {
            $table->unsignedBigInteger('revision')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('student_answers', fn (Blueprint $table) => $table->dropColumn('revision'));
        Schema::table('student_exams', fn (Blueprint $table) => $table->dropColumn(['clock_started_at', 'time_ended']));
    }
};
