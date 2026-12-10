<?php

namespace Tests\Feature;

use App\Models\ClassRoom;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\StudentExam;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsAwwalPlusQuestionSyncFixtures;
use Tests\TestCase;

class ExamTimerTest extends TestCase
{
    use BuildsAwwalPlusQuestionSyncFixtures;

    private Exam $exam;

    private ClassRoom $class;

    private User $student;

    private ExamQuestion $question;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            '2026_04_29_110001_create_grade_reports_table',
            '2026_04_29_110002_create_grade_report_columns_table',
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

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Asia/Riyadh'));
        $this->class = ClassRoom::factory()->create();
        $this->student = $this->createStudent($this->class->section->school);
        $this->enroll($this->student);
        $this->actingAs($this->student)->withCookie(config('session.cookie'), Str::random(40));

        $this->exam = Exam::factory()->create([
            'class_id' => $this->class->id,
            'academic_year_id' => $this->class->academic_year_id,
            'start_time' => now()->subHour(),
            'end_time' => now()->addHour(),
            'duration_minutes' => 5,
            'status' => 'active',
            'is_published' => true,
            'attempts_allowed' => 3,
            'max_exit_attempts' => 1,
            'total_marks' => 2,
        ]);
        $this->question = $this->exam->questions()->create([
            'question' => 'السؤال', 'type' => 'true_false', 'correct_answer' => 'true', 'marks' => 2, 'order' => 1,
        ]);
    }

    private function enroll(User $student): void
    {
        DB::table('class_student')->insert(['class_id' => $this->class->id, 'student_id' => $student->id]);
    }

    private function url(string $action): string
    {
        return route('student.exams.'.$action, $this->exam);
    }

    private function start(): StudentExam
    {
        $this->post($this->url('start'))->assertRedirect($this->url('show'));
        $this->get($this->url('show'))->assertOk();

        return $this->exam->studentExams()->where('student_id', $this->student->id)->sole();
    }

    private function answer(string $action, ?string $token, string $answer, int $revision): TestResponse
    {
        return $this->postJson($this->url($action), [
            'token' => $token,
            'answers' => [$this->question->id => $answer],
            'revisions' => [$this->question->id => $revision],
        ]);
    }

    public function test_start_reload_revisions_and_session_ownership(): void
    {
        $attempt = $this->start();
        $clock = $attempt->clock_started_at;
        $token = $attempt->session_token;
        $this->assertTrue($attempt->deadline()->eq($clock->copy()->addMinutes(5)));

        $this->travelTo($clock->copy()->addMinute());
        $this->post($this->url('start'))->assertRedirect($this->url('show'));
        $this->answer('answers', $token, 'صح', 12)->assertExactJson(['status' => 'saved', 'remaining_ms' => 240000]);
        $this->answer('answers', $token, 'خطأ', 11)->assertJsonPath('status', 'saved');
        $page = $this->get($this->url('show'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/checked\s+id="q'.$this->question->id.'_true"/', $page);
        $this->assertTrue($attempt->fresh()->clock_started_at->eq($clock));
        $this->assertSame(1, $this->exam->studentExams()->count());

        $this->answer('answers', $token, 'خطأ', 13)->assertJsonPath('status', 'superseded');
        $this->answer('submit', $token, 'خطأ', 13)->assertExactJson(['status' => 'superseded', 'url' => $this->url('show')]);
        $other = User::factory()->create(['school_id' => $this->student->school_id]);
        $other->roles()->sync($this->student->roles()->pluck('roles.id'));
        $this->actingAs($other)->answer('answers', $attempt->fresh()->session_token, 'خطأ', 14)->assertForbidden();
        $this->enroll($other);
        $this->answer('answers', $attempt->fresh()->session_token, 'خطأ', 14)->assertJsonPath('status', 'closed');
        $this->assertSame(['صح', 12, null], array_values($attempt->answers()->sole()->only(['answer', 'revision', 'is_correct'])));
    }

    public function test_duration_changes_and_save_grace_are_read_from_the_server(): void
    {
        $attempt = $this->start();
        $token = $attempt->session_token;
        $beat = fn () => $this->postJson($this->url('heartbeat'), ['token' => $token]);
        $this->exam->update(['duration_minutes' => 8]);
        $beat()->assertJsonPath('remaining_ms', 480000);
        $this->exam->update(['duration_minutes' => null]);
        $beat()->assertJsonPath('remaining_ms', null);
        $this->exam->update(['duration_minutes' => 3]);
        $deadline = $attempt->fresh()->deadline();
        $this->travelTo($deadline->copy()->addSeconds(3));
        $this->answer('answers', $token, 'صح', 1)->assertExactJson(['status' => 'saved', 'remaining_ms' => 0]);
        $this->assertNull($attempt->fresh()->submitted_at);
        $this->travelTo($deadline->copy()->addSeconds(11));
        $this->answer('answers', $token, 'خطأ', 2)->assertExactJson(['status' => 'submitted', 'remaining_ms' => null]);
        $this->assertTimedResult($attempt, $deadline);
    }

    public function test_exam_close_caps_the_deadline_and_repeated_submission_is_immutable(): void
    {
        $deadline = now()->addMinute();
        $this->exam->update(['end_time' => $deadline]);
        $attempt = $this->start();
        $this->assertTrue($attempt->deadline()->eq($deadline));
        $other = User::factory()->create(['school_id' => $this->student->school_id]);
        $other->roles()->sync($this->student->roles()->pluck('roles.id'));
        $this->enroll($other);
        $this->actingAs($other)->post($this->url('start'))->assertRedirect($this->url('show'));
        $late = $this->exam->studentExams()->where('student_id', $other->id)->sole();
        $this->actingAs($this->student);
        $this->travelTo($deadline->copy()->addSeconds(3));
        $result = ['status' => 'submitted', 'url' => $this->url('result')];
        $this->answer('submit', $attempt->session_token, 'صح', 1)->assertExactJson($result);
        $this->assertTimedResult($attempt, $deadline);
        $this->assertSame(1, $attempt->answers()->count());

        $snapshot = $attempt->fresh()->getAttributes();
        $answers = $attempt->answers()->get()->toArray();
        $this->travelTo($deadline->copy()->addMinute());
        $this->answer('submit', $attempt->session_token, 'خطأ', 2)->assertExactJson($result);
        $this->answer('answers', $attempt->session_token, 'خطأ', 2)->assertJsonPath('status', 'submitted');
        $this->postJson($this->url('exit-attempt'), ['token' => $attempt->session_token])->assertJsonPath('logged', false);
        $this->postJson($this->url('heartbeat'), ['token' => $attempt->session_token])->assertJsonPath('reason', 'submitted');
        $this->post($this->url('start'))->assertRedirect($this->url('result'));
        $this->get($this->url('show'))->assertRedirect($this->url('result'));
        $this->get($this->url('result'))->assertOk()->assertSee('انتهى وقت الاختبار، وسُلِّمت إجاباتك المحفوظة تلقائيًا.');
        $this->assertNull($late->fresh()->submitted_at);
        $this->actingAs($other)->get($this->url('show'))->assertRedirect($this->url('result'));
        $this->assertTrue($late->fresh()->submitted_at->eq($deadline));
        $this->actingAs($this->createSuperAdmin())->get(route('admin.exams.results', $this->exam))
            ->assertOk()->assertSee('سُلِّم تلقائيًا عند انتهاء الوقت');
        $this->assertSame($snapshot, $attempt->fresh()->getAttributes());
        $this->assertSame($answers, $attempt->answers()->get()->toArray());
        $this->assertSame(1, $this->exam->studentExams()->where('student_id', $this->student->id)->count());
    }

    public function test_command_finishes_only_overdue_clocked_attempts_and_can_be_repeated(): void
    {
        $attempt = $this->start();
        $deadline = $attempt->deadline();
        $this->answer('answers', $attempt->session_token, 'صح', 1)->assertJsonPath('status', 'saved');
        $untimed = $this->exam->studentExams()->create([
            'student_id' => $this->student->id, 'attempt_number' => 2, 'status' => 'in_progress', 'started_at' => now(),
        ]);
        $seeded = $this->exam->studentExams()->create([
            'student_id' => $this->student->id, 'attempt_number' => 3, 'status' => 'not_started',
        ]);
        $this->travelTo($deadline->copy()->addSeconds(60));
        auth()->logout();
        $this->artisan('exams:finish-overdue')->expectsOutput('finalized: 1')->assertSuccessful();
        $this->assertTimedResult($attempt, $deadline);

        $snapshot = $attempt->fresh()->getAttributes();
        $this->travelTo($deadline->copy()->addMinutes(2));
        $this->artisan('exams:finish-overdue')->expectsOutput('finalized: 0')->assertSuccessful();
        $this->assertSame($snapshot, $attempt->fresh()->getAttributes());
        $this->assertNull($untimed->fresh()->submitted_at);
        $this->assertNull($seeded->fresh()->submitted_at);
    }

    public function test_legacy_submit_and_exit_reopen_keep_their_distinct_results(): void
    {
        $attempt = $this->start();
        $clock = $attempt->clock_started_at;
        $this->travelTo($clock->copy()->addMinute());
        $this->answer('exit-attempt', $attempt->session_token, 'صح', 1)->assertJsonPath('auto_ended', true);
        $this->assertSame([true, false, '2.00'], array_values($attempt->fresh()->only(['auto_ended', 'time_ended', 'score'])));
        $this->get($this->url('result'))->assertOk()->assertDontSee('انتهى وقت الاختبار، وسُلِّمت إجاباتك المحفوظة تلقائيًا.');

        $admin = $this->createSuperAdmin();
        $reopen = route('admin.exams.attempts.reopen', [$this->exam, $attempt]);
        $this->travelTo($clock->copy()->addMinutes(3));
        $this->actingAs($admin)->get(route('admin.exams.results', $this->exam))->assertOk()->assertDontSee('سُلِّم تلقائيًا عند انتهاء الوقت');
        $this->post($reopen)->assertSessionHas('success');
        $this->assertSame(240000, $attempt->fresh()->remainingMs());
        $this->assertSame('صح', $attempt->answers()->sole()->answer);

        $this->actingAs($this->student)->get($this->url('show'))->assertOk();
        $this->answer('exit-attempt', $attempt->fresh()->session_token, 'صح', 2)->assertJsonPath('auto_ended', true);
        $this->travelTo($this->exam->end_time->addSecond());
        $this->actingAs($admin)->post($reopen)->assertSessionHas('error', 'لا يمكن إعادة فتح الاختبار لأن تاريخ انتهائه قد مضى. أخّر «تاريخ الانتهاء» أولًا، ثم أعد فتح الاختبار.');
        $this->assertNotNull($attempt->fresh()->submitted_at);

        $this->exam->update(['end_time' => now()->addHour()]);
        $attempt->answers()->delete();
        $attempt->refresh()->update(['clock_started_at' => null, 'submitted_at' => null, 'status' => 'in_progress']);
        $this->actingAs($this->student)->post($this->url('submit'), ['answers' => [$this->question->id => ['صح']]])
            ->assertRedirect($this->url('result'));
        $this->assertSame('2.00', $attempt->fresh()->score);
        $this->assertSame(0, $attempt->answers()->sole()->revision);
    }

    public function test_an_exam_without_a_duration_saves_answers_and_stays_closed_after_its_end(): void
    {
        $this->exam->update(['duration_minutes' => null, 'max_exit_attempts' => 5]);
        $attempt = $this->start();
        $this->assertNull($attempt->clock_started_at);
        $this->answer('answers', $attempt->session_token, 'صح', 1)->assertExactJson(['status' => 'saved', 'remaining_ms' => null]);

        $this->travelTo($this->exam->end_time->addSecond());
        $closed = ['status' => 'closed', 'message' => 'انتهى وقت هذا الاختبار.'];
        $this->answer('answers', $attempt->session_token, 'خطأ', 2)->assertExactJson($closed);
        $this->answer('submit', $attempt->session_token, 'خطأ', 2)->assertExactJson($closed);
        $this->answer('exit-attempt', $attempt->session_token, 'خطأ', 2)->assertJsonPath('logged', true);
        $this->get($this->url('show'))->assertRedirect(route('student.exams'));
        $this->artisan('exams:finish-overdue')->expectsOutput('finalized: 0');
        $this->assertNull($attempt->fresh()->submitted_at);
        $this->assertSame('صح', $attempt->answers()->sole()->answer);
    }

    private function assertTimedResult(StudentExam $attempt, Carbon $deadline): void
    {
        $attempt->refresh();
        $this->assertTrue($attempt->time_ended);
        $this->assertFalse($attempt->auto_ended);
        $this->assertTrue($attempt->submitted_at->eq($deadline));
        $this->assertSame('2.00', $attempt->score);
        $this->assertSame('صح', $attempt->answers()->sole()->answer);
    }
}
