<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\Subject;
use App\Modules\Promotion\Support\StandardGrades;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Tests\TestCase;

class SubjectTemplatesStageTest extends TestCase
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
            '2026_04_28_100001_*', '2026_04_28_100002_*', '2026_04_28_100003_*', '2026_05_17_100001_*', '2026_05_17_100002_*', '2026_05_18_120061_*',
            '2026_05_25_120000_su_*', '2026_06_01_120000_create_domains_table', '2026_06_14_300000_*',
            '2026_06_15_500002_qbcore_create_standards_table', '2026_07_09_030000_*', '2026_07_11_*',
            '2026_07_25_000100_*', '2026_12_09_200000_*',
        ];

        return [
            '--realpath' => true,
            '--path' => glob(database_path('migrations/{'.implode(',', $patterns).'}.php'), GLOB_BRACE),
        ];
    }

    public function test_intermediate_school_only_sees_matching_template_grades(): void
    {
        $this->selectSchool('intermediate');
        $primary = $this->createTemplate('مادة ابتدائية فقط', ['1', '2']);

        $this->get(route('admin.subjects.templates.index'))
            ->assertOk()
            ->assertViewHas('total', 0)
            ->assertDontSee($primary->name);

        $mixed = $this->createTemplate('مادة مشتركة', ['7', '10']);
        $general = $this->createTemplate('مادة عامة', []);

        $response = $this->get(route('admin.subjects.templates.index'))
            ->assertOk()
            ->assertSee('الأول المتوسط')
            ->assertSee($general->name)
            ->assertDontSee('الأول الابتدائي')
            ->assertDontSee('الأول الثانوي')
            ->assertDontSee('الصف 1')
            ->assertDontSee($primary->name)
            ->assertViewHas('total', 2);

        $byGrade = $response->viewData('byGrade');
        $this->assertSame([0, 7], array_keys($byGrade));
        $this->assertSame($mixed->id, $byGrade[7][0]->id);
        $this->assertSame(1, substr_count($response->getContent(), $mixed->name));
    }

    public function test_school_without_a_stage_sees_all_grades(): void
    {
        $this->selectSchool(null);
        $grades = array_map('strval', range(1, 12));
        $this->createTemplate('مادة لجميع الصفوف', $grades);

        $response = $this->get(route('admin.subjects.templates.index'))
            ->assertOk()
            ->assertViewHas('total', 1);

        $this->assertSame(range(1, 12), array_keys($response->viewData('byGrade')));
        foreach (StandardGrades::options() as $label) {
            $response->assertSee($label);
        }
    }

    public function test_attach_copies_only_matching_grades_and_keeps_ungraded_templates(): void
    {
        $school = $this->selectSchool('intermediate');
        $mixed = $this->createTemplate('مادة مشتركة', ['7', '10']);
        $primary = $this->createTemplate('مادة ابتدائية فقط', ['1']);
        $general = $this->createTemplate('مادة عامة', []);

        $this->post(route('admin.subjects.templates.attach'), [
            'template_ids' => [$mixed->id, $primary->id, $general->id],
        ])->assertRedirect(route('admin.subjects.index'));

        $copies = Subject::where('school_id', $school->id)->get()->keyBy('template_subject_id');
        $this->assertCount(2, $copies);
        $this->assertSame(['7'], $copies->get($mixed->id)?->grade_levels);
        $this->assertSame([], $copies->get($general->id)?->grade_levels);
        $this->assertFalse($copies->has($primary->id));
    }

    private function selectSchool(?string $stage): School
    {
        $school = School::factory()->create(['stage' => $stage]);
        $this->actingAs($this->createSuperAdmin())->withSession(['scope.school_id' => $school->id]);
        app()->setLocale('ar');

        return $school;
    }

    private function createTemplate(string $name, array $grades): Subject
    {
        return Subject::factory()->create([
            'name' => $name,
            'school_id' => null,
            'source' => 'viewclass',
            'grade_levels' => $grades,
        ]);
    }
}
