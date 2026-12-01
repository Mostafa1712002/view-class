<?php

namespace Tests\Feature;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\BankQuestion;
use App\Models\Permission;
use App\Models\QuestionBank;
use App\Models\School;
use App\Models\StudyWeek;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class QuestionWeekSkillTest extends AwwalPlusPermissionsTest
{
    public function test_question_saves_week_and_skill_of_bank_and_rejects_foreign_ones(): void
    {
        $school = School::factory()->create();
        $admin = $this->createSchoolAdmin($school);
        $role = $admin->roles()->firstOrFail();
        foreach (['create', 'edit', 'view'] as $a) {
            $p = Permission::firstOrCreate(['slug' => 'question_banks.'.$a], ['name' => 'question_banks.'.$a, 'group' => 'question_banks']);
            $role->permissions()->syncWithoutDetaching([$p->id]);
        }
        $year = AcademicYear::create(['school_id' => $school->id, 'name' => '1447', 'start_date' => '2025-09-01', 'end_date' => '2026-06-30']);
        $term = AcademicTerm::create(['academic_year_id' => $year->id, 'name' => 'الأول']);
        $otherTerm = AcademicTerm::create(['academic_year_id' => $year->id, 'name' => 'الثاني']);
        $week = StudyWeek::create(['academic_term_id' => $term->id, 'name' => 'أسبوع البداية', 'sort_order' => 1, 'start_date' => '2025-09-01', 'end_date' => '2025-09-07']);
        $nextWeek = StudyWeek::create(['academic_term_id' => $term->id, 'name' => 'أسبوع آخر', 'sort_order' => 2, 'start_date' => '2025-09-08', 'end_date' => '2025-09-14']);
        $foreignWeek = StudyWeek::create(['academic_term_id' => $otherTerm->id, 'name' => 'أسبوع غريب', 'sort_order' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-01-07']);
        $subject = Subject::factory()->create(['school_id' => $school->id, 'name' => 'الرياضيات']);
        $other = Subject::factory()->create(['school_id' => $school->id, 'name' => 'العلوم']);
        $skill = Skill::create(['school_id' => $school->id, 'name' => 'مهارة المادة', 'subject_id' => $subject->id, 'skill_type' => 'normal', 'status' => 'active', 'week_id' => $week->id]);
        $foreignSkill = Skill::create(['school_id' => $school->id, 'name' => 'مهارة مادة أخرى', 'subject_id' => $other->id, 'skill_type' => 'normal', 'status' => 'active', 'week_id' => $week->id]);
        $bank = QuestionBank::create(['school_id' => $school->id, 'name_ar' => 'بنك', 'visibility' => 'private', 'semester_id' => $term->id, 'grade_level' => 3]);
        $bank->subjects()->attach($subject->id);
        $noTerm = QuestionBank::create(['school_id' => $school->id, 'name_ar' => 'بنك بلا فصل', 'visibility' => 'private']);
        $this->actingAs($admin);

        foreach (['mcq', 'essay'] as $type) {
            $form = $this->get(route('admin.question-banks.questions.create', [$bank->id, 'type' => $type]))->assertOk()
                ->assertSee('name="week_id"', false)->assertSee('أسبوع البداية')->assertSee($this->esc('مهارة المادة'), false)
                ->assertDontSee('name="body_en"', false)
                ->assertDontSee('أسبوع غريب')->assertDontSee($this->esc('مهارة مادة أخرى'), false)->assertDontSee('الربط بالدرس')->assertDontSee('name="is_full_image_question"', false);
            $this->assertMatchesRegularExpression('/<select name="skill_id"[^>]*\bdisabled>\s*<\/select>/', $form->getContent());
        }
        $this->get(route('admin.question-banks.questions.create', [$noTerm->id, 'type' => 'mcq']))->assertOk()->assertSee('حدّد الفصل الدراسي للبنك أولًا');

        $base = ['type' => 'essay', 'body_ar' => 'سؤال'];
        $this->post(route('admin.question-banks.questions.store', $bank->id), $base + ['week_id' => $foreignWeek->id])->assertSessionHasErrors('week_id');
        $store = route('admin.question-banks.questions.store', $bank->id);
        foreach ([['skill_id' => $skill->id], ['week_id' => $nextWeek->id, 'skill_id' => $skill->id], ['week_id' => $week->id, 'skill_id' => $foreignSkill->id]] as $classification) {
            $this->post($store, $base + $classification)->assertSessionHasErrors('skill_id');
        }
        $this->post($store, $base + ['week_id' => $week->id, 'skill_id' => $skill->id, 'body_en' => 'Discarded'])->assertSessionHasNoErrors();

        $q = BankQuestion::latest('id')->firstOrFail();
        $this->assertNull($q->body_en);
        $this->assertSame([$week->id, $skill->id], [(int) $q->week_id, (int) $q->skill_id]);

        $lesson = \App\Models\SubjectLesson::create(['unit_id' => \App\Models\SubjectUnit::create(['subject_id' => $subject->id, 'name_ar' => 'و'])->id, 'name_ar' => 'د']);
        $q->update(['lesson_id' => $lesson->id, 'body_en' => 'Legacy text']);
        $this->put(route('admin.question-banks.questions.update', [$bank->id, $q->id]), $base + ['week_id' => $week->id, 'skill_id' => $skill->id])->assertSessionHasNoErrors();
        $this->assertSame($lesson->id, (int) $q->fresh()->lesson_id); // old lesson link untouched
        $this->assertSame('Legacy text', $q->fresh()->body_en);
        $this->get(route('admin.question-banks.questions.edit', [$bank->id, $q->id]))->assertOk()
            ->assertSee('<option value="'.$skill->id.'" selected>مهارة المادة</option>', false);

        $index = route('admin.question-banks.questions.index', [$bank->id, 'week_id' => $week->id, 'skill_id' => $skill->id, 'created_by' => $admin->id]);
        $this->get($index)->assertOk()->assertSee('مهارة المادة')->assertSee($admin->name)
            ->assertViewHas('questions', fn ($questions) => $questions->total() === 1);
        $unfiltered = $this->get(route('admin.question-banks.questions.index', $bank->id))->assertOk();
        $this->assertMatchesRegularExpression('/<select name="skill_id"[^>]*\bdisabled>\s*<\/select>/', $unfiltered->getContent());
        $this->get(route('admin.question-banks.questions.index', [$bank->id, 'week_id' => $foreignWeek->id]))
            ->assertOk()->assertViewHas('questions', fn ($questions) => $questions->total() === 0);
        $this->get(route('admin.question-banks.questions.index', [$bank->id, 'week_id' => $nextWeek->id, 'skill_id' => $skill->id]))
            ->assertUnprocessable();

        Storage::fake('public');
        $this->post($store, ['type' => 'essay', 'question_content_type' => 'text', 'body_en' => 'English only'])
            ->assertSessionHasErrors(['body_ar' => __('questions.errors.body_ar_required')])
            ->assertSessionDoesntHaveErrors('attachment');
        $image = ['type' => 'essay', 'question_content_type' => 'image'];
        $this->post($store, $image)->assertSessionHasErrors(['question_code', 'attachment']);
        $this->post($store, ['type' => 'essay', 'question_content_type' => 'mixed'])
            ->assertSessionHasErrors(['body_ar', 'attachment'])->assertSessionDoesntHaveErrors('question_code');
        $this->post($store, $base + ['question_content_type' => 'mixed'])
            ->assertSessionHasErrors('attachment')->assertSessionDoesntHaveErrors('body_ar');
        $this->post($store, ['type' => 'essay', 'question_content_type' => 'mixed', 'attachment' => UploadedFile::fake()->image('mixed.png')])
            ->assertSessionHasErrors('body_ar')->assertSessionDoesntHaveErrors('attachment');
        $this->post($store, $image + ['question_code' => 'IMG', 'attachment' => UploadedFile::fake()->create('question.pdf')])
            ->assertSessionHasErrors('attachment');
        $this->post($store, $image + ['question_code' => 'IMG', 'attachment' => UploadedFile::fake()->image('question.png'), 'is_full_image_question' => true])
            ->assertSessionHasNoErrors();

        $imageQuestion = BankQuestion::latest('id')->firstOrFail();
        $this->assertFalse($imageQuestion->is_full_image_question);
        $this->assertSame('image', $imageQuestion->question_content_type);
        $update = route('admin.question-banks.questions.update', [$bank->id, $imageQuestion->id]);
        $this->put($update, $image + ['question_code' => 'IMG', 'remove_attachment' => true])->assertSessionHasErrors('attachment');
        $this->put($update, $image + ['question_code' => 'IMG'])->assertSessionHasNoErrors();
        $this->put($update, $base + ['question_content_type' => 'mixed', 'question_code' => 'IMG'])->assertSessionHasNoErrors();
        $this->assertSame('mixed', $imageQuestion->fresh()->question_content_type);
        Storage::disk('public')->assertExists($imageQuestion->attachment_path);

        $otherSchool = School::factory()->create();
        $matchingSubject = Subject::factory()->create(['school_id' => $otherSchool->id, 'name' => $subject->name]);
        foreach ([
            ['بنك مطابق', 3, $matchingSubject],
            ['بنك بصف مختلف', 4, $matchingSubject],
            ['بنك بمادة مختلفة', 3, $other],
        ] as [$name, $grade, $targetSubject]) {
            $target = QuestionBank::create([
                'school_id' => $targetSubject->school_id, 'name_ar' => $name,
                'visibility' => 'public', 'semester_id' => $term->id, 'grade_level' => $grade,
            ]);
            $target->subjects()->attach($targetSubject->id);
        }
        $this->actingAs($this->createSuperAdmin())
            ->get(route('admin.question-banks.questions.index', $bank->id))->assertOk()
            ->assertSee('بنك مطابق - عام - الأول')
            ->assertDontSee('بنك بصف مختلف')->assertDontSee('بنك بمادة مختلفة');
    }

    public function test_bank_question_import_previews_row_rules_and_saves_named_classification(): void
    {
        Storage::fake('local');
        $school = School::factory()->create();
        $this->actingAs($this->createSchoolAdmin($school));
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $term = AcademicTerm::create(['academic_year_id' => $year->id, 'name' => 'الأول']);
        $week = $term->weeks()->create(['name' => 'أسبوع البداية', 'sort_order' => 1, 'start_date' => '2025-09-01', 'end_date' => '2025-09-07']);
        $nextWeek = $term->weeks()->create(['name' => 'أسبوع آخر', 'sort_order' => 2, 'start_date' => '2025-09-08', 'end_date' => '2025-09-14']);
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $skill = Skill::create(['school_id' => $school->id, 'name' => 'مهارة البداية', 'subject_id' => $subject->id, 'status' => 'active', 'week_id' => $week->id]);
        $bank = QuestionBank::create(['school_id' => $school->id, 'name_ar' => 'بنك', 'visibility' => 'private', 'semester_id' => $term->id]);
        $bank->subjects()->attach($subject->id);

        $routes = 'admin.question-banks.questions.import.';
        $download = $this->get(route($routes.'template', $bank))->assertOk()->assertDownload('question_bank_import_template.xlsx');
        $path = $download->baseResponse->getFile()->getPathname();
        try {
            $workbook = IOFactory::load($path);
            $sheet = $workbook->getActiveSheet();
            $this->assertSame([
                'question_code', 'question_type', 'question_content_type', 'question_text',
                'option_a', 'option_b', 'option_c', 'option_d', 'correct_answer', 'difficulty', 'explanation', 'week', 'skill',
            ], $sheet->toArray()[0]);
            $sheet->fromArray([
                ['OK', 'essay', 'text', 'نص عربي', null, null, null, null, null, null, null, $week->name, $skill->name],
                ['WRONG-WEEK', 'essay', 'text', 'نص عربي', null, null, null, null, null, null, null, $nextWeek->name, $skill->name],
                ['NO-TEXT', 'essay', 'text'],
                ['NO-IMAGE', 'essay', 'image'],
                ['NO-TEXT-OR-IMAGE', 'essay', 'mixed'],
                ['MIXED-NO-IMAGE', 'essay', 'mixed', 'نص عربي'],
            ], null, 'A2', true);
            (new Xlsx($workbook))->save($path);
            $preview = $this->post(route($routes.'preview', $bank), [
                'file' => new UploadedFile($path, 'questions.xlsx', test: true),
            ])->assertOk()->assertSee($week->name)->assertSee($skill->name);
        } finally {
            unlink($path);
        }

        $rows = collect($preview->viewData('rows'))->keyBy('rowNumber');
        $textError = __('questions.errors.body_ar_required');
        $imageError = __('question_import.validation.image_unsupported');
        $this->assertSame(['valid', 'invalid', 'invalid', 'invalid', 'invalid', 'invalid'], $rows->pluck('status')->all());
        $this->assertSame([__('questions.errors.skill_week_mismatch')], $rows[3]['errors']);
        $this->assertSame([$textError], $rows[4]['errors']);
        $this->assertSame([$imageError], $rows[5]['errors']);
        $this->assertSame([$textError, $imageError], $rows[6]['errors']);
        $this->assertSame([$imageError], $rows[7]['errors']);

        $this->post(route($routes.'execute', [$bank, $preview->viewData('batch')->id]))
            ->assertOk()->assertViewHas('result', fn ($result) => $result->imported === 1 && $result->failed === 5);
        $question = $bank->questions()->sole();
        $this->assertSame(['OK', $week->id, $skill->id], [$question->question_code, (int) $question->week_id, (int) $question->skill_id]);
    }

    /** The skills ride in a JSON attribute, so Arabic is \u-escaped there. */
    private function esc(string $s): string
    {
        return trim(json_encode($s), '"');
    }
}
