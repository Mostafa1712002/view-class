<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Exam;
use App\Models\QuestionBank;
use App\Models\School;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class FixedTermWeekBanksTest extends TestCase
{
    use BuildsAwwalPlusFixtures {
        refreshDatabase as private refreshFixtureDatabase;
    }

    public function refreshDatabase(): void
    {
        config(['academic_calendar.fixed_terms_weeks' => true]);
        $this->refreshFixtureDatabase();
    }

    public function test_migration_backfills_dated_records_and_can_run_again(): void
    {
        $migration = require database_path('migrations/2026_12_09_100000_add_fixed_term_week_columns.php');
        $migration->down();
        config(['academic_calendar.fixed_terms_weeks' => false]);
        $this->assertFalse($migration->shouldRun());
        $migration->up();
        $this->assertFalse(Schema::hasColumn('question_banks', 'term_number'));

        $school = School::factory()->create();
        $admin = $this->createSchoolAdmin($school);
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $year = AcademicYear::factory()->for($school)->create();
        $term = $year->terms()->create(['name' => 'الفصل الدراسي الثالث', 'sort_order' => 1]);
        $week = $term->weeks()->create([
            'name' => 'الأسبوع 7', 'sort_order' => 0, 'start_date' => '2026-10-01', 'end_date' => '2026-10-07',
        ]);
        $datedTerm = ['semester_id' => $term->id];
        $datedWeek = ['week_id' => $week->id];
        $bank = $this->bank($school, $datedTerm);
        $question = $this->question($bank, $admin, $datedTerm + $datedWeek);
        $inherited = $this->question($bank, $admin);
        $skill = Skill::create($datedTerm + $datedWeek + ['name' => 'مهارة قديمة', 'subject_id' => $subject->id]);
        $exam = Exam::factory()->create($datedTerm + [
            'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'teacher_id' => $admin->id,
        ]);

        config(['academic_calendar.fixed_terms_weeks' => true]);
        $this->assertTrue($migration->shouldRun());
        $migration->up();
        $migration->up();

        foreach ([$bank, $question, $skill, $exam] as $model) {
            $model->refresh();
            $this->assertSame(3, $model->term_number);
            $this->assertSame($term->id, $model->semester_id);
            $this->assertSame('الفصل الثالث', $model->termLabel());
        }
        foreach ([$question, $skill] as $model) {
            $this->assertSame(7, $model->week_number);
            $this->assertSame($week->id, $model->week_id);
        }
        $this->assertNull($inherited->fresh()->term_number);
        $this->assertSame(3, $inherited->fresh()->effectiveTermNumber());
    }

    public function test_fixed_bank_forms_write_and_filter_terms_and_preserve_an_existing_third_term(): void
    {
        $school = School::factory()->create();
        $this->actingAs($this->createSchoolAdmin($school));
        $subject = Subject::factory()->create(['school_id' => $school->id, 'name' => 'الرياضيات']);
        $route = 'admin.question-banks.';
        $base = ['visibility' => 'private', 'status' => 'active', 'subject_id' => $subject->id, 'grade_level' => 3];

        foreach (['create', 'batch.create'] as $name) {
            $this->get(route($route.$name))->assertOk()->assertSee('name="term_number"', false)
                ->assertSee('الفصل الأول')->assertSee('الفصل الثاني')
                ->assertDontSee('الفصل الثالث');
        }
        $this->post(route($route.'store'), $base)->assertSessionHasErrors('term_number');
        $this->post(route($route.'store'), $base + ['term_number' => 3])->assertSessionHasErrors('term_number');
        $this->post(route($route.'store'), $base + ['term_number' => 1, 'semester_id' => 999])->assertSessionHasNoErrors();
        $bank = QuestionBank::sole();
        $this->assertSame(1, $bank->term_number);
        $this->assertNull($bank->semester_id);

        $batch = $base + ['subject_ids' => [$subject->id]];
        $this->post(route($route.'batch.store'), $batch + ['term_number' => 1])->assertSessionHasNoErrors();
        $this->assertSame(1, QuestionBank::count());
        $this->post(route($route.'batch.store'), $batch + ['term_number' => 2])->assertSessionHasNoErrors();
        $this->assertSame(2, QuestionBank::count());

        $legacy = $this->bank($school, ['name_ar' => 'بنك الفصل الثالث', 'term_number' => 3]);
        $this->get(route($route.'edit', $legacy))->assertOk()
            ->assertSee('<option value="3" selected>الفصل الثالث</option>', false);
        $this->put(route($route.'update', $legacy), $base + ['term_number' => 3, 'name_ar' => $legacy->name_ar])
            ->assertSessionHasNoErrors();
        $this->put(route($route.'update', $bank), $base + ['term_number' => 3, 'name_ar' => $bank->name_ar])
            ->assertSessionHasErrors('term_number');

        $this->get(route($route.'index', ['term_number' => 1]))->assertOk()
            ->assertViewHas('banks', fn ($banks) => $banks->getCollection()->modelKeys() === [$bank->id]);
        $this->get(route($route.'index'))->assertOk()->assertSee('الفصل الثالث');
    }

    public function test_owner_bank_tab_omits_school_and_creator_columns(): void
    {
        $school = School::factory()->create();
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin)->withSession(['locale' => 'ar']);
        $this->bank(null, ['name_ar' => 'بنك الأول', 'is_owner_bank' => true, 'visibility' => 'public']);
        $this->bank($school, ['name_ar' => 'بنك عام', 'visibility' => 'public', 'created_by' => $admin->id]);

        $owner = $this->get(route('admin.question-banks.index', ['tab' => 'owner']))->assertOk()->assertSee('بنك الأول');
        $general = $this->get(route('admin.question-banks.index', ['tab' => 'general']))->assertOk()->assertSee('بنك عام');

        foreach (['المدرسة المنشئة', 'منشئ المحتوى'] as $label) {
            $owner->assertDontSee("<th>$label</th>", false)->assertDontSee("data-label=\"$label\"", false);
            $general->assertSee("<th>$label</th>", false)->assertSee("data-label=\"$label\"", false);
        }
    }

    public function test_fixed_question_weeks_validate_skills_and_filter_questions(): void
    {
        $school = School::factory()->create();
        $this->actingAs($this->createSchoolAdmin($school));
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $bank = $this->bank($school, ['term_number' => 1, 'grade_level' => 3]);
        $bank->subjects()->attach($subject);
        $baseSkill = ['subject_id' => $subject->id, 'status' => 'active'];
        $specific = Skill::create($baseSkill + ['name' => 'مهارة الأسبوع', 'term_number' => 1, 'week_number' => 2]);
        $general = Skill::create($baseSkill + ['name' => 'مهارة عامة']);
        $otherTerm = Skill::create($baseSkill + ['name' => 'مهارة فصل آخر', 'term_number' => 2, 'week_number' => 2]);
        $routes = 'admin.question-banks.questions.';

        $noTerm = $this->bank($school);
        $this->get(route($routes.'create', $noTerm))->assertOk()->assertSee('name="week_number"', false)
            ->assertSee('الأسبوع 19')->assertDontSee('حدّد الفصل الدراسي للبنك أولًا');
        $store = route($routes.'store', $bank);
        $payload = ['type' => 'essay', 'body_ar' => 'نص السؤال'];
        $this->post($store, $payload + ['week_number' => 20])->assertSessionHasErrors('week_number');
        $this->post($store, $payload + ['week_number' => 3, 'skill_id' => $specific->id])->assertSessionHasErrors('skill_id');
        $this->post($store, $payload + ['week_number' => 2, 'skill_id' => $otherTerm->id])->assertSessionHasErrors('skill_id');
        $this->post($store, $payload + ['week_number' => 2, 'skill_id' => $specific->id, 'week_id' => 999])
            ->assertSessionHasNoErrors();
        $question = $bank->questions()->sole();
        $this->assertSame(2, $question->week_number);
        $this->assertNull($question->week_id);

        $this->put(route($routes.'update', [$bank, $question]), $payload + ['week_number' => 4, 'skill_id' => $general->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(4, $question->fresh()->week_number);
        $this->assertSame($general->id, $question->fresh()->skill_id);

        $this->get(route($routes.'index', [$bank, 'week_number' => 4, 'skill_id' => $general->id]))->assertOk()
            ->assertViewHas('questions', fn ($questions) => $questions->total() === 1)->assertSee('الأسبوع 4');
        $this->get(route($routes.'index', [$bank, 'week_number' => 2]))->assertOk()
            ->assertViewHas('questions', fn ($questions) => $questions->total() === 0);
    }

    public function test_question_import_writes_the_fixed_week_with_a_weekless_skill(): void
    {
        Storage::fake('local');
        $school = School::factory()->create();
        $this->actingAs($this->createSchoolAdmin($school));
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $bank = $this->bank($school, ['term_number' => 2]);
        $bank->subjects()->attach($subject);
        $skill = Skill::create(['subject_id' => $subject->id, 'name' => 'مهارة عامة', 'status' => 'active']);
        $routes = 'admin.question-banks.questions.import.';
        $file = UploadedFile::fake()->createWithContent('questions.csv',
            "question_type,question_text,week,skill\nessay,نص السؤال,الأسبوع 9,مهارة عامة\n");

        $preview = $this->post(route($routes.'preview', $bank), ['file' => $file])->assertOk();
        $this->assertSame(9, $preview->viewData('rows')[0]['week_number']);
        $this->post(route($routes.'execute', [$bank, $preview->viewData('batch')->id]))
            ->assertOk()->assertViewHas('result', fn ($result) => $result->imported === 1);
        $question = $bank->questions()->sole();
        $this->assertSame([9, null, $skill->id], [$question->week_number, $question->week_id, $question->skill_id]);
    }

    public function test_owner_review_filters_and_compares_effective_term_numbers(): void
    {
        $reviewer = $this->createTeacher();
        $reviewer->update(['is_awwal_plus_reviewer' => true]);
        $school = School::factory()->create();
        $bank = $this->bank($school, ['term_number' => 1, 'grade_level' => 5]);
        $owner = $this->bank(null, ['is_owner_bank' => true, 'visibility' => 'public', 'term_number' => 1]);
        $creator = $this->createSuperAdmin();
        $first = $this->question($bank, $creator, ['body_ar' => 'سؤال يتبع فصل البنك']);
        $second = $this->question($bank, $creator, ['body_ar' => 'سؤال في فصل مختلف', 'term_number' => 2]);
        $route = 'admin.question-banks.owner-review';

        $this->actingAs($reviewer)->get(route($route, ['term' => 1]))->assertOk()
            ->assertSee('<td>الفصل الأول</td>', false)
            ->assertSee('سؤال يتبع فصل البنك')->assertDontSee('سؤال في فصل مختلف');
        $this->get(route($route, ['term' => 2]))->assertOk()
            ->assertSee('<td>الفصل الثاني</td>', false)
            ->assertSee('سؤال في فصل مختلف')->assertDontSee('سؤال يتبع فصل البنك');

        $this->post(route($route.'.copy'), ['destination_bank_id' => $owner->id, 'question_ids' => [$first->id, $second->id]])
            ->assertSessionHasErrors('question_ids');
        $this->assertSame(0, $owner->questions()->count());
    }
}
