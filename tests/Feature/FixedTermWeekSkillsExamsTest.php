<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\ClassRoom;
use App\Models\Exam;
use App\Models\Permission;
use App\Models\School;
use App\Models\Section;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class FixedTermWeekSkillsExamsTest extends TestCase
{
    use BuildsAwwalPlusFixtures {
        refreshDatabase as private refreshFixtureDatabase;
    }

    public function refreshDatabase(): void
    {
        config(['academic_calendar.fixed_terms_weeks' => true]);
        $this->refreshFixtureDatabase();
    }

    private function signInForSkills(School $school): void
    {
        $admin = $this->createSchoolAdmin($school);
        foreach (['view', 'create', 'edit', 'import'] as $action) {
            $slug = 'skills.'.$action;
            $permission = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'skills']);
            $admin->roles()->firstOrFail()->permissions()->syncWithoutDetaching([$permission->id]);
        }
        $this->actingAs($admin);
    }

    public function test_skills_save_and_filter_fixed_terms_and_weeks(): void
    {
        $school = School::factory()->create();
        $this->signInForSkills($school);
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $routes = 'admin.qb.skills.';
        $payload = ['name' => 'مهارة مستقلة', 'status' => 'active', 'subject_id' => $subject->id];

        $this->get(route($routes.'create'))->assertOk()
            ->assertSee('name="term_number"', false)->assertSee('name="week_number"', false)
            ->assertSee('الأسبوع 19')->assertDontSee('الفصل الثالث')->assertDontSee('data-weeks-url', false);
        $this->post(route($routes.'store'), $payload + ['term_number' => 3, 'week_number' => 20])
            ->assertSessionHasErrors(['term_number', 'week_number']);
        $this->post(route($routes.'store'), $payload + ['week_number' => 19, 'semester_id' => 999, 'week_id' => 999])
            ->assertSessionHasNoErrors();
        $skill = Skill::sole();
        $this->assertSame([null, 19, null, null], [$skill->term_number, $skill->week_number, $skill->semester_id, $skill->week_id]);

        $update = route($routes.'update', $skill->id);
        $this->put($update, $payload + ['term_number' => 3, 'week_number' => 20])
            ->assertSessionHasErrors(['term_number', 'week_number']);
        $this->put($update, $payload + ['term_number' => 2, 'week_number' => 4])->assertSessionHasNoErrors();
        $skill->refresh();
        $this->assertSame([2, 4, null, null], [$skill->term_number, $skill->week_number, $skill->semester_id, $skill->week_id]);

        $legacy = Skill::create(['name' => 'مهارة الفصل الثالث', 'subject_id' => $subject->id, 'school_id' => $school->id,
            'term_number' => 3, 'week_number' => 4, 'status' => 'active']);
        $this->get(route($routes.'edit', $legacy->id))->assertOk()->assertSee('الفصل الثالث');
        $this->put(route($routes.'update', $legacy->id), array_replace($payload, ['name' => $legacy->name, 'term_number' => 3]))
            ->assertSessionHasNoErrors();
        $this->assertSame(3, $legacy->fresh()->term_number);

        $this->get(route($routes.'index', ['term_number' => 2, 'week_number' => 4]))->assertOk()
            ->assertViewHas('skills', fn ($skills) => $skills->getCollection()->modelKeys() === [$skill->id])
            ->assertSee('<td>الفصل الثاني</td>', false)->assertSee('<td>الأسبوع 4</td>', false);
        $this->get(route($routes.'index', ['term_number' => 2, 'week_number' => 19]))->assertOk()
            ->assertViewHas('skills', fn ($skills) => $skills->total() === 0);
    }

    public function test_skills_import_accepts_fixed_labels_and_bare_numbers(): void
    {
        $school = School::factory()->create();
        $this->signInForSkills($school);
        $subject = Subject::factory()->create(['school_id' => $school->id, 'name' => 'الرياضيات', 'grade_levels' => [3]]);

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['skill_name', 'subject', 'grade', 'semester', 'week', 'status'],
            ['مهارة رقمية', $subject->name, 3, 2, 19, 'active'],
            ['مهارة بالاسم', $subject->name, 3, 'الفصل الدراسي الأول', 'الأسبوع 4', 'active'],
            ['مهارة الفصل الثالث', $subject->name, 3, 'الفصل الدراسي الثالث', 1, 'active'],
            ['مهارة أسبوع غير صالح', $subject->name, 3, 1, 20, 'active'],
        ]);
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $file = UploadedFile::fake()->createWithContent('skills.xlsx', ob_get_clean());

        $route = 'admin.qb.skills.import.';
        $preview = $this->post(route($route.'preview'), ['file' => $file])->assertOk()
            ->assertViewHas('batch', fn ($batch) => $batch->valid_rows === 2 && $batch->invalid_rows === 2);
        $this->post(route($route.'confirm', $preview->viewData('batch')->id))->assertSessionHasNoErrors();
        $this->assertSame(2, Skill::count());
        $this->assertDatabaseHas('skills', ['name' => 'مهارة رقمية', 'term_number' => 2, 'week_number' => 19, 'semester_id' => null, 'week_id' => null]);
        $this->assertDatabaseHas('skills', ['name' => 'مهارة بالاسم', 'term_number' => 1, 'week_number' => 4, 'semester_id' => null, 'week_id' => null]);
    }

    public function test_question_import_matches_skills_by_fixed_week_and_accepts_bare_week_numbers(): void
    {
        Storage::fake('local');
        $school = School::factory()->create();
        $this->actingAs($this->createSchoolAdmin($school));
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $bank = $this->bank($school, ['term_number' => 1]);
        $bank->subjects()->attach($subject);
        $skillData = ['name' => 'مهارة', 'subject_id' => $subject->id, 'term_number' => 1, 'status' => 'active'];
        $skill = Skill::create($skillData + ['week_number' => 3]);
        Skill::create($skillData + ['week_number' => 5]);
        $file = UploadedFile::fake()->createWithContent('questions.csv',
            "question_type,question_text,week,skill\nessay,سؤال مقبول,3,مهارة\nessay,سؤال في أسبوع غير صالح,20,\n");

        $route = 'admin.question-banks.questions.import.';
        $preview = $this->post(route($route.'preview', $bank), ['file' => $file])->assertOk();
        $this->assertSame('invalid', $preview->viewData('rows')[1]['status']);
        $this->post(route($route.'execute', [$bank, $preview->viewData('batch')->id]))->assertOk()
            ->assertViewHas('result', fn ($result) => $result->imported === 1);
        $question = $bank->questions()->sole();
        $this->assertSame([3, null, $skill->id], [$question->week_number, $question->week_id, $question->skill_id]);
    }

    public function test_exam_uses_its_schools_current_year_on_create_and_keeps_the_year_on_edit(): void
    {
        $school = School::factory()->create();
        $this->actingAs($this->createSchoolAdmin($school));
        $oldYear = AcademicYear::factory()->for($school)->create(['is_current' => false]);
        $year = AcademicYear::factory()->for($school)->create();
        $class = ClassRoom::factory()->for(Section::factory()->for($school))->create(['academic_year_id' => $oldYear->id]);
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $payload = ['title' => 'اختبار الفصل', 'subject_id' => $subject->id, 'class_id' => $class->id, 'grade_level' => 3,
            'type' => 'quiz', 'total_marks' => 10, 'attempts_allowed' => 1, 'max_exit_attempts' => 3, 'pass_percentage' => 60];

        $this->get(route('admin.exams.create'))->assertOk()->assertSee('name="term_number"', false)
            ->assertSee('الفصل الأول')->assertSee('الفصل الثاني')->assertDontSee('الفصل الثالث');
        $this->post(route('admin.exams.store'), $payload)->assertSessionHasErrors('term_number');
        $this->post(route('admin.exams.store'), $payload + ['term_number' => 3])->assertSessionHasErrors('term_number');
        $this->post(route('admin.exams.store'), $payload + ['term_number' => 2, 'semester_id' => 999])->assertSessionHasNoErrors();
        $exam = Exam::sole();
        $this->assertEquals([$year->id, 2, null], [$exam->academic_year_id, $exam->term_number, $exam->semester_id]);

        $year->update(['is_current' => false]);
        AcademicYear::factory()->create();
        $this->post(route('admin.exams.store'), $payload + ['term_number' => 1])
            ->assertSessionHasErrors(['term_number' => 'لا يوجد عام دراسي حالي لهذه المدرسة.']);
        $this->assertSame(1, Exam::count());

        $update = route('admin.exams.update', $exam);
        $this->put($update, $payload + ['term_number' => 3])->assertSessionHasErrors('term_number');
        $this->put($update, $payload + ['term_number' => 1])->assertSessionHasNoErrors();
        $this->assertEquals([$year->id, 1, null], [$exam->fresh()->academic_year_id, $exam->fresh()->term_number, $exam->fresh()->semester_id]);

        $exam->update(['term_number' => 3]);
        $this->get(route('admin.exams.edit', $exam))->assertOk()
            ->assertSee('<option value="3" selected>الفصل الثالث</option>', false);
        $this->put($update, $payload + ['term_number' => 3])->assertSessionHasNoErrors();
        $this->assertSame(3, $exam->fresh()->term_number);

        $year->update(['is_current' => true]);
        $this->actingAs($this->createSuperAdmin())->post(route('admin.exams.store'), $payload + ['term_number' => 1])
            ->assertSessionHasNoErrors();
        $this->assertEquals($year->id, Exam::latest('id')->firstOrFail()->academic_year_id);
    }

    public function test_exam_picker_matches_fixed_terms_and_only_picks_selected_fixed_weeks(): void
    {
        $school = School::factory()->create();
        $admin = $this->createSchoolAdmin($school);
        $this->actingAs($admin);
        $year = AcademicYear::factory()->for($school)->create();
        $class = ClassRoom::factory()->for(Section::factory()->for($school))->create(['academic_year_id' => $year->id]);
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $exam = Exam::factory()->create(['academic_year_id' => $year->id, 'class_id' => $class->id,
            'subject_id' => $subject->id, 'teacher_id' => $admin->id, 'term_number' => 1, 'grade_level' => 3]);
        $matched = $this->bank($school, ['name_ar' => 'بنك مطابق', 'term_number' => 1, 'grade_level' => 3]);
        $other = $this->bank($school, ['name_ar' => 'بنك فصل مختلف', 'term_number' => 2, 'grade_level' => 3]);
        $unclassified = $this->bank($school, ['name_ar' => 'بنك عام', 'grade_level' => 3]);
        $approved = ['status' => 'approved', 'difficulty' => 1];
        $selected = $this->question($matched, $admin, $approved + ['week_number' => 3]);
        $this->question($matched, $admin, $approved + ['week_number' => 4]);
        $this->question($matched, $admin, $approved);
        $general = $this->question($unclassified, $admin, $approved + ['week_number' => 19]);
        $this->question($unclassified, $admin, $approved + ['week_number' => 3]);

        $this->get(route('admin.exams.questions.bank-picker', $exam))->assertOk()
            ->assertSee('بنك مطابق')->assertSee('<small class="text-muted d-block">الثالث الابتدائي · الفصل الأول</small>', false)->assertSee('بنك عام')->assertDontSee('بنك فصل مختلف')
            ->assertSee('الأسبوع 19')->assertViewHas('levelCounts', fn ($counts) => (int) $counts[$matched->id]->where('week', 3)->where('level', 1)->sum('total') === 1);
        $pick = route('admin.exams.questions.add-from-bank', $exam);
        $counts = ['count' => 10, 'easy' => 100, 'medium' => 0, 'hard' => 0];
        $this->post($pick, $counts + ['bank_ids' => [$matched->id], 'weeks' => [$matched->id => [20]]])
            ->assertSessionHasErrors('weeks.'.$matched->id.'.0');
        $this->post($pick, $counts + ['bank_ids' => [$other->id]])->assertSessionHasErrors('bank_ids');
        $this->post($pick, $counts + ['bank_ids' => [$matched->id, $unclassified->id],
            'weeks' => [$matched->id => [3], $unclassified->id => [19]]])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$selected->id, $general->id], $exam->questions()->pluck('source_bank_question_id')->all());
    }
}
