<?php

use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        AwwalPlusQuestionSync::renameBanksToSubject();
    }

    public function down(): void
    {
        // The pre-migration backup restores the old names.
    }
};
