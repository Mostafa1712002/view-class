<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\ClassRoom;
use App\Models\Exam;
use App\Models\Notification;
use App\Models\Role;
use App\Models\School;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class ExamMarksAndNotificationTest extends TestCase
{
    use BuildsAwwalPlusFixtures {
        refreshDatabase as private refreshFixtureDatabase;
    }

    private School $school;

    private ClassRoom $class;

    public function refreshDatabase(): void
    {
        config(['academic_calendar.fixed_terms_weeks' => true]);
        $this->refreshFixtureDatabase();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = School::factory()->create();
        $this->class = $this->newClass();
        AcademicYear::factory()->create(['school_id' => $this->school->id, 'is_current' => true]);
        $this->actingAs($this->createSuperAdmin())->withSession(['scope.school_id' => $this->school->id, 'locale' => 'ar']);
    }

    public function test_marks_come_from_the_questions_and_the_pass_mark_follows_the_percentage(): void
    {
        $this->get(route('admin.exams.create'))->assertOk()
            ->assertDontSee('name="total_marks"', false)->assertDontSee('name="pass_marks"', false)
            ->assertSee('name="pass_percentage"', false)->assertSee('value="60"', false)
            ->assertSee('تاريخ البدء')->assertSee('تاريخ الانتهاء')->assertDontSee('وقت البدء');

        $exam = $this->storeExam();
        $this->assertMarks($exam, '0.00', '0.00');
        $this->addQuestion($exam, 5);
        $this->addQuestion($exam, 2);
        $this->assertMarks($exam, '7.00', '4.20');

        $this->put(route('admin.exams.update', $exam), $this->payload(['title' => 'Renamed', 'pass_percentage' => 50]))->assertSessionHasNoErrors();
        $this->assertMarks($exam, '7.00', '3.50');
        $this->addQuestion($exam, 3);
        $this->assertMarks($exam, '10.00', '5.00');
        $this->delete(route('admin.exams.questions.destroy', [$exam, $exam->questions()->where('marks', 5)->first()]));
        $this->assertMarks($exam, '5.00', '2.50');

        foreach ([0, 101, 49.5, '', 'x'] as $invalid) {
            $this->post(route('admin.exams.store'), $this->payload(['pass_percentage' => $invalid]))->assertSessionHasErrors('pass_percentage');
            $this->put(route('admin.exams.update', $exam), $this->payload(['pass_percentage' => $invalid]))->assertSessionHasErrors('pass_percentage');
        }
        $this->assertMarks($exam, '5.00', '2.50');
    }

    public function test_existing_exams_keep_their_own_pass_mark(): void
    {
        foreach ([[null, null], [5, '5.00']] as [$pass, $expected]) {
            $exam = $this->storeExam();
            $exam->update(['total_marks' => 10, 'pass_marks' => $pass, 'pass_percentage' => null]);
            $this->get(route('admin.exams.edit', $exam))->assertOk()->assertSee('اترك الخانة فارغة');
            $this->put(route('admin.exams.update', $exam), $this->payload(['pass_percentage' => '']))->assertSessionHasNoErrors();
            $this->assertMarks($exam, '10.00', $expected);
            $this->addQuestion($exam, 4);
            $this->assertMarks($exam, '4.00', $expected);
            $this->put(route('admin.exams.update', $exam), $this->payload(['pass_percentage' => 75]))->assertSessionHasNoErrors();
            $this->assertMarks($exam, '4.00', '3.00');
        }
    }

    public function test_class_students_are_notified_once_when_the_exam_is_published(): void
    {
        $enrolled = $this->student($this->class);
        $homeClass = $this->student();
        $homeClass->forceFill(['class_room_id' => $this->class->id])->save();
        $this->student($this->newClass());
        $exam = $this->storeExam();
        $this->post(route('admin.exams.publish', $exam))->assertSessionHas('error');
        $this->addQuestion($exam, 5);
        $this->assertSame(0, Notification::count(), 'a draft is not visible to students');

        $this->post(route('admin.exams.publish', $exam))->assertSessionHas('success');
        $this->assertEqualsCanonicalizing([$enrolled->id, $homeClass->id], Notification::pluck('user_id')->all());
        $notification = Notification::first();
        $this->assertSame(['exam_scheduled', route('student.exams'), ['exam_id' => $exam->id]], [$notification->type, $notification->action_url, $notification->data]);
        $this->assertStringContainsString($exam->title, $notification->title);

        Notification::query()->delete();
        $this->post(route('admin.exams.unpublish', $exam));
        $this->post(route('admin.exams.publish', $exam));
        $this->assertSame(0, Notification::count(), 'not repeated, even after the student deleted it');

        $late = $this->student($this->class);
        $this->put(route('admin.exams.update', $exam), $this->payload())->assertSessionHasNoErrors();
        $this->assertSame([$late->id], Notification::pluck('user_id')->all());
    }

    public function test_only_chosen_students_are_notified_and_never_about_an_ended_exam(): void
    {
        $chosen = $this->student($this->class);
        $this->student($this->class);
        $targets = ['target_mode' => 'students', 'student_ids' => [$chosen->id]];
        $ended = $this->storeExam($targets + ['start_time' => now()->subDays(2)->toDateTimeString(), 'end_time' => now()->subDay()->toDateTimeString()]);
        $this->addQuestion($ended, 5);
        $this->post(route('admin.exams.publish', $ended))->assertSessionHas('success');
        $this->assertSame(0, Notification::count());

        $exam = $this->storeExam($targets);
        $this->addQuestion($exam, 5);
        $this->post(route('admin.exams.publish', $exam))->assertSessionHas('success');
        $this->assertSame([$chosen->id], Notification::pluck('user_id')->all());
    }

    private function newClass(): ClassRoom
    {
        return ClassRoom::factory()->create(['section_id' => Section::factory()->create(['school_id' => $this->school->id])->id]);
    }

    private function student(?ClassRoom $class = null): User
    {
        $student = User::factory()->create(['school_id' => $this->school->id]);
        $student->roles()->attach(Role::where('slug', 'student')->value('id'));
        $student->enrolledClasses()->attach($class);

        return $student;
    }

    private function payload(array $attributes = []): array
    {
        return $attributes + [
            'title' => 'اختبار الوحدة', 'subject_id' => Subject::factory()->create(['school_id' => $this->school->id])->id,
            'class_id' => $this->class->id, 'grade_level' => 3, 'term_number' => 1, 'type' => 'quiz',
            'attempts_allowed' => 1, 'max_exit_attempts' => 3, 'pass_percentage' => 60,
        ];
    }

    private function storeExam(array $attributes = []): Exam
    {
        $this->post(route('admin.exams.store'), $this->payload($attributes))->assertSessionHasNoErrors();

        return Exam::latest('id')->first();
    }

    private function addQuestion(Exam $exam, float $marks): void
    {
        $this->post(route('admin.exams.questions.store', $exam), [
            'question' => 'سؤال', 'type' => 'true_false', 'correct_answer' => 'true', 'marks' => $marks, 'order' => 1,
        ])->assertSessionHasNoErrors();
    }

    private function assertMarks(Exam $exam, string $total, ?string $pass): void
    {
        $exam->refresh();
        $this->assertSame([$total, $pass], [$exam->total_marks, $exam->pass_marks]);
    }
}
