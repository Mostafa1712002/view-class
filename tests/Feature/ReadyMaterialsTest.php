<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\Subject;
use Tests\TestCase;

class ReadyMaterialsTest extends TestCase
{
    public function refreshDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        // Load the subject and admin layout migrations without the MySQL-only migrations.
        $paths = [];
        foreach (['0001_01_01_000000_*', '2025_11_30_*', '2026_04_21_*', '2026_04_26_*', '2026_04_27_*',
            '2026_04_28_100001_*', '2026_04_28_100002_*', '2026_04_28_100003_*', '2026_05_17_100001_*', '2026_05_17_100002_*', '2026_05_18_120061_*',
            '2026_05_25_120000_su_*', '2026_06_01_120000_create_domains_table', '2026_06_14_300000_*',
            '2026_06_15_500002_qbcore_create_standards_table', '2026_07_09_030000_*', '2026_07_11_*',
            '2026_07_25_000100_*'] as $pattern) {
            $paths = array_merge($paths, glob(database_path('migrations/'.$pattern.'.php')));
        }
        sort($paths);
        foreach ($paths as $path) {
            (require $path)->up();
        }
    }

    public function test_only_super_admin_sees_the_ready_materials_menu_item(): void
    {
        $readyUrl = route('admin.subjects.ready.index');

        $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar'])
            ->get(route('admin.subjects.index'))->assertOk()
            ->assertSeeInOrder([$readyUrl, 'إضافة مواد جاهزة', route('admin.subjects.create')]);

        $this->actingAs($this->createSchoolAdmin())->get(route('admin.subjects.index'))->assertOk()
            ->assertDontSee($readyUrl)
            ->assertDontSeeText('إدارة المواد الجاهزة التي تظهر لكل المدارس');
    }

    public function test_school_admin_cannot_manage_ready_materials(): void
    {
        $subject = Subject::factory()->create(['school_id' => null]);
        $this->actingAs($this->createSchoolAdmin());

        $this->get(route('admin.subjects.ready.index'))->assertForbidden();
        $this->get(route('admin.subjects.ready.create'))->assertForbidden();
        $this->post(route('admin.subjects.ready.store'), ['name' => 'العلوم'])->assertForbidden();
        $this->delete(route('admin.subjects.ready.destroy', $subject))->assertForbidden();
    }

    public function test_super_admin_can_publish_and_delete_a_ready_material(): void
    {
        $school = School::factory()->create();
        $superAdmin = $this->createSuperAdmin();
        $name = 'علوم البيئة';
        $readyUrl = route('admin.subjects.ready.index');
        $storeUrl = route('admin.subjects.ready.store');
        $templatesUrl = route('admin.subjects.templates.index');

        $this->actingAs($superAdmin)->withSession(['locale' => 'ar']);
        $this->get($readyUrl)->assertOk()->assertSeeText('لا توجد مواد جاهزة بعد');
        $this->get(route('admin.subjects.ready.create'))->assertOk()
            ->assertSeeText('إضافة مادة جاهزة')->assertSee('action="'.$storeUrl.'"', false);

        $this->post($storeUrl, ['name' => $name, 'grade_levels' => ['6'], 'certificate_order' => ''])
            ->assertRedirect($readyUrl)->assertSessionHas('success', 'تمت إضافة المادة الجاهزة');
        $subject = Subject::where('name', $name)->firstOrFail();
        $this->assertNull($subject->school_id);
        $this->assertSame('viewclass', $subject->source);
        $this->get($readyUrl)->assertOk()->assertSeeText($name);

        $schoolAdmin = $this->createSchoolAdmin($school);
        $this->actingAs($schoolAdmin)->get($templatesUrl)->assertOk()->assertSeeText($name);
        $this->post(route('admin.subjects.templates.attach'), ['template_ids' => [$subject->id]])
            ->assertRedirect(route('admin.subjects.index'));
        $copy = Subject::where('school_id', $school->id)->where('template_subject_id', $subject->id)->firstOrFail();

        $this->actingAs($superAdmin)->delete(route('admin.subjects.ready.destroy', $copy))->assertNotFound();
        $this->delete(route('admin.subjects.ready.destroy', $subject))
            ->assertRedirect($readyUrl)->assertSessionHas('success', 'تم حذف المادة الجاهزة');
        $this->assertSoftDeleted($subject);
        $this->assertNotSoftDeleted($copy);
        $this->actingAs($schoolAdmin)->get($templatesUrl)->assertOk()->assertDontSeeText($name);
    }
}
