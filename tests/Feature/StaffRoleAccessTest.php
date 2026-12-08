<?php

namespace Tests\Feature;

use App\Models\JobTitle;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

/** «موظف» staff role: school-admin pages only where the job title grants the permission. */
class StaffRoleAccessTest extends TestCase
{
    use BuildsAwwalPlusFixtures {
        refreshDatabase as private refreshSqliteDatabase;
    }

    public function refreshDatabase(): void
    {
        $this->refreshSqliteDatabase();

        // Mirror the sender schema from the MySQL-only workflow migration.
        Schema::table('sms_senders', function (Blueprint $table) {
            $table->string('status', 20)->default('draft')->change();
            $table->string('kind', 20)->default('alerts');
        });
    }

    private function staff(array $permissions, ?int $schoolId = null): User
    {
        $title = JobTitle::forceCreate(['name_ar' => 'مرشد', 'name_en' => 'c', 'slug' => 'counselor_'.uniqid()]);
        foreach ($permissions as $slug) {
            $perm = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => explode('.', $slug)[0]]);
            $title->permissions()->attach($perm->id, ['scope' => 'school']);
        }
        $user = User::factory()->create(['school_id' => $schoolId ?? School::factory()->create()->id, 'job_title_id' => $title->id]);
        $user->roles()->attach(Role::where('slug', 'staff')->value('id'));

        return $user;
    }

    public function test_migration_creates_staff_role_without_role_permissions(): void
    {
        $role = Role::where('slug', 'staff')->firstOrFail();
        $this->assertSame(0, $role->permissions()->count());
    }

    public function test_staff_with_permission_opens_the_page_and_gets_403_elsewhere(): void
    {
        $user = $this->staff(['students.view']);

        $this->actingAs($user)->get(route('admin.users.students.index'))->assertOk();
        $this->actingAs($user)->get(route('admin.users.parents.index'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.users.students.create'))->assertForbidden(); // view ≠ create
        $this->actingAs($user)->get(route('admin.users.admins.index'))->assertForbidden();   // unmapped
        $this->actingAs($user)->get(route('admin.settings.index'))->assertForbidden();
    }

    public function test_staff_never_reaches_super_admin_pages(): void
    {
        $user = $this->staff(['schools.view', 'students.view']);

        $this->actingAs($user)->get(route('admin.school-branches.index'))->assertForbidden();
    }

    public function test_staff_sees_only_their_own_school(): void
    {
        $mine = School::factory()->create();
        $other = School::factory()->create();
        $user = $this->staff(['students.view'], $mine->id);
        $studentRole = Role::firstOrCreate(['slug' => 'student'], ['name' => 'student']);
        User::factory()->create(['school_id' => $mine->id, 'name' => 'طالب_مدرستي'])->roles()->attach($studentRole);
        User::factory()->create(['school_id' => $other->id, 'name' => 'طالب_أخرى'])->roles()->attach($studentRole);

        $this->actingAs($user)->withSession(['scope.school_id' => $other->id]) // header scope cannot jump schools
            ->get(route('admin.users.students.index'))
            ->assertOk()->assertSee('طالب_مدرستي')->assertDontSee('طالب_أخرى');
    }

    public function test_staff_without_school_is_denied(): void
    {
        $user = $this->staff(['students.view']);
        $user->forceFill(['school_id' => null])->save();

        $this->actingAs($user)->get(route('admin.users.students.index'))->assertForbidden();
    }

    public function test_cando_is_strict_for_staff_and_sidebar_lists_only_granted_modules(): void
    {
        $user = $this->staff(['students.view']);

        $this->assertTrue($user->canDo('students.view'));
        $this->assertFalse($user->canDo('parents.view')); // no default-allow for staff

        $this->actingAs($user)->get(route('admin.users.students.index'))
            ->assertSee(route('admin.users.students.index'), false)
            ->assertDontSee(route('admin.users.parents.index'), false);
    }

    public function test_every_mapped_index_page_follows_the_job_title(): void
    {
        $broken = [];
        foreach (\App\Modules\Users\Support\StaffAccess::MODULES as $group => [$index]) {
            $without = $this->actingAs($this->staff([]))->get(route($index))->status();
            $with = $this->actingAs($this->staff(["{$group}.view", ...($group === 'sms' ? ['sms.send'] : [])]))->get(route($index))->status();
            if ($without !== 403 || $with === 403) {
                $broken[] = "{$index}: without={$without} with={$with}";
            }
        }
        $this->assertSame([], $broken);
    }

    public function test_staff_exam_list_shows_the_whole_school_but_no_other_school(): void
    {
        $mine = School::factory()->create();
        $user = $this->staff(['exams.view'], $mine->id);
        $exam = function (int $school, string $title) {
            $section = \App\Models\Section::factory()->create(['school_id' => $school]);
            $class = \App\Models\ClassRoom::factory()->create(['section_id' => $section->id]);
            \App\Models\Exam::factory()->create(['title' => $title, 'class_id' => $class->id,
                'academic_year_id' => \App\Models\AcademicYear::factory()->create(['school_id' => $school])->id]);
        };
        $exam($mine->id, 'اختبار_مدرستي');
        $exam(School::factory()->create()->id, 'اختبار_أخرى');

        $this->actingAs($user)->get(route('admin.exams.index'))
            ->assertOk()->assertSee('اختبار_مدرستي')->assertDontSee('اختبار_أخرى');
    }

    public function test_role_permission_routes_follow_the_title_and_delete_needs_delete(): void
    {
        $this->actingAs($this->staff(['libraries.view']))->get(route('admin.libraries.public.index'))->assertOk();
        $this->actingAs($this->staff([]))->get(route('admin.libraries.public.index'))->assertForbidden();
        $this->actingAs($this->staff(['libraries.view']))->get(route('admin.libraries.public.create'))->assertForbidden();

        $this->assertSame('lessons.delete', \App\Modules\Users\Support\StaffAccess::permissionFor('admin.lessons.time-slots.destroy-all', 'DELETE'));
        $this->assertSame('sms.view', \App\Modules\Users\Support\StaffAccess::permissionFor('admin.sms.templates.store', 'POST'));
        $this->assertNull(\App\Modules\Users\Support\StaffAccess::permissionFor('admin.sms-services.index', 'GET'));
    }

    public function test_sms_pages_still_need_their_own_permission(): void
    {
        $user = $this->staff(['sms.view']);

        $this->actingAs($user)->get(route('admin.sms.send'))->assertForbidden();          // needs sms.send too
        $this->actingAs($this->staff(['sms.view', 'sms.send']))->get(route('admin.sms.send'))->assertOk();
    }

    public function test_backfill_attaches_staff_to_titled_users_without_a_role(): void
    {
        $title = JobTitle::forceCreate(['name_ar' => 'مقصف', 'name_en' => 'c', 'slug' => 'canteen_x']);
        $bare = User::factory()->create(['job_title_id' => $title->id]);
        $admin = User::factory()->create(['job_title_id' => $title->id]);
        $admin->roles()->attach(Role::firstOrCreate(['slug' => 'school-admin'], ['name' => 'sa']));

        $migration = require database_path('migrations/2026_12_01_100000_add_staff_role.php');
        $migration->up();
        $migration->up(); // idempotent

        $this->assertSame(['staff'], $bare->roles()->pluck('slug')->all());
        $this->assertSame(['school-admin'], $admin->roles()->pluck('slug')->all());
    }
}
