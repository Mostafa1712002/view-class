<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ExamQuestionController;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\BankQuestion;
use App\Models\ClassRoom;
use App\Models\Exam;
use App\Models\QuestionBank;
use App\Models\School;
use App\Models\Section;
use App\Models\StudyWeek;
use App\Models\Subject;

class ExamBankPickerTest extends AwwalPlusPermissionsTest
{
    /** @return array{School, Subject, AcademicTerm, ClassRoom} */
    private function setupSchool(): array
    {
        $school = School::factory()->create();
        $year = AcademicYear::create(['school_id' => $school->id, 'name' => '1447', 'start_date' => '2025-09-01', 'end_date' => '2026-06-30']);
        $term = AcademicTerm::create(['academic_year_id' => $year->id, 'name' => 'الفصل الأول']);
        $subject = Subject::factory()->create(['school_id' => $school->id, 'name' => 'رياضيات']);
        $class = ClassRoom::factory()->create(['section_id' => Section::factory()->create(['school_id' => $school->id])->id, 'academic_year_id' => $year->id]);

        return [$school, $subject, $term, $class];
    }

    private function makeBank(School $school, Subject $subject, AcademicTerm $term, string $name, array $attrs = []): QuestionBank
    {
        $bank = QuestionBank::create($attrs + ['school_id' => $school->id, 'name_ar' => $name, 'visibility' => 'private',
            'status' => 'active', 'grade_level' => 3, 'semester_id' => $term->id]);
        $bank->subjects()->attach($subject->id);

        return $bank;
    }

    private function questions(QuestionBank $bank, int $difficulty, int $n, ?int $weekId = null): void
    {
        for ($i = 0; $i < $n; $i++) {
            $bank->questions()->create(['type' => 'essay', 'body_ar' => "q$difficulty-$i", 'difficulty' => $difficulty,
                'week_id' => $weekId, 'status' => 'approved']);
        }
    }

    public function test_exam_form_saves_grade_and_term_and_derives_year(): void
    {
        [$school, $subject, $term, $class] = $this->setupSchool();
        $this->actingAs($this->createSchoolAdmin($school));

        $this->get(route('admin.exams.create'))->assertOk()
            ->assertSee('name="grade_level"', false)->assertSee('name="semester_id"', false)
            ->assertDontSee('اختر العام')->assertSee('الفصل الأول');

        $this->post(route('admin.exams.store'), ['title' => 'T', 'subject_id' => $subject->id, 'class_id' => $class->id,
            'grade_level' => 3, 'semester_id' => $term->id, 'type' => 'quiz', 'total_marks' => 10,
            'attempts_allowed' => 1, 'max_exit_attempts' => 3, 'pass_percentage' => 60])->assertSessionHasNoErrors();

        $exam = Exam::latest('id')->firstOrFail();
        $this->assertSame([3, $term->id, $term->academic_year_id], [$exam->grade_level, (int) $exam->semester_id, (int) $exam->academic_year_id]);
    }

    public function test_picker_lists_only_matching_visible_banks_with_filters(): void
    {
        [$school, $subject, $term, $class] = $this->setupSchool();
        $other = School::factory()->create();
        $exam = Exam::factory()->create(['subject_id' => $subject->id, 'class_id' => $class->id, 'grade_level' => 3,
            'semester_id' => $term->id, 'academic_year_id' => $term->academic_year_id]);

        $mine = $this->makeBank($school, $subject, $term, 'بنكي الخاص');
        $this->questions($mine, 1, 2);
        // Another school's rows: its own same-named subject and term (subjects/terms are per school).
        $otherYear = AcademicYear::create(['school_id' => $other->id, 'name' => '1447', 'start_date' => '2025-09-01', 'end_date' => '2026-06-30']);
        $otherTerm = AcademicTerm::create(['academic_year_id' => $otherYear->id, 'name' => 'الفصل الأول']);
        $otherTerm2 = AcademicTerm::create(['academic_year_id' => $otherYear->id, 'name' => 'الفصل الثاني']);
        $otherMath = Subject::factory()->create(['school_id' => $other->id, 'name' => 'رياضيات']);
        $this->makeBank($other, $otherMath, $otherTerm, 'بنك عام لمدرسة أخرى', ['visibility' => 'public']);
        $this->makeBank($other, $otherMath, $otherTerm2, 'بنك عام لفصل آخر', ['visibility' => 'public']);
        $this->makeBank($other, $otherMath, $otherTerm, 'بنك خاص لمدرسة أخرى');
        $this->makeBank($school, $subject, $term, 'بنك صف آخر', ['grade_level' => 5]);
        $this->makeBank($school, Subject::factory()->create(['school_id' => $school->id, 'name' => 'علوم']), $term, 'بنك مادة أخرى');
        QuestionBank::create(['school_id' => null, 'name_ar' => 'بنك الأول القديم', 'visibility' => 'public', 'is_owner_bank' => true, 'status' => 'active']);
        $this->actingAs($this->createSchoolAdmin($school));

        $url = route('admin.exams.questions.bank-picker', $exam);
        $this->get($url)->assertOk()->assertSee('بنكي الخاص')->assertSee('بنك عام لمدرسة أخرى')->assertSee('بنك الأول القديم')
            ->assertDontSee('بنك خاص لمدرسة أخرى')->assertDontSee('بنك صف آخر')->assertDontSee('بنك مادة أخرى')->assertSee('بنك عام لفصل آخر')
            ->assertSee('<small class="text-muted d-block">الثالث الابتدائي · الفصل الثاني</small>', false)->assertSee($other->name);
        $this->get($url.'?tier=owner')->assertSee('بنك الأول القديم')->assertDontSee('بنكي الخاص');
        $this->get($url.'?tier=public')->assertSee('بنك عام لمدرسة أخرى')->assertDontSee('بنكي الخاص');
        $this->get($url.'?q=الخاص')->assertSee('بنكي الخاص')->assertDontSee('بنك عام لمدرسة أخرى');
    }

