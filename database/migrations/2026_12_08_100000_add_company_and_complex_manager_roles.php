<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['educational_company_id', 'compound_id'] as $column) {
            if (! Schema::hasColumn('users', $column)) {
                Schema::table('users', fn (Blueprint $table) => $table->unsignedBigInteger($column)->nullable()->index());
            }
        }

        foreach (['company-manager' => 'مدير شركة', 'complex-manager' => 'مدير مجمع'] as $slug => $name) {
            DB::table('roles')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'is_active' => true, 'updated_at' => now()]
            );
            DB::table('roles')->where('slug', $slug)->whereNull('created_at')->update(['created_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('roles')->whereIn('slug', ['company-manager', 'complex-manager'])->delete();

        foreach (['educational_company_id', 'compound_id'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column) {
                    $table->dropIndex([$column]);
                    $table->dropColumn($column);
                });
            }
        }
    }
};
