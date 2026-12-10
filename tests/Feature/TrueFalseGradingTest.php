<?php

namespace Tests\Feature;

use App\Models\ClassRoom;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\StudentExam;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsAwwalPlusQuestionSyncFixtures;
use Tests\TestCase;

class TrueFalseGradingTest extends TestCase
{
    use BuildsAwwalPlusQuestionSyncFixtures;

    private Exam $exam;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            '2026_05_25_130001_ac_create_exam_exit_attempts_table',
            '2026_05_25_130002_ac_add_session_token_to_student_exams_table',
            '2026_06_15_100000_add_max_exit_attempts_to_exams_table',
            '2026_07_11_130000_add_gender_to_classes_table',
            '2026_11_19_100002_create_exam_students_table',
            '2026_11_19_371000_create_points_tables',
            '2026_12_10_800000_add_exam_timer_columns',
            '2026_12_11_800000_add_exam_presence_columns',
        ] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $class = ClassRoom::factory()->create();
        $this->student = $this->createStudent($class->section->school);
        DB::table('class_student')->insert(['class_id' => $class->id, 'student_id' => $this->student->id]);
        $this->exam = Exam::factory()->create([
            'class_id' => $class->id, 'academic_year_id' => $class->academic_year_id, 'show_results' => true, 'max_exit_attempts' => 1,
            'start_time' => now()->subHour(), 'end_time' => now()->addHour(), 'status' => 'active', 'is_published' => true,
        ]);
    }

    private function addQuestion(string $type, ?string $correct, ?array $options = null): ExamQuestion
    {
        return $this->exam->questions()->create([
            'question' => 'السؤال', 'type' => $type, 'options' => $options, 'correct_answer' => $correct, 'marks' => 2, 'order' => 1,
        ]);
    }

    private function attempt(): StudentExam
    {
        $this->exam->update(['total_marks' => $this->exam->questions()->sum('marks')]);

        return StudentExam::create([
            'exam_id' => $this->exam->id, 'student_id' => $this->student->id, 'started_at' => now(),
            'status' => 'in_progress', 'attempt_number' => 1,
        ]);
    }

    /** Submit what the page really sends for the button carrying this label. */
    private function press(ExamQuestion $question, string $label): void
    {
        $html = $this->actingAs($this->student)->get(route('student.exams.show', $this->exam))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/id="q'.$question->id.'_\w+"\s+value="([^"]+)">\s*<label[^>]*>'.$label.'</u', $html, $match));
        $this->post(route('student.exams.submit', $this->exam), ['answers' => [$question->id => $match[1]]])->assertRedirect();
    }

    public static function storedForms(): array
    {
        return [
            'true' => ['true', 'صح', 'خطأ'], 'false' => ['false', 'خطأ', 'صح'],
            '1' => ['1', 'صح', 'خطأ'], '0' => ['0', 'خطأ', 'صح'],
            'TRUE with spaces' => [' TRUE ', 'صح', 'خطأ'],
            'Arabic true' => ['صح', 'صح', 'خطأ'], 'Arabic false' => ['خطأ', 'خطأ', 'صح'],
        ];
    }

    #[DataProvider('storedForms')]
    public function test_right_answer_gets_the_mark_and_readers_see_arabic(string $stored, string $right, string $wrong): void
    {
        $question = $this->addQuestion('true_false', $stored);
        $attempt = $this->attempt();
        $this->press($question, $right);

        $answer = $attempt->answers()->sole();
        $this->assertSame([true, '2.00'], [$answer->is_correct, $answer->marks_obtained]);
        $this->assertSame(['graded', '2.00', '100.00'], array_values($attempt->fresh()->only(['status', 'score', 'percentage'])));
        $this->get(route('student.exams.result', $this->exam))->assertOk()
            ->assertSeeInOrder(['صحيحة', 'الإجابة الصحيحة:', $right])->assertDontSee('خاطئة');
        $this->actingAs($this->createSuperAdmin())->get(route('admin.exams.questions.edit', [$this->exam, $question]))->assertOk()
            ->assertSee('id="'.($right === 'صح' ? 'tfTrue' : 'tfFalse').'" checked', false)
            ->assertDontSee('id="'.($right === 'صح' ? 'tfFalse' : 'tfTrue').'" checked', false);
    }

    #[DataProvider('storedForms')]
    public function test_wrong_answer_gets_no_mark(string $stored, string $right, string $wrong): void
    {
        $question = $this->addQuestion('true_false', $stored);
        $attempt = $this->attempt();
        $this->press($question, $wrong);

        $answer = $attempt->answers()->sole();
        $this->assertSame([false, '0.00'], [$answer->is_correct, $answer->marks_obtained]);
        $this->assertSame('0.00', $attempt->fresh()->score);
    }

    public function test_unanswered_or_without_a_stored_answer_is_never_right(): void
    {
        foreach ([null, '', 'ربما'] as $stored) {
            foreach (['', 'صح', 'خطأ', 'ربما'] as $answer) {
                $this->assertFalse((new ExamQuestion(['type' => 'true_false', 'correct_answer' => $stored]))->checkAnswer($answer));
            }
        }
        $this->assertFalse((new ExamQuestion(['type' => 'true_false', 'correct_answer' => 'false']))->checkAnswer(''));
    }

    public function test_other_types_grade_as_before(): void
    {
        $choice = new ExamQuestion(['type' => 'multiple_choice', 'options' => ['true', '1', 'صح'], 'correct_answer' => 'true']);
        $this->assertSame([true, true, false, false], array_map($choice->checkAnswer(...), ['true', ' TRUE ', '1', 'صح']));
        $this->assertSame('true', $choice->correctAnswerText());
        foreach (['short_answer', 'essay'] as $type) {
            $this->assertFalse((new ExamQuestion(['type' => $type, 'correct_answer' => 'صح']))->checkAnswer('صح'));
        }
    }

    public function test_letter_case_decides_only_between_options_that_differ_by_nothing_else(): void
    {
        $grade = fn (array $options, string $correct) => array_map(
            (new ExamQuestion(['type' => 'multiple_choice', 'options' => $options, 'correct_answer' => $correct]))->checkAnswer(...), $options);

        $this->assertSame([false, true, false], $grade(['Tt', ' TT ', 'tt'], 'TT'));
        // No competing option: case and outer spaces of the stored answer do not matter.
        $this->assertSame([true, false], $grade(['Paris ', 'London'], ' paris'));
        // The stored answer is neither of the two: both stay accepted, as before.
        $this->assertSame([true, true, false], $grade(['Us', 'US', 'UK'], 'us'));
        $this->assertSame([true, true], $grade(['same', 'same '], 'same'));

        $question = $this->addQuestion('multiple_choice', 'My birthday is in January', ['My birthday is in january', 'My birthday is in January']);
        $attempt = $this->attempt();
        $this->press($question, 'My birthday is in january');
        $this->assertSame([false, '0.00'], array_values($attempt->answers()->sole()->only(['is_correct', 'marks_obtained'])));
    }

    public function test_opening_pages_or_ending_by_exit_keeps_past_marks_and_a_resubmission_is_graded(): void
    {
        $question = $this->addQuestion('true_false', 'true');
        $attempt = $this->attempt();
        $answer = $attempt->answers()->create(['question_id' => $question->id, 'answer' => 'صح', 'is_correct' => false, 'marks_obtained' => 0]);
        $attempt->update(['submitted_at' => now(), 'status' => 'graded', 'score' => 0, 'percentage' => 0]);
        $assertKept = fn () => $this->assertSame([false, '0.00', '0.00'], [$answer->fresh()->is_correct, $answer->fresh()->marks_obtained, $attempt->fresh()->score]);

        $this->actingAs($this->student)->get(route('student.exams.result', $this->exam))->assertOk();
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin)->get(route('admin.exams.show', $this->exam))->assertOk();
        $this->get(route('admin.exams.questions.index', $this->exam))->assertOk();
        $assertKept();

        $reopen = fn () => $this->actingAs($admin)->post(route('admin.exams.attempts.reopen', [$this->exam, $attempt]))->assertRedirect();
        $reopen();
        $this->actingAs($this->student)->post(route('student.exams.exit-attempt', $this->exam), ['type' => 'window_blur'])
            ->assertOk()->assertJson(['auto_ended' => true]);
        $assertKept();

        $reopen();
        $this->press($question, 'صح');
        $this->assertSame([true, '2.00', '2.00'], [$answer->fresh()->is_correct, $answer->fresh()->marks_obtained, $attempt->fresh()->score]);
    }
}