    public function test_super_admin_can_list_matching_banks_with_another_school_selected(): void
    {
        [$school, $subject, $term, $class] = $this->setupSchool();
        $other = School::factory()->create();
        $exam = Exam::factory()->create(['subject_id' => $subject->id, 'class_id' => $class->id, 'grade_level' => 3,
            'semester_id' => $term->id, 'academic_year_id' => $term->academic_year_id]);
        $bank = $this->makeBank($school, $subject, $term, 'بنك مدرسة الاختبار');

        $this->actingAs($this->createSuperAdmin())
            ->withSession(['scope.school_id' => $other->id])
            ->get(route('admin.exams.questions.bank-picker', $exam))
            ->assertOk()
            ->assertSee($bank->name_ar);
    }

    public function test_school_admin_cannot_access_another_schools_exam_bank_picker_or_add_questions(): void
    {
        [$school, $subject, $term, $class] = $this->setupSchool();
        $other = School::factory()->create();
        $exam = Exam::factory()->create(['subject_id' => $subject->id, 'class_id' => $class->id, 'grade_level' => 3,
            'semester_id' => $term->id, 'academic_year_id' => $term->academic_year_id]);
        $bank = $this->makeBank($school, $subject, $term, 'بنك مدرسة الاختبار');
        $this->questions($bank, 1, 1);
        $this->actingAs($this->createSchoolAdmin($other));

        $this->get(route('admin.exams.questions.bank-picker', $exam))->assertForbidden();
        $this->post(route('admin.exams.questions.add-from-bank', $exam), [
            'bank_ids' => [$bank->id], 'count' => 1, 'easy' => 100, 'medium' => 0, 'hard' => 0,
        ])->assertForbidden();
    }

