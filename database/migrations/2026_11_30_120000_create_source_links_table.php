<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Maps rows of an external platform (my.viewclass.com sync) to local rows so a
 * re-run updates instead of duplicating. `owned` = the sync created the local row
 * (only owned rows get their fields overwritten). No FK on local_id: it points at
 * different tables per entity, and users.id differs in type between installs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_links', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 30);
            $table->string('entity', 30);
            $table->string('external_id', 191);
            $table->unsignedBigInteger('local_id');
            $table->boolean('owned')->default(false);
            $table->timestamps();

            $table->unique(['platform', 'entity', 'external_id']);
            $table->index(['entity', 'local_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_links');
    }
};
