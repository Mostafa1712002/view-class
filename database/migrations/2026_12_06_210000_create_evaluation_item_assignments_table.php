<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('evaluation_item_assignments')) {
            return;
        }

        Schema::create('evaluation_item_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('form_id');
            $table->unsignedBigInteger('subject_id');
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('evaluator_id');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->unique(['form_id', 'subject_id', 'item_id'], 'evaluation_item_assignments_subject_item_unique');
            $table->index(['form_id', 'evaluator_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evaluation_item_assignments');
    }
};
