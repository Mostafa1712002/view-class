<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_exams', function (Blueprint $table) {
            $table->dateTime('last_seen_at')->nullable();
            $table->dateTime('left_at')->nullable();
            $table->string('page_session', 64)->nullable();
            $table->unsignedBigInteger('last_exit_event')->default(0);
            $table->unsignedInteger('refresh_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('student_exams', function (Blueprint $table) {
            $table->dropColumn(['last_seen_at', 'left_at', 'page_session', 'last_exit_event', 'refresh_count']);
        });
    }
};
