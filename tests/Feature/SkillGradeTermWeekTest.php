<?php

namespace Tests\Feature;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Permission;
use App\Models\School;
use App\Models\StudyWeek;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;

class SkillGradeTermWeekTest extends AwwalPlusPermissionsTest
{
    private function term(School $school, string $name): AcademicTerm
    {
        $year = AcademicYear::create(['school_id' => $school->id, 'name' => '1447', 'start_date' => '2025-09-01', 'end_date' => '2026-06-30']);

        return AcademicTerm::create(['academic_year_id' => $year->id, 'name' => $name]);
    }

    private function week(AcademicTerm $t, string $name): StudyWeek
    {
        return StudyWeek::create(['academic_term_id' => $t->id, 'name' => $name, 'sort_order' => 1, 'start_date' => '2025-09-01', 'end_date' => '2025-09-07']);
    }

    public function test_skill_saves_grade_term_week_and_validates_scope(): void
    {
        $school = School::factory()->create();
        $admin = $this->createSchoolAdmin($school);
        $term = $this->term($school, 'الفصل الأول');
        $other = $this->term($school, 'الفصل الثاني');
        $week = $this->week($term, 'الأسبوع الأول');
        $foreign = $this->term(School::factory()->create(), 'فصل غريب');
        $role = $admin->roles()->firstOrFail();
        foreach (['create', 'edit'] as $a) {
            $p = Permission::firstOrCreate(['slug' => 'skills.'.$a], ['name' => 'skills.'.$a, 'group' => 'skills']);
            $role->permissions()->syncWithoutDetaching([$p->id]);
        }
        $this->actingAs($admin);

        $this->get(route('admin.qb.skills.create'))->assertOk()->assertSee('name="grade_level"', false)->assertDontSee('فصل غريب');
        $this->getJson(route('admin.qb.skills.weeks', $term->id))->assertOk()->assertJsonPath('weeks.0.name', 'الأسبوع الأول');
        $this->getJson(route('admin.qb.skills.weeks', $foreign->id))->assertForbidden();

        $subject = Subject::factory()->create(['school_id' => $school->id, 'grade_levels' => [4, 5]]);
        $this->get(route('admin.qb.skills.create'))->assertDontSee('مهارة الدرس')->assertDontSee('نوع المهارة')->assertDontSee('مهارة قدرات')->assertDontSee('مهارة تحصيلي');
        $this->post(route('admin.qb.skills.store'), ['name' => 'س', 'status' => 'active', 'subject_id' => $subject->id, 'grade_level' => 9])->assertSessionHasErrors('grade_level');
        $base = ['name' => 'مهارة', 'status' => 'active', 'subject_id' => $subject->id, 'grade_level' => 4];
        $this->post(route('admin.qb.skills.store'), $base + ['semester_id' => $foreign->id])->assertSessionHasErrors('semester_id');
        $this->post(route('admin.qb.skills.store'), $base + ['semester_id' => $other->id, 'week_id' => $week->id])->assertSessionHasErrors('week_id');
        $this->post(route('admin.qb.skills.store'), $base + ['semester_id' => $term->id, 'week_id' => $week->id])->assertSessionHasNoErrors();

        $skill = Skill::latest('id')->firstOrFail();
        $this->assertSame([4, $term->id, $week->id], [(int) $skill->grade_level, $skill->semester_id, $skill->week_id]);
        $this->get(route('admin.qb.skills.edit', $skill->id))->assertOk()->assertSee('الأسبوع الأول');
        $this->get(route('admin.qb.skills.index'))->assertOk()->assertSeeInOrder(['المادة', 'الصف الدراسي', 'الفصل الدراسي', 'الأسبوع', 'اسم المهارة', 'الحالة', 'العمليات'])->assertSee('الرابع الابتدائي');
    }

    public function test_skill_import_template_creates_skill_with_grade_and_week_in_the_selected_term(): void
    {
        $school = School::factory()->create();
        $admin = $this->createSchoolAdmin($school);
        $permission = Permission::firstOrCreate(['slug' => 'skills.import'], ['name' => 'skills.import', 'group' => 'skills']);
        $admin->roles()->firstOrFail()->permissions()->syncWithoutDetaching([$permission->id]);
        $this->actingAs($admin);

        $subject = Subject::factory()->create(['school_id' => $school->id, 'name' => 'اللغة العربية', 'grade_levels' => [1]]);
        $term = $this->term($school, 'الفصل الأول');
        $week = $this->week($term, 'الأسبوع الأول');
        $this->week($this->term($school, 'الفصل الثاني'), 'الأسبوع الأول');

        $download = $this->get(route('admin.qb.skills.import.template'))->assertOk()->assertDownload('skills_import_template.xlsx');
        $path = $download->baseResponse->getFile()->getPathname();
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
            $this->assertSame(['skill_name', 'subject', 'grade', 'semester', 'week', 'status'], $sheet->toArray()[0]);
            $preview = $this->post(route('admin.qb.skills.import.preview'), [
                'file' => new UploadedFile($path, 'skills_import_template.xlsx', test: true),
            ])->assertOk()->assertViewHas('batch', fn ($batch) => $batch->valid_rows === 1);

            $this->post(route('admin.qb.skills.import.confirm', $preview->viewData('batch')->id))
                ->assertRedirect(route('admin.qb.skills.index'));
        } finally {
            unlink($path);
        }

        $this->assertDatabaseHas('skills', [
            'school_id' => $school->id,
            'name' => 'قراءة الكلمات',
            'subject_id' => $subject->id,
            'grade_level' => 1,
            'semester_id' => $term->id,
            'week_id' => $week->id,
            'status' => 'active',
        ]);
    }
}
