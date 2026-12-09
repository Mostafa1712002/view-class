<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\Subject;
use App\Models\SubjectTrack;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Tests\TestCase;

class SubjectsRound2SchoolTest extends TestCase
{
    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        RefreshDatabaseState::$migrated = false;
        $this->beforeApplicationDestroyed(function () {
            RefreshDatabaseState::$migrated = false;
            unset(RefreshDatabaseState::$inMemoryConnections['sqlite']);
        });
    }

    protected function migrateFreshUsing(): array
    {
        // Use the SQLite-compatible migrations needed by the subject routes.
        $patterns = [
            '0001_01_01_000000_*', '2025_11_30_*', '2026_04_21_*', '2026_04_26_*', '2026_04_27_*',
            '2026_04_28_100001_*', '2026_04_28_100002_*', '2026_04_28_100003_*',
            '2026_05_17_100001_*', '2026_05_17_100002_*', '2026_05_18_120061_*',
            '2026_05_25_120000_su_*', '2026_06_14_300000_*', '2026_07_09_030000_*', '2026_07_11_*',
            '2026_07_25_000100_*', '2026_12_09_200000_*',
        ];

        return [
            '--realpath' => true,
            '--path' => glob(database_path('migrations/{'.implode(',', $patterns).'}.php'), GLOB_BRACE),
        ];
    }

    public function test_manual_create_hides_removed_fields_and_saves_an_active_subject(): void
    {
        $admin = $this->createSchoolAdmin();
        $this->actingAs($admin)->withSession(['locale' => 'ar']);

        $this->get(route('admin.subjects.create'))->assertOk()
            ->assertDontSee('<textarea name="description"', false)
            ->assertDontSee('name="is_core"', false)
            ->assertDontSee('name="is_active"', false)
            ->assertSeeText('إعدادات المادة')
            ->assertSeeText('عدد الحصص في الأسبوع')
            ->assertSee('name="credit_value"', false);

        $this->post(route('admin.subjects.store'), [
            'name' => 'العلوم',
            'is_active' => 0,
            'is_core' => 1,
        ])->assertRedirect(route('admin.subjects.index'));

        $this->assertDatabaseHas('subjects', [
            'school_id' => $admin->school_id,
            'name' => 'العلوم',
            'is_active' => true,
            'is_core' => false,
        ]);
    }

    public function test_ready_create_hides_the_settings_card_and_saves_an_active_subject(): void
    {
        $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar']);

        $this->get(route('admin.subjects.ready.create'))->assertOk()
            ->assertDontSee('<textarea name="description"', false)
            ->assertDontSee('name="total_hours"', false)
            ->assertDontSeeText('إعدادات المادة')
            ->assertSee('name="section"', false)
            ->assertSee('name="certificate_order"', false)
            ->assertSee('name="grade_levels[]"', false)
            ->assertSee('name="icon"', false);

        $this->post(route('admin.subjects.ready.store'), [
            'name' => 'علوم البيئة',
            'is_active' => 0,
        ])->assertRedirect(route('admin.subjects.ready.index'));

        $this->assertDatabaseHas('subjects', [
            'school_id' => null,
            'name' => 'علوم البيئة',
            'is_active' => true,
        ]);
    }

    public function test_index_links_to_templates_when_empty_and_lists_the_active_schools_tracks(): void
    {
        $admin = $this->createSchoolAdmin();
        $otherSchool = School::factory()->create();
        SubjectTrack::create(['school_id' => $admin->school_id, 'name' => 'المسار العلمي', 'sort_order' => 2]);
        SubjectTrack::create(['school_id' => $admin->school_id, 'name' => 'المسار الأدبي', 'sort_order' => 1]);
        SubjectTrack::create(['school_id' => $admin->school_id, 'name' => 'المسار المتوقف', 'is_active' => false]);
        SubjectTrack::create(['school_id' => $otherSchool->id, 'name' => 'مسار المدرسة الأخرى']);
        $this->actingAs($admin)->withSession(['locale' => 'ar']);

        $this->get(route('admin.subjects.index'))->assertOk()
            ->assertDontSee('<th>نشطة</th>', false)
            ->assertDontSeeText('المواد النشطة')
            ->assertDontSeeText('المواد الأساسية')
            ->assertSeeInOrder([
                'ابدأ بإضافة المواد الجاهزة من منصة الأول.',
                'href="'.route('admin.subjects.templates.index').'"',
                'إضافة مواد جاهزة من منصة الأول',
            ], false)
            ->assertSeeInOrder([
                'id="excelImportModal"',
                'id="subjectEditModal"',
                '<option value="">— بدون مسار —</option>',
                '<option value="المسار الأدبي"',
                '<option value="المسار العلمي"',
            ], false)
            ->assertDontSeeText('المسار المتوقف')
            ->assertDontSeeText('مسار المدرسة الأخرى');

        $subject = Subject::factory()->create(['school_id' => $admin->school_id, 'section' => 'مسار سابق']);
        $this->get(route('admin.subjects.index'))->assertOk()
            ->assertSee('data-bs-target="#subjectEditModal"', false)
            ->assertSee('data-action="'.route('admin.subjects.update', $subject).'"', false)
            ->assertSee('data-section="مسار سابق"', false)
            ->assertDontSee('href="'.route('admin.subjects.edit', $subject).'"', false);
    }

    public function test_modal_updates_subject_fields_and_clears_optional_values(): void
    {
        $admin = $this->createSchoolAdmin();
        $subject = Subject::factory()->create([
            'school_id' => $admin->school_id,
            'is_active' => false,
            'is_core' => true,
        ]);
        $track = SubjectTrack::create(['school_id' => $admin->school_id, 'name' => 'المسار العلمي']);
        $this->actingAs($admin)->withSession(['locale' => 'ar']);
        $index = route('admin.subjects.index', ['q' => 'العلوم', 'page' => 2]);
        $update = route('admin.subjects.update', $subject);
        $fields = [
            'name' => 'العلوم',
            'name_en' => 'Science',
            'section' => $track->name,
            'certificate_order' => 3,
            'total_hours' => 12,
            'credit_hours' => 4,
            'credit_value' => 5,
        ];

        $this->from($index)->put($update, $fields + [
            '_modal' => 1,
            '_subject_id' => $subject->id,
            'is_active' => 0,
            'is_core' => 0,
        ])->assertRedirect($index)->assertSessionHas('success');

        $this->assertDatabaseHas('subjects', $fields + [
            'id' => $subject->id,
            'is_active' => true,
            'is_core' => true,
            'description' => $subject->description,
        ]);

        $this->from($index)->put($update, [
            '_modal' => 1,
            '_subject_id' => $subject->id,
            'name' => 'العلوم',
            'name_en' => '',
            'section' => '',
            'certificate_order' => '',
            'total_hours' => '',
            'credit_hours' => '',
            'credit_value' => '',
        ])->assertRedirect($index);

        $this->assertDatabaseHas('subjects', [
            'id' => $subject->id,
            'name_en' => null,
            'section' => null,
            'certificate_order' => 0,
            'total_hours' => null,
            'credit_hours' => null,
            'credit_value' => null,
        ]);
    }

    public function test_full_edit_preserves_optional_values_when_submitted_empty(): void
    {
        $admin = $this->createSchoolAdmin();
        $subject = Subject::factory()->create([
            'school_id' => $admin->school_id,
            'name_en' => 'Science',
            'section' => 'مسار سابق',
            'certificate_order' => 3,
            'is_active' => false,
        ]);
        $this->actingAs($admin);

        $this->put(route('admin.subjects.update', $subject), [
            'name' => 'العلوم',
            'name_en' => '',
            'section' => '',
            'certificate_order' => '',
        ])->assertRedirect(route('admin.subjects.index'));

        $this->assertDatabaseHas('subjects', [
            'id' => $subject->id,
            'name_en' => 'Science',
            'section' => 'مسار سابق',
            'certificate_order' => 3,
            'is_active' => true,
        ]);
    }

    public function test_modal_validation_restores_the_form_and_legacy_track_on_the_index(): void
    {
        $admin = $this->createSchoolAdmin();
        $subject = Subject::factory()->create(['school_id' => $admin->school_id, 'section' => 'مسار سابق']);
        $this->actingAs($admin)->withSession(['locale' => 'ar']);
        $update = route('admin.subjects.update', $subject);
        $index = route('admin.subjects.index', ['q' => 'غير موجود']);

        $this->from($index)->put($update, [
            '_modal' => 1,
            '_subject_id' => $subject->id,
            'name' => '',
            'name_en' => 'Science',
            'section' => $subject->section,
            'total_hours' => 51,
        ])->assertRedirect($index)->assertSessionHasErrors(['name', 'total_hours']);

        $this->get($index)->assertOk()->assertSeeInOrder([
            'id="subjectEditModal"',
            'action="'.$update.'"',
            'name="_subject_id" value="'.$subject->id.'"',
            'id="subjectEditErrors"',
            'value="Science"',
            'value="مسار سابق" data-current-track selected',
            'value="51"',
        ], false);
    }

    public function test_school_admin_cannot_edit_another_schools_subject_through_the_modal(): void
    {
        $subject = Subject::factory()->create();
        $this->actingAs($this->createSchoolAdmin());

        $this->put(route('admin.subjects.update', $subject), [
            '_modal' => 1,
            '_subject_id' => $subject->id,
            'name' => 'عنوان مختلف',
        ])->assertNotFound();
    }
}
