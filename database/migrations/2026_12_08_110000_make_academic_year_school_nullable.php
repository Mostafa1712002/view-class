<?php

use App\Support\PlatformCalendar;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function shouldRun(): bool
    {
        return PlatformCalendar::enabled();
    }

    public function up(): void
    {
        if (PlatformCalendar::enabled()) {
            Schema::table('academic_years', function (Blueprint $table) {
                $table->foreignId('school_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('academic_years')->whereNull('school_id')->exists()) {
            return;
        }

        if (collect(Schema::getColumns('academic_years'))->firstWhere('name', 'school_id')['nullable']) {
            Schema::table('academic_years', function (Blueprint $table) {
                $table->foreignId('school_id')->nullable(false)->change();
            });
        }
    }
};
