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
        if (! $this->shouldRun()) {
            return;
        }

        Schema::create('awwal_plus_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->string('entity', 16);
            $table->string('trigger', 16);
            $table->string('status', 16);
            $table->unsignedInteger('pulled')->default(0);
            $table->unsignedInteger('pushed')->default(0);
            $table->unsignedInteger('conflicts')->default(0);
            $table->json('counts')->nullable();
            $table->json('details')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->decimal('seconds', 8, 2)->nullable();
            $table->timestamps();
            $table->index(['entity', 'started_at']);
            $table->index(['status', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('awwal_plus_sync_runs');
    }
};
