<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function shouldRun(): bool
    {
        return (bool) config('awwal_plus.sync');
    }

    public function up(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->string('external_platform', 32)->nullable();
            $table->unsignedBigInteger('external_id')->nullable();
            $table->string('sync_status', 20)->nullable();
            $table->text('sync_error')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->unique(['external_platform', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->dropUnique(['external_platform', 'external_id']);
            $table->dropColumn(['external_platform', 'external_id', 'sync_status', 'sync_error', 'last_synced_at']);
        });
    }
};
