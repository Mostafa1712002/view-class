<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COPY_COLUMNS = ['external_platform', 'external_id', 'question_bank_id'];

    private const COPY_INDEX = 'bank_questions_platform_id_bank_unique';

    public function shouldRun(): bool
    {
        return (bool) config('awwal_plus.sync');
    }

    public function up(): void
    {
        if (! $this->shouldRun()) {
            return;
        }

        if (! Schema::hasIndex('bank_questions', self::COPY_INDEX)) {
            $duplicate = DB::table('bank_questions')->whereNotNull('external_platform')->whereNotNull('external_id')
                ->groupBy(self::COPY_COLUMNS)->havingRaw('COUNT(*) > 1')->first(self::COPY_COLUMNS);
            if ($duplicate !== null) {
                throw new RuntimeException("Duplicate bank question link: {$duplicate->external_platform}/{$duplicate->external_id} in bank {$duplicate->question_bank_id}");
            }

            Schema::table('bank_questions', fn (Blueprint $table) => $table->unique(self::COPY_COLUMNS, self::COPY_INDEX));
        }

        if (! Schema::hasColumn('bank_questions', 'sync_error')) {
            Schema::table('bank_questions', fn (Blueprint $table) => $table->text('sync_error')->nullable());
        }

        if (! Schema::hasTable('awwal_plus_questions')) {
            Schema::create('awwal_plus_questions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('plus_id')->unique();
                $table->string('status', 20)->index();
                $table->text('reason')->nullable();
                $table->json('issues')->nullable();
                $table->string('plus_updated_at', 32)->nullable();
                $table->string('classroom_crc', 32)->nullable();
                $table->char('plus_hash', 32)->nullable();
                $table->json('baseline')->nullable();
                $table->timestamp('synced_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('awwal_plus_questions');
        if (Schema::hasIndex('bank_questions', self::COPY_INDEX)) {
            Schema::table('bank_questions', fn (Blueprint $table) => $table->dropUnique(self::COPY_INDEX));
        }
        if (Schema::hasColumn('bank_questions', 'sync_error')) {
            Schema::table('bank_questions', fn (Blueprint $table) => $table->dropColumn('sync_error'));
        }
    }
};
