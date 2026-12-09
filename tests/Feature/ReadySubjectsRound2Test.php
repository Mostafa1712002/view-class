<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\Subject;
use App\Modules\Promotion\Support\StandardGrades;
use App\Modules\QuestionBankCore\Models\Standard;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Tests\TestCase;

class ReadySubjectsRound2Test extends TestCase
{
    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        config(['awwal_plus.sync' => false]);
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
            '2026_05_25_120000_su_*', '2026_06_01_120000_create_domains_table', '2026_06_14_300000_*',
            '2026_06_15_500002_qbcore_create_standards_table', '2026_07_09_030000_*', '2026_07_11_*',
            '2026_07_25_000100_*', '2026_12_09_200000_*',
        ];

        return [
            '--realpath' => true,
            '--path' => glob(database_path('migrations/{'.implode(',', $patterns).'}.php'), GLOB_BRACE),
        ];
    }

    public function test_index_has_the_ready_columns_actions_and_platform_grade_filter(): void
    {
        $subject = $this->readySubject(['name' => 'العلوم', 'name_en' => 'Science', 'code' => 'HIDDEN-CODE', 'grade_levels' => ['7']]);
        $integerGrade = $this->readySubject(['name' => 'الرياضيات', 'grade_levels' => [7, 10]]);
        $otherGrade = $this->readySubject(['name' => 'الفنون', 'grade_levels' => ['1']]);
        $this->readySubject(['name' => 'التاريخ', 'grade_levels' => null]);
        $school = School::factory()->create(['stage' => 'intermediate']);
        $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar', 'scope.school_id' => $school->id]);

        $url = route('admin.subjects.ready.index');
        $response = $this->get($url)->assertOk();
        preg_match_all('/<th scope="col">([^<]+)<\/th>/', $response->getContent(), $headers);
        $this->assertSame(['المادة', 'الصفوف', 'العمليات'], $headers[1]);

        config(['awwal_plus.sync' => true]);
        (require database_path('migrations/2026_12_09_200000_add_awwal_plus_link_to_subjects.php'))->up();
        $response = $this->get($url)->assertOk()->assertSeeText('لم تُرسل بعد');
        preg_match_all('/<th scope="col">([^<]+)<\/th>/', $response->getContent(), $headers);
        $this->assertSame(['المادة', 'الصفوف', 'الأول بلس', 'العمليات'], $headers[1]);

        config(['awwal_plus.sync' => false]);
        $response = $this->get(route('admin.subjects.ready.index', ['grade' => 7]))->assertOk()
            ->assertSeeText('الصفوف الدراسية')->assertSeeText('كل الصفوف')
            ->assertSee('<option value="7" selected>', false)
            ->assertSeeText($subject->name)->assertSee('<small class="d-block text-muted">Science</small>', false)
            ->assertSeeText($integerGrade->name)->assertDontSeeText($otherGrade->name)
            ->assertDontSeeText('التاريخ')->assertDontSee('HIDDEN-CODE')
            ->assertSee('href="'.route('admin.subjects.ready.edit', $subject).'"', false)
            ->assertSee('href="'.route('admin.subjects.lesson-tree', $subject).'"', false)
            ->assertSee('href="'.route('admin.subjects.domains', $subject).'"', false)
            ->assertSee('action="'.route('admin.subjects.ready.destroy', $subject).'"', false)
            ->assertSee('name="_method" value="DELETE"', false)
            ->assertSeeInOrder(['تعديل', 'تعديل شجرة الدروس', 'المجالات والمعايير', 'حذف']);

        foreach (StandardGrades::options() as $level => $label) {
            $response->assertSee('>'.$label.'</option>', false)->assertSee('<option value="'.$level.'"', false);
        }

        $this->get(route('admin.subjects.ready.index', ['grade' => 12]))->assertOk()
            ->assertSeeText('لا توجد مواد جاهزة بعد')->assertDontSeeText($subject->name);
    }

    public function test_only_super_admin_can_edit_a_ready_subject(): void
    {
        $subject = $this->readySubject(['name' => 'العلوم', 'name_en' => 'Science', 'grade_levels' => ['7'], 'is_active' => false]);
        $school = School::factory()->create(['stage' => 'intermediate']);
        $schoolSubject = Subject::factory()->create(['school_id' => $school->id]);
        $edit = route('admin.subjects.ready.edit', $subject);
        $update = route('admin.subjects.ready.update', $subject);

        $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar', 'scope.school_id' => $school->id]);
        $this->get($edit)->assertOk()->assertSeeText('تعديل مادة جاهزة')
            ->assertSee('action="'.$update.'"', false)->assertSee('name="_method" value="PUT"', false)
            ->assertSee('value="العلوم"', false)->assertSee('value="Science"', false)
            ->assertSee('name="grade_levels[]" value="7" checked', false)
            ->assertSee('name="grade_levels[]" value="12"', false);
        $this->put($update, [
            'name' => 'العلوم العامة', 'name_en' => 'General Science', 'grade_levels' => ['12'], 'certificate_order' => 4,
        ])->assertRedirect(route('admin.subjects.ready.index'))->assertSessionHas('success');

        $subject->refresh();
        $this->assertSame('العلوم العامة', $subject->name);
        $this->assertSame('General Science', $subject->name_en);
        $this->assertSame(['12'], $subject->grade_levels);
        $this->assertSame(4, $subject->certificate_order);
        $this->assertTrue($subject->is_active);
        $this->get(route('admin.subjects.ready.edit', $schoolSubject))->assertNotFound();
        $this->put(route('admin.subjects.ready.update', $schoolSubject), ['name' => 'العلوم'])->assertNotFound();

        $this->actingAs($this->createSchoolAdmin($school));
        $this->get($edit)->assertForbidden();
        $this->put($update, ['name' => 'الفنون'])->assertForbidden();
    }

    public function test_only_super_admin_can_manage_the_ready_subject_content(): void
    {
        $subject = $this->readySubject();
        $school = School::factory()->create();
        $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar', 'scope.school_id' => $school->id]);

        $tree = route('admin.subjects.lesson-tree', $subject);
        $domains = route('admin.subjects.domains', $subject);
        $readyBreadcrumb = 'href="'.route('admin.subjects.ready.index').'">المواد الجاهزة</a>';
        $this->get($tree)->assertOk()->assertSee($readyBreadcrumb, false)
            ->assertSee('href="'.route('admin.subjects.ready.edit', $subject).'"', false);
        $this->get($domains)->assertOk()->assertSee($readyBreadcrumb, false);

        $unitsStore = route('admin.subjects.units.store', $subject);
        $domainsStore = route('admin.subjects.domains.store', $subject);
        $unitData = ['name_ar' => 'الوحدة الأولى'];
        $lessonData = ['name_ar' => 'الدرس الأول'];
        $domainData = ['name' => 'المجال الأول'];
        $this->post($unitsStore, $unitData)->assertRedirect($tree);
        $unit = $subject->units()->sole();
        $lessonsStore = route('admin.subjects.lessons.store', [$subject, $unit]);
        $this->post($lessonsStore, $lessonData)->assertRedirect($tree);
        $this->post($domainsStore, $domainData)->assertRedirect($domains);
        $this->get($tree)->assertOk()->assertSeeText($unitData['name_ar'])->assertSeeText($lessonData['name_ar']);
        $this->get($domains)->assertOk()->assertSeeText($domainData['name']);

        $this->actingAs($this->createSchoolAdmin($school));
        $this->get($tree)->assertNotFound();
        $this->get($domains)->assertNotFound();
        $this->post($unitsStore, $unitData)->assertNotFound();
        $this->post($lessonsStore, $lessonData)->assertNotFound();
        $this->post($domainsStore, $domainData)->assertNotFound();
    }

    public function test_attach_copies_content_and_tops_up_existing_copies(): void
    {
        $template = $this->readySubject();
        $unit = $template->units()->create(['name_ar' => 'الوحدة الأولى', 'name_en' => 'Unit One', 'sort_order' => 3]);
        $lesson = $unit->lessons()->create(['name_ar' => 'الدرس الأول', 'name_en' => 'Lesson One', 'sort_order' => 5]);
        $domain = $template->domains()->create(['name' => 'الأعداد', 'sort_order' => 2]);
        $standard = Standard::create([
            'domain_id' => $domain->id, 'name' => 'الجمع', 'code' => 'ADD', 'sort_order' => 6, 'status' => 'inactive',
        ]);
        Standard::create(['subject_id' => $template->id, 'name' => 'الطرح']);
        $unit->lessons()->create(['name_ar' => 'درس محذوف'])->delete();
        $template->units()->create(['name_ar' => 'وحدة محذوفة'])->delete();
        $template->domains()->create(['name' => 'مجال محذوف'])->delete();
        Standard::create(['subject_id' => $template->id, 'name' => 'معيار محذوف'])->delete();

        $school = School::factory()->create(['stage' => 'intermediate']);
        $this->actingAs($this->createSchoolAdmin($school))->withSession(['locale' => 'ar']);
        $copies = Subject::query()->where('school_id', $school->id)->where('template_subject_id', $template->id);
        $attach = fn () => $this->post(route('admin.subjects.templates.attach'), ['template_ids' => [$template->id]])
            ->assertRedirect(route('admin.subjects.index'));

        $attach()->assertSessionHas('success', __('sprint4.subjects.add_template_success', ['count' => 1], 'ar'));
        $copy = (clone $copies)->sole();
        $copiedUnit = $copy->units()->sole();
        $copiedLesson = $copiedUnit->lessons()->sole();
        $copiedDomain = $copy->domains()->sole();
        $copiedStandards = Standard::where('subject_id', $copy->id)->get()->keyBy('name');
        $this->assertSame($unit->only(['name_ar', 'name_en', 'sort_order']), $copiedUnit->only(['name_ar', 'name_en', 'sort_order']));
        $this->assertSame($lesson->only(['name_ar', 'name_en', 'sort_order']), $copiedLesson->only(['name_ar', 'name_en', 'sort_order']));
        $this->assertSame($domain->only(['name', 'sort_order']), $copiedDomain->only(['name', 'sort_order']));
        $this->assertNotSame($domain->id, $copiedDomain->id);
        $this->assertCount(2, $copiedStandards);
        $this->assertSame($copiedDomain->id, $copiedStandards['الجمع']->domain_id);
        $this->assertSame($standard->only(['code', 'sort_order', 'status']), $copiedStandards['الجمع']->only(['code', 'sort_order', 'status']));
        $this->assertNull($copiedStandards['الطرح']->domain_id);

        $unit->lessons()->create(['name_ar' => 'الدرس الثاني', 'sort_order' => 6]);
        $attach()->assertSessionHas('success', __('sprint4.subjects.add_template_success', ['count' => 0], 'ar'));
        $this->assertSame($copy->id, (clone $copies)->sole()->id);
        $this->assertSame($copiedUnit->id, $copy->units()->sole()->id);
        $this->assertSame(['الدرس الأول', 'الدرس الثاني'], $copiedUnit->lessons()->pluck('name_ar')->all());
        $this->assertSame($copiedDomain->id, $copy->domains()->sole()->id);
        $this->assertSame(2, Standard::where('subject_id', $copy->id)->count());

        $copy->delete();
        $attach()->assertSessionHas('success', __('sprint4.subjects.add_template_success', ['count' => 1], 'ar'));
        $fresh = $copies->sole();
        $this->assertSoftDeleted($copy);
        $this->assertNotSame($copy->id, $fresh->id);
        $this->assertSame(2, $fresh->units()->sole()->lessons()->count());
        $freshDomain = $fresh->domains()->sole();
        $this->assertNotSame($copiedDomain->id, $freshDomain->id);
        $this->assertSame(2, Standard::where('subject_id', $fresh->id)->count());
        $this->assertDatabaseHas('standards', ['subject_id' => $fresh->id, 'domain_id' => $freshDomain->id, 'name' => 'الجمع']);
    }

    private function readySubject(array $attributes = []): Subject
    {
        return Subject::factory()->create($attributes + ['school_id' => null, 'source' => 'viewclass', 'grade_levels' => ['7']]);
    }
}
