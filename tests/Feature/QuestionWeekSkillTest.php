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
        $foreignWeek = StudyWeek::create(['academic_term_id' => $otherTerm->id, 'name' => 'أسبوع غريب', 'sort_order' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-01-07']);
        $subject = Subject::factory()->create(['school_id' => $school->id, 'name' => 'الرياضيات']);
        $other = Subject::factory()->create(['school_id' => $school->id, 'name' => 'العلوم']);
        $skill = Skill::create(['school_id' => $school->id, 'name' => 'مهارة المادة', 'subject_id' => $subject->id, 'skill_type' => 'normal', 'status' => 'active', 'week_id' => $week->id]);
        $foreignSkill = Skill::create(['school_id' => $school->id, 'name' => 'مهارة مادة أخرى', 'subject_id' => $other->id, 'skill_type' => 'normal', 'status' => 'active']);
        $bank = QuestionBank::create(['school_id' => $school->id, 'name_ar' => 'بنك', 'visibility' => 'private', 'semester_id' => $term->id, 'grade_level' => 3]);
        $bank->subjects()->attach($subject->id);
        $noTerm = QuestionBank::create(['school_id' => $school->id, 'name_ar' => 'بنك بلا فصل', 'visibility' => 'private']);
        $this->actingAs($admin);

        foreach (['mcq', 'essay'] as $type) {
            $this->get(route('admin.question-banks.questions.create', [$bank->id, 'type' => $type]))->assertOk()
                ->assertSee('name="week_id"', false)->assertSee('أسبوع البداية')->assertSee($this->esc('مهارة المادة'), false)
                ->assertDontSee('أسبوع غريب')->assertDontSee($this->esc('مهارة مادة أخرى'), false)->assertDontSee('الربط بالدرس')->assertDontSee('name="is_full_image_question"', false);
        }
        $this->get(route('admin.question-banks.questions.create', [$noTerm->id, 'type' => 'mcq']))->assertOk()->assertSee('حدّد الفصل الدراسي للبنك أولًا');

        $base = ['type' => 'essay', 'body_ar' => 'سؤال'];
        $this->post(route('admin.question-banks.questions.store', $bank->id), $base + ['week_id' => $foreignWeek->id])->assertSessionHasErrors('week_id');
        $this->post(route('admin.question-banks.questions.store', $bank->id), $base + ['skill_id' => $foreignSkill->id])->assertSessionHasErrors('skill_id');
        $this->post(route('admin.question-banks.questions.store', $bank->id), $base + ['week_id' => $week->id, 'skill_id' => $skill->id])->assertSessionHasNoErrors();

        $q = BankQuestion::latest('id')->firstOrFail();
        $this->assertSame([$week->id, $skill->id], [(int) $q->week_id, (int) $q->skill_id]);

        $lesson = \App\Models\SubjectLesson::create(['unit_id' => \App\Models\SubjectUnit::create(['subject_id' => $subject->id, 'name_ar' => 'و'])->id, 'name_ar' => 'د']);
        $q->update(['lesson_id' => $lesson->id]);
        $this->put(route('admin.question-banks.questions.update', [$bank->id, $q->id]), $base + ['week_id' => $week->id, 'skill_id' => $skill->id])->assertSessionHasNoErrors();
        $this->assertSame($lesson->id, (int) $q->fresh()->lesson_id); // old lesson link untouched
        $this->get(route('admin.question-banks.questions.edit', [$bank->id, $q->id]))->assertOk()->assertSee($this->esc('مهارة المادة'), false);

        $index = route('admin.question-banks.questions.index', [$bank->id, 'week_id' => $week->id, 'skill_id' => $skill->id, 'created_by' => $admin->id]);
        $this->get($index)->assertOk()->assertSee('مهارة المادة')->assertSee($admin->name)
            ->assertViewHas('questions', fn ($questions) => $questions->total() === 1);
        $this->get(route('admin.question-banks.questions.index', [$bank->id, 'week_id' => $foreignWeek->id]))
            ->assertOk()->assertViewHas('questions', fn ($questions) => $questions->total() === 0);

        Storage::fake('public');
        $store = route('admin.question-banks.questions.store', $bank->id);
        $image = ['type' => 'essay', 'question_content_type' => 'image'];
        $this->post($store, $image)->assertSessionHasErrors(['question_code', 'attachment']);
        $this->post($store, ['type' => 'essay', 'question_content_type' => 'mixed'])
            ->assertSessionHasErrors(['body_ar', 'attachment'])->assertSessionDoesntHaveErrors('question_code');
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

    /** The skills ride in a JSON attribute, so Arabic is \u-escaped there. */
    private function esc(string $s): string
    {
        return trim(json_encode($s), '"');
    }
}
