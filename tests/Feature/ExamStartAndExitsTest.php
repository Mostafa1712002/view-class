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

class ExamStartAndExitsTest extends TestCase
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
        $this->class->academicYear->update(['school_id' => $this->student->school_id, 'is_current' => true]);
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->actingAs($this->student);

        $this->exam = Exam::factory()->create([
            'class_id' => $this->class->id,
            'academic_year_id' => $this->class->academic_year_id,
            'start_time' => now()->subHour(),
            'end_time' => now()->addHour(),
            'duration_minutes' => 5,
            'status' => 'active',
            'is_published' => true,
            'attempts_allowed' => 3,
            'max_exit_attempts' => 10,
            'total_marks' => 2,
        ]);
        $this->question = $this->exam->questions()->create([
            'question' => 'نص تجريبي خاص بالسؤال', 'type' => 'true_false', 'correct_answer' => 'true', 'marks' => 2, 'order' => 1,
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

    private function exit(StudentExam $attempt, string $type, int $number, array $data = []): TestResponse
    {
        return $this->postJson($this->url('exit-attempt'), $data + [
            'token' => $attempt->session_token,
            'events' => [['type' => $type, 'event' => $number]],
        ])->assertOk();
    }

    private function heartbeat(StudentExam $attempt, bool $visible): TestResponse
    {
        return $this->postJson($this->url('heartbeat'), [
            'token' => $attempt->session_token,
            'visible' => $visible,
        ])->assertOk();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publishedStatuses')]
    public function test_waiting_page_loads_no_questions_and_exam_opens_at_start(string $status): void
    {
        $start = now()->addMinute();
        $this->exam->update(['status' => $status, 'start_time' => $start]);

        DB::enableQueryLog();
        $this->get($this->url('show'))->assertOk()->assertViewIs('student.exam-waiting')
            ->assertViewHas('remainingMs', 60000)->assertDontSee($this->question->question);
        $this->assertFalse(collect(DB::getQueryLog())->contains(fn ($query) => str_contains($query['query'], 'exam_questions')));
        DB::disableQueryLog();

        $this->post($this->url('start'))->assertRedirect($this->url('show'));
        $this->assertSame(0, $this->exam->studentExams()->count());
        $this->get(route('student.exams'))->assertSee($this->url('show'))->assertSee('انتظار بدء الاختبار');

        $this->travelTo($start);
        $this->get(route('student.exams'))->assertSee($this->url('show'))->assertSee('دخول الاختبار');
        $this->get($this->url('show'))->assertOk()->assertViewIs('student.exam-take');
        $attempt = $this->start();
        $this->assertTrue($attempt->clock_started_at->eq($start));
        $this->assertSame($status, $this->exam->fresh()->status);
    }

    public static function publishedStatuses(): array
    {
        return [['scheduled'], ['active']];
    }

    public function test_open_attempt_survives_moved_start_and_staff_can_preview_before_start(): void
    {
        $attempt = $this->start();
        $this->exam->update(['start_time' => now()->addHour()]);
        $this->post($this->url('start'))->assertRedirect($this->url('show'));
        $this->get($this->url('show'))->assertOk()->assertSee($this->question->question);
        $this->assertSame($attempt->id, $this->exam->studentExams()->sole()->id);

        $this->actingAs($this->createSuperAdmin())->get(route('admin.exams.show', $this->exam))
            ->assertOk()->assertSee($this->question->question);
    }

    public function test_prefetch_never_changes_the_attempt_even_if_overdue(): void
    {
        $attempt = $this->start();
        $snapshot = $attempt->getAttributes();
        $this->travel(6)->minutes();
        foreach (['Sec-Purpose' => 'prefetch;prerender', 'Purpose' => 'prefetch', 'X-Moz' => 'Prefetch'] as $header => $value) {
            $this->get($this->url('show'), [$header => $value])->assertStatus(503);
        }
        $this->assertSame($snapshot, $attempt->fresh()->getAttributes());
        $this->assertSame(0, $attempt->exitAttempts()->count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('returnWindows')]
    public function test_return_windows(bool $reported, int $seconds, string $type): void
    {
        $attempt = $this->start();
        if ($reported) {
            $this->exit($attempt, 'page_closed', 1)->assertJsonPath('count', 0);
        }

        $this->travel($seconds)->seconds();
        $this->get($this->url('show'))->assertOk();
        $this->assertSame($type, $attempt->exitAttempts()->sole()->attempt_type);
        $this->assertSame((int) ($type !== 'refresh'), $attempt->fresh()->exit_attempts_count);
        $this->assertNull($attempt->fresh()->left_at);
    }

    public static function returnWindows(): array
    {
        return [
            'reported just before cutoff' => [true, 14, 'refresh'],
            'reported at cutoff' => [true, 15, 'refresh'],
            'reported after cutoff' => [true, 16, 'beforeunload'],
            'unreported just before cutoff' => [false, 59, 'refresh'],
            'unreported at cutoff' => [false, 60, 'refresh'],
            'unreported after cutoff' => [false, 61, 'beforeunload'],
        ];
    }

    public function test_three_free_refreshes_then_each_refresh_counts_and_badge_excludes_free_rows(): void
    {
        $attempt = $this->start();
        for ($number = 1; $number <= 5; $number++) {
            $this->exit($attempt->refresh(), 'page_closed', $number);
            $this->get($this->url('show'))->assertOk();
        }

        $this->assertSame(5, $attempt->fresh()->refresh_count);
        $this->assertSame(['refresh', 'refresh', 'refresh', 'repeated_refresh', 'repeated_refresh'],
            $attempt->exitAttempts()->orderBy('id')->pluck('attempt_type')->all());
        $this->assertSame([0, 0, 0, 1, 2], $attempt->exitAttempts()->orderBy('id')->pluck('attempt_count')->all());

        $this->actingAs($this->createSuperAdmin())->get(route('admin.exams.results', $this->exam))
            ->assertOk()->assertSee('badge bg-danger">2 محاولة', false)
            ->assertSee('تحديث الصفحة')->assertSee('تحديث متكرر للصفحة');
    }

    public function test_other_session_counts_without_allowance_unless_away_was_counted(): void
    {
        $attempt = $this->start();
        $this->exit($attempt, 'page_closed', 1);
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->get($this->url('show'))->assertOk();
        $this->assertSame('other_session', $attempt->exitAttempts()->sole()->attempt_type);
        $this->assertSame(0, $attempt->fresh()->refresh_count);

        $this->exit($attempt->refresh(), 'tab_hidden', 2);
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->get($this->url('show'))->assertOk();
        $this->assertSame(['other_session', 'tab_hidden'], $attempt->exitAttempts()->orderBy('id')->pluck('attempt_type')->all());
    }

    public function test_focus_and_back_exits_count_once_and_phone_discard_does_not_add_an_exit(): void
    {
        $attempt = $this->start();
        $data = [
            'token' => $attempt->session_token,
            'events' => [
                ['type' => 'window_blur', 'event' => 1],
                ['type' => 'back_navigation', 'event' => 2],
                ['type' => 'tab_hidden', 'event' => 3],
                ['type' => 'page_closed', 'event' => 4],
            ],
        ];
        $this->postJson($this->url('exit-attempt'), $data)->assertJsonPath('count', 3);
        $this->postJson($this->url('exit-attempt'), $data)->assertJsonPath('count', 3);
        $this->assertNull($attempt->fresh()->last_seen_at);
        $this->assertNull($attempt->fresh()->left_at);
        $this->travel(20)->seconds();
        $this->get($this->url('show'))->assertOk();
        $this->assertSame(['window_blur', 'back_navigation', 'tab_hidden'],
            $attempt->exitAttempts()->orderBy('id')->pluck('attempt_type')->all());
    }

    public function test_exit_reload_exit_counts_twice_and_stale_page_can_only_report_multi_tab(): void
    {
        $attempt = $this->start();
        $this->exit($attempt, 'tab_hidden', 1)->assertJsonPath('count', 1);
        $this->get($this->url('show'))->assertOk();
        $this->exit($attempt, 'window_blur', 20)->assertJsonPath('count', 1);
        $this->exit($attempt, 'page_closed', 21)->assertJsonPath('count', 1);
        $this->assertSame(1, $attempt->fresh()->last_exit_event);
        $this->exit($attempt, 'multi_tab', 2)->assertJsonPath('count', 2);
        $this->exit($attempt, 'multi_tab', 2)->assertJsonPath('count', 2);
        $this->assertSame(['tab_hidden', 'multi_tab'], $attempt->exitAttempts()->orderBy('id')->pluck('attempt_type')->all());

        $this->exit($attempt->refresh(), 'tab_hidden', 3)->assertJsonPath('count', 3);
        $this->get($this->url('show'))->assertOk();
        $this->exit($attempt->refresh(), 'tab_hidden', 4)->assertJsonPath('count', 4);
    }

    public function test_heartbeats_only_track_a_visible_page_and_never_cancel_a_close(): void
    {
        $attempt = $this->start();
        $started = $attempt->last_seen_at;
        $this->travel(10)->seconds();
        $this->heartbeat($attempt, true)->assertJsonPath('valid', true);
        $this->assertTrue($attempt->fresh()->last_seen_at->eq($started));
        $this->travel(1)->second();
        $this->heartbeat($attempt, false)->assertJsonPath('valid', true);
        $this->assertTrue($attempt->fresh()->last_seen_at->eq($started));
        $this->heartbeat($attempt, true)->assertJsonPath('valid', true);
        $this->assertTrue($attempt->fresh()->last_seen_at->eq(now()));
        $this->assertTrue($attempt->fresh()->updated_at->eq($attempt->updated_at));
        $this->assertSame(0, $attempt->exitAttempts()->count());

        $this->exit($attempt, 'page_closed', 1);
        $this->heartbeat($attempt, true)->assertJsonPath('valid', true);
        $this->travel(16)->seconds();
        $this->artisan('exams:finish-overdue')->assertSuccessful();
        $this->assertSame('beforeunload', $attempt->exitAttempts()->sole()->attempt_type);
    }

    public function test_scheduler_settles_once_after_the_boundary_even_without_a_clock(): void
    {
        $this->exam->update(['duration_minutes' => null]);
        $attempt = $this->start();
        $this->exit($attempt, 'page_closed', 1);
        $this->travel(15)->seconds();
        $this->artisan('exams:finish-overdue')->expectsOutput('finalized: 0')->assertSuccessful();
        $this->assertSame(0, $attempt->exitAttempts()->count());

        $this->travel(1)->second();
        $this->artisan('exams:finish-overdue')->expectsOutput('finalized: 0')->assertSuccessful();
        $this->artisan('exams:finish-overdue')->expectsOutput('finalized: 0')->assertSuccessful();
        $this->get($this->url('show'))->assertOk();
        $this->assertSame('beforeunload', $attempt->exitAttempts()->sole()->attempt_type);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('finalizers')]
    public function test_page_closed_saves_answers_and_exit_limit_submits_them(string $finalizer): void
    {
        $this->exam->update(['max_exit_attempts' => 1]);
        $attempt = $this->start();
        $this->exit($attempt, 'page_closed', 10, [
            'answers' => [$this->question->id => 'صح'],
            'revisions' => [$this->question->id => 9],
        ])->assertJsonPath('auto_ended', false);
        $this->assertSame('صح', $attempt->answers()->sole()->answer);

        $this->travel(16)->seconds();
        if ($finalizer === 'scheduler') {
            $this->artisan('exams:finish-overdue')->expectsOutput('finalized: 1')->assertSuccessful();
            $this->artisan('exams:finish-overdue')->expectsOutput('finalized: 0')->assertSuccessful();
        } else {
            $this->get($this->url('show'))->assertRedirect($this->url('result'));
        }
        $this->assertTrue($attempt->fresh()->auto_ended);
        $this->assertSame('2.00', $attempt->fresh()->score);
        $this->assertSame(1, $attempt->exitAttempts()->count());
    }

    public static function finalizers(): array
    {
        return [['open'], ['scheduler']];
    }

    public function test_reopen_resets_presence_and_refresh_allowance(): void
    {
        $attempt = $this->start();
        $this->get($this->url('show'))->assertOk();
        $this->exit($attempt->refresh(), 'page_closed', 1);
        $this->postJson($this->url('submit'), ['token' => $attempt->session_token])->assertJsonPath('status', 'submitted');

        $this->actingAs($this->createSuperAdmin())->post(route('admin.exams.attempts.reopen', [$this->exam, $attempt]))
            ->assertSessionHas('success');
        $this->assertSame([
            'last_seen_at' => null, 'left_at' => null, 'page_session' => null, 'last_exit_event' => 0, 'refresh_count' => 0,
        ], $attempt->fresh()->only(['last_seen_at', 'left_at', 'page_session', 'last_exit_event', 'refresh_count']));
    }
}