    public function test_random_pick_respects_weeks_levels_and_skips_existing(): void
    {
        [$school, $subject, $term, $class] = $this->setupSchool();
        $exam = Exam::factory()->create(['subject_id' => $subject->id, 'class_id' => $class->id, 'grade_level' => 3,
            'semester_id' => $term->id, 'academic_year_id' => $term->academic_year_id]);
        $w1 = StudyWeek::create(['academic_term_id' => $term->id, 'name' => 'الأسبوع 1', 'sort_order' => 1, 'start_date' => '2025-09-01', 'end_date' => '2025-09-07']);
        $w2 = StudyWeek::create(['academic_term_id' => $term->id, 'name' => 'الأسبوع 2', 'sort_order' => 2, 'start_date' => '2025-09-08', 'end_date' => '2025-09-14']);
        $bank = $this->makeBank($school, $subject, $term, 'بنك');
        $this->questions($bank, 1, 6, $w1->id);
        $this->questions($bank, 2, 1, $w1->id); // medium is short → filled from others
        $this->questions($bank, 3, 4, $w1->id);
        $this->questions($bank, 1, 5, $w2->id); // other week must never be picked
        $this->actingAs($this->createSchoolAdmin($school));
        $route = route('admin.exams.questions.add-from-bank', $exam);
        $base = ['bank_ids' => [$bank->id], 'weeks' => [$bank->id => [$w1->id]], 'count' => 10];

        $this->post($route, $base + ['easy' => 50, 'medium' => 30, 'hard' => 30])->assertSessionHasErrors('easy');

        $this->post($route, $base + ['easy' => 40, 'medium' => 30, 'hard' => 30])->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'تمت إضافة الأسئلة: 10') && str_contains($m, 'متوسط: 1') && str_contains($m, 'استُكمل'));
        $src = $exam->questions()->pluck('source_bank_question_id');
        $picked = BankQuestion::whereIn('id', $src)->get();
        $this->assertCount(10, $picked);
        $this->assertTrue($picked->every(fn ($q) => $q->week_id === $w1->id));
        $this->assertGreaterThanOrEqual(3, $picked->where('difficulty', 3)->count());
        $this->assertGreaterThanOrEqual(4, $picked->where('difficulty', 1)->count());
        $this->assertSame(1, $picked->where('difficulty', 2)->count());

        // Second run: only 1 week-1 question left, no duplicates.
        $this->post($route, $base + ['easy' => 40, 'medium' => 30, 'hard' => 30])->assertSessionHasNoErrors();
        $all = $exam->questions()->pluck('source_bank_question_id');
        $this->assertCount(11, $all);
        $this->assertSame($all->count(), $all->unique()->count());

        [$otherSchool, $otherSubject, $otherTerm] = $this->setupSchool();
        $otherBank = $this->makeBank($otherSchool, $otherSubject, $otherTerm, 'بنك عام آخر', ['visibility' => 'public']);
        $otherWeek = $w1->replicate()->fill(['academic_term_id' => $otherTerm->id, 'name' => 'أسبوع المدرسة الأخرى']);
        $otherWeek->save();
        $image = $otherBank->questions()->create([
            'type' => 'essay', 'body_ar' => '', 'question_content_type' => 'image', 'attachment_path' => 'bank-questions/image.png',
            'status' => 'approved', 'difficulty' => 1, 'week_id' => $otherWeek->id,
        ]);
        $this->questions($otherBank, 1, 1, $w1->id);

        $this->get(route('admin.exams.questions.bank-picker', $exam))->assertOk()
            ->assertSee('name="weeks['.$otherBank->id.'][]" value="'.$otherWeek->id.'"', false);
        $this->post($route, [
            'bank_ids' => [$bank->id, $otherBank->id],
            'weeks' => [$bank->id => [$w1->id], $otherBank->id => [$otherWeek->id, $w1->id]],
            'count' => 10, 'easy' => 100, 'medium' => 0, 'hard' => 0,
        ])->assertSessionHasNoErrors();
        $this->assertCount(12, $exam->questions()->get());
        $copied = $exam->questions()->where('source_bank_question_id', $image->id)->firstOrFail();
        $this->assertSame($image->attachment_path, $copied->image_path);
        $this->assertSame('', $copied->question);
        $this->get(route('admin.exams.questions.index', $exam))->assertOk()->assertSee('storage/'.$image->attachment_path);

        // A bank outside the exam's scope is refused.
        $foreign = $this->makeBank(School::factory()->create(), $subject, $term, 'غريب');
        $this->post($route, ['bank_ids' => [$foreign->id], 'count' => 5, 'easy' => 100, 'medium' => 0, 'hard' => 0])->assertSessionHasErrors('bank_ids');
    }

    public function test_questions_can_be_chosen_by_hand_from_allowed_banks_only(): void
    {
        [$school, $subject, $term, $class] = $this->setupSchool();
        $exam = Exam::factory()->create(['subject_id' => $subject->id, 'class_id' => $class->id, 'grade_level' => 3,
            'semester_id' => $term->id, 'academic_year_id' => $term->academic_year_id]);
        [$w1, $w2] = collect([1, 2])->map(fn ($n) => StudyWeek::create(['academic_term_id' => $term->id, 'name' => "الأسبوع $n", 'sort_order' => $n, 'start_date' => '2025-09-01', 'end_date' => '2025-09-07']));
        $bank = $this->makeBank($school, $subject, $term, 'بنك');
        $this->questions($bank, 1, 52, $w1->id);
        $this->questions($bank, 3, 2, $w2->id);
        $mcq = $bank->questions()->create(['type' => 'mcq', 'body_ar' => '<b>كم</b> الناتج؟', 'difficulty' => 2, 'points' => 2.5, 'week_id' => $w2->id, 'status' => 'approved',
            'answer_data' => ['options' => ['أربعة', 'خمسة'], 'correct' => 1]]);
        $draft = $bank->questions()->create(['type' => 'essay', 'body_ar' => 'مسودة', 'status' => 'draft', 'week_id' => $w2->id]);
        $foreign = $this->makeBank(School::factory()->create(), $subject, $term, 'غريب');
        $otherSubject = $this->makeBank($school, Subject::factory()->create(['school_id' => $school->id, 'name' => 'علوم']), $term, 'علوم');
        $owner = $this->makeBank($school, $subject, $term, 'الأول بلس', ['is_owner_bank' => true, 'visibility' => 'public', 'school_id' => null]);
        foreach ([$foreign, $otherSubject, $owner] as $closed) {
            $this->questions($closed, 1, 1);
        }
        $this->actingAs($this->createSchoolAdmin($school));
        $list = fn (array $query) => $this->get(route('admin.exams.questions.bank-questions', [$exam] + $query));

        $this->get(route('admin.exams.questions.bank-picker', $exam))->assertOk()
            ->assertSee('data-levels="'.e('{"1":52,"2":1,"3":2}').'"', false)->assertSee('data-levels="'.e('{"2":1,"3":2}').'"', false);

        $list(['bank_id' => $bank->id])->assertOk()->assertViewHas('questions', fn ($page) => $page->total() === 55 && $page->count() === 50);
        $list(['bank_id' => $bank->id, 'page' => 2])->assertOk()->assertViewHas('questions', fn ($page) => $page->count() === 5);
        $list(['bank_id' => $bank->id, 'week' => $w2->id])->assertOk()
            ->assertViewHas('questions', fn ($page) => $page->total() === 3)
            ->assertSee('<li class="correct">', false)->assertSee('خمسة')->assertSee('2.5')
            ->assertSee('&lt;b&gt;كم', false)->assertDontSee('<b>كم', false)->assertDontSee('مسودة');
        $list(['bank_id' => $foreign->id])->assertNotFound();
        $list(['bank_id' => $otherSubject->id])->assertNotFound();
        $list(['bank_id' => $owner->id])->assertForbidden();

        $route = route('admin.exams.questions.add-from-bank', $exam);
        $closedIds = [$draft->id, $foreign->questions()->value('id'), $otherSubject->questions()->value('id'), $owner->questions()->value('id')];
        $this->post($route, ['mode' => 'manual'])->assertSessionHasErrors('question_ids');
        $this->post($route, ['mode' => 'manual', 'question_ids' => range(1, 201)])->assertSessionHasErrors('question_ids');
        $this->post($route, ['mode' => 'manual', 'question_ids' => $closedIds])->assertSessionHasErrors('question_ids');
        $this->assertSame(0, $exam->questions()->count());

        $easy = $bank->questions()->where('week_id', $w1->id)->value('id');
        $this->post($route, ['mode' => 'manual', 'bank_ids' => [$foreign->id], 'question_ids' => [$mcq->id, $easy, $mcq->id, ...$closedIds]])
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'تمت إضافة الأسئلة: 2.') && str_ends_with($m, ': 4.'));
        $this->assertEqualsCanonicalizing([$mcq->id, $easy], $exam->questions()->pluck('source_bank_question_id')->all());
        $this->assertSame('خمسة', $exam->questions()->where('source_bank_question_id', $mcq->id)->value('correct_answer'));

        $this->post($route, ['mode' => 'manual', 'question_ids' => [$mcq->id]])->assertSessionHasErrors('question_ids');
        $this->assertSame(2, $exam->questions()->count());
        $list(['bank_id' => $bank->id, 'week' => $w2->id])->assertSee('موجود في الاختبار');

        $this->app['auth']->forgetGuards();
        $outsider = \App\Models\User::factory()->create(['school_id' => $foreign->school_id]);
        $outsider->roles()->attach(\App\Models\Role::where('slug', 'school-admin')->value('id'));
        $this->actingAs($outsider);
        $list(['bank_id' => $bank->id])->assertForbidden();
        $this->post($route, ['mode' => 'manual', 'question_ids' => [$easy + 1]])->assertForbidden();
    }

    public function test_level_targets_sum_to_count(): void
    {
        $this->assertSame([1 => 4, 2 => 3, 3 => 3], ExamQuestionController::levelTargets(10, [1 => 40, 2 => 30, 3 => 30]));
        $this->assertSame([1 => 2, 2 => 1, 3 => 0], ExamQuestionController::levelTargets(3, [1 => 50, 2 => 50, 3 => 0]));
    }
}
