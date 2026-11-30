<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «موظف» (staff) role: access comes only from the user's job title permissions
 * (App\Modules\Users\Support\StaffAccess). It must hold no permission_role rows.
 * Also attaches it to existing users that have a job title but no role at all
 * (imported non-admin staff). Idempotent; re-running changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('roles')->updateOrInsert(
            ['slug' => 'staff'],
            ['name' => 'موظف', 'description' => 'صلاحياته من المسمى الوظيفي فقط', 'is_active' => true, 'updated_at' => now()]
        );
        $roleId = DB::table('roles')->where('slug', 'staff')->value('id');
        DB::table('roles')->where('id', $roleId)->whereNull('created_at')->update(['created_at' => now()]);
        DB::table('permission_role')->where('role_id', $roleId)->delete();

        $userIds = DB::table('users')
            ->whereNotNull('job_title_id')
            ->whereNull('deleted_at')
            ->whereNotExists(fn ($q) => $q->from('role_user')->whereColumn('role_user.user_id', 'users.id'))
            ->pluck('id');
        foreach ($userIds->chunk(500) as $chunk) {
            DB::table('role_user')->insertOrIgnore($chunk->map(fn ($id) => [
                'user_id' => $id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now(),
            ])->all());
        }
    }

    public function down(): void
    {
        DB::table('roles')->where('slug', 'staff')->delete(); // role_user rows cascade
    }
};
