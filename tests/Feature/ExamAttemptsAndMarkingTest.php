<?php

namespace Tests\Feature;

use App\Models\ClassRoom;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\GradeReport;
use App\Models\JobTitle;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StudentExam;
use App\Models\StudentGradeValue;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsAwwalPlusQuestionSyncFixtures;
use Tests\TestCase;

class ExamAttemptsAndMarkingTest extends TestCase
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
            '2026_05_18_120067_card_67_grades_admin',
            '2026_06_13_000001_create_certificates_table',
            '2026_06_14_300000_create_job_title_permissions_table',
            '2026_09_05_150000_create_portfolio_entries_table',
            '2026_05_25_130001_ac_create_exam_exit_attempts_table',
            '2026_05_25_130002_ac_add_session_token_to_student_exams_table',
            '2026_06_15_100000_add_max_exit_attempts_to_exams_table',
            '2026_07_11_120000_create_class_teacher_table',
            '2026_07_11_130000_add_gender_to_classes_table',
            '2026_07_25_000100_add_result_to_class_student_table',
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
        DB::table('class_student')->insert(['class_id' => $this->class->id, 'student_id' => $this->student->id]);
        $this->class->academicYear->update(['school_id' => $this->student->school_id, 'is_current' => true]);
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->actingAs($this->student);

        $this->exam = Exam::factory()->create([
            'title' => 'اختبار تجريبي فريد',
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

    private function url(string $action): string
    {
        return route('student.exams.'.$action, $this->exam);
    }

    private function start(): StudentExam
    {
        $this->post($this->url('start'))->assertRedirect($this->url('show'));
        $this->get($this->url('show'))->assertOk();

        return $this->exam->studentExams()->latest('attempt_number')->firstOrFail();
    }

    private function send(string $action, StudentExam $attempt, array $answers = [], array $extra = []): TestResponse
    {
        return $this->postJson($this->url($action), $extra + [
            'token' => $attempt->session_token,
            'answers' => $answers,
            'revisions' => array_fill_keys(array_keys($answers), 10),
        ]);
    }

    private function submit(StudentExam $attempt, array $answers = []): StudentExam
    {
        $this->send('submit', $attempt, $answers)->assertJsonPath('status', 'submitted');

        return $attempt->refresh();
    }

    public function test_attempts_have_independent_clocks_answers_and_exits_and_only_the_limit_can_start(): void
    {
        $this->exam->update(['attempts_allowed' => 2, 'max_exit_attempts' => 1]);
        $first = $this->start();
        $this->send('exit-attempt', $first, [$this->question->id => 'صح'], [
            'events' => [['type' => 'tab_hidden', 'event' => 11]],
        ])->assertJsonPath('auto_ended', true);
        $first->refresh();
        $snapshot = $first->getAttributes();
        $this->get($this->url('show'))->assertSee('المحاولة 2 من 2')->assertSee('تُحتسب أعلى درجة');
        $this->get($this->url('result'))->assertSee('محاولة جديدة')->assertDontSee('مراجعة الإجابات</div>', false);

        $this->travel(1)->minute();
        $second = $this->start();
        $this->assertTrue($second->clock_started_at->eq(now()));
        $this->assertSame(300000, $second->remainingMs());
        $this->assertSame(0, $second->exitAttempts()->count());
        $this->assertSame(0, $second->refresh_count);
        $this->assertSame(0, $second->answers()->count());

        $this->send('answers', $first, [$this->question->id => 'صح'])->assertJsonPath('status', 'superseded');
        $this->send('submit', $first, [$this->question->id => 'صح'])->assertJsonPath('status', 'superseded');
        $this->send('exit-attempt', $first, [$this->question->id => 'صح'], [
            'events' => [['type' => 'multi_tab', 'event' => $first->submitted_at->getTimestampMs()]],
        ])->assertJsonPath('logged', false);
        $this->assertSame(0, $second->exitAttempts()->count());
        $this->assertSame(0, $second->answers()->count());
        $this->get($this->url('result'))->assertSee('المحتسبة')->assertSee('جاري')
            ->assertDontSee('محاولة جديدة')->assertDontSee('مراجعة الإجابات</div>', false);

        $admin = $this->createSuperAdmin();
        $this->actingAs($admin)->post(route('admin.exams.attempts.reopen', [$this->exam, $first]))
            ->assertSessionHas('error', 'لا يمكن إعادة فتح هذه المحاولة لأن للطالب محاولة أخرى جارية.');
        $this->actingAs($this->student);
        $this->submit($second, [$this->question->id => 'خطأ']);
        $this->assertSame('خطأ', $second->answers()->sole()->answer);
        $this->assertSame('صح', $first->answers()->sole()->answer);
        $this->assertSame($snapshot, $first->fresh()->getAttributes());
        $this->assertSame(1, $first->exitAttempts()->count());

        $this->get($this->url('result'))->assertViewHas('attempt', fn ($row) => $row->is($second))->assertSee('المحتسبة');
        $this->get($this->url('result').'?attempt=1')->assertViewHas('attempt', fn ($row) => $row->is($first))
            ->assertSee('مراجعة الإجابات');
        $this->get($this->url('show'))->assertRedirect($this->url('result'));
        $this->post($this->url('start'))->assertRedirect($this->url('result'));
        $this->assertSame(2, $this->exam->studentExams()->count());
    }

    public function test_completed_exam_denies_first_and_later_starts_but_open_work_continues_and_activation_restores_access(): void
    {
        $admin = $this->createSuperAdmin();
        $this->exam->update(['start_time' => now()->addMinute(), 'status' => 'completed']);
        $this->assertTeacherEnded();
        $this->travel(2)->minutes();
        $this->assertTeacherEnded();
        $this->assertSame(0, $this->exam->studentExams()->count());
        $this->get(route('student.exams'))->assertSee('انتهى الاختبار')->assertDontSee('دخول الاختبار');

        $this->actingAs($admin)->get(route('admin.exams.show', $this->exam))->assertSee('تفعيل الاختبار');
        $this->post(route('admin.exams.activate', $this->exam))->assertSessionHas('success');
        $attempt = $this->actingAs($this->student)->start();
        $this->actingAs($admin)->post(route('admin.exams.complete', $this->exam))->assertSessionHas('success');
        $this->actingAs($this->student)->get($this->url('show'))->assertOk();
        $this->post($this->url('start'))->assertRedirect($this->url('show'));
        $this->send('answers', $attempt->refresh(), [$this->question->id => 'صح'])->assertJsonPath('status', 'saved');
        $this->submit($attempt, [$this->question->id => 'صح']);
        $this->get($this->url('show'))->assertRedirect($this->url('result'));
        $this->post($this->url('start'))->assertRedirect($this->url('result'));
        $this->get(route('student.exams'))->assertSee('تم التسليم')->assertDontSee('محاولة جديدة');
        $this->assertSame(1, $this->exam->studentExams()->count());
        $this->travel(2)->minutes();
        $this->actingAs($admin)->post(route('admin.exams.activate', $this->exam))->assertSessionHas('success');
        $this->actingAs($this->student)->get(route('student.exams'))->assertSee('محاولة جديدة');
        $this->assertSame(2, $this->start()->attempt_number);
    }

    private function assertTeacherEnded(): void
    {
        $this->get($this->url('show'))->assertRedirect(route('student.exams'))->assertSessionHas('error', 'أنهى المعلم هذا الاختبار.');
        $this->post($this->url('start'))->assertRedirect(route('student.exams'))->assertSessionHas('error', 'أنهى المعلم هذا الاختبار.');
    }

    public function test_scheduled_exam_waits_then_opens_without_activation_and_end_time_blocks_new_attempts(): void
    {
        $this->exam->update(['status' => 'scheduled', 'start_time' => now()->addMinute(), 'end_time' => now()->addMinutes(2)]);
        $this->get($this->url('show'))->assertViewIs('student.exam-waiting');
        $this->post($this->url('start'))->assertRedirect($this->url('show'));
        $this->assertSame(0, $this->exam->studentExams()->count());
        $this->travel(1)->minute();
        $this->get($this->url('show'))->assertViewIs('student.exam-take');
        $attempt = $this->submit($this->start());
        $this->travel(2)->minutes();
        $this->get($this->url('show'))->assertRedirect($this->url('result'));
        $this->post($this->url('start'))->assertRedirect($this->url('result'));
        $this->assertSame(1, $this->exam->studentExams()->count());

        $attempt->delete();
        $this->get($this->url('show'))->assertRedirect(route('student.exams'))->assertSessionHas('error', 'انتهى وقت هذا الاختبار.');
        $this->post($this->url('start'))->assertRedirect(route('student.exams'))->assertSessionHas('error', 'انتهى وقت هذا الاختبار.');
        $this->assertSame(0, $this->exam->studentExams()->count());
    }

    public function test_review_becomes_available_when_the_window_closes_on_an_untimed_attempt(): void
    {
        $this->exam->update(['duration_minutes' => null, 'end_time' => now()->addMinute()]);
        $this->submit($this->start(), [$this->question->id => 'صح']);
        $open = $this->start();
        $this->get($this->url('result'))->assertDontSee('مراجعة الإجابات</div>', false);

        $this->travel(2)->minutes();
        $this->get($this->url('result'))->assertSee('مراجعة الإجابات</div>', false);
        $this->assertNull($open->fresh()->submitted_at);
    }

    public function test_counted_prefers_highest_later_tie_and_latest_submission_and_keeps_input_order(): void
    {
        $make = fn (int $id, int $exam, int $student, int $number, string $status, ?float $score = null) => (new StudentExam)->forceFill([
            'id' => $id, 'exam_id' => $exam, 'student_id' => $student, 'attempt_number' => $number, 'status' => $status, 'score' => $score,
            'submitted_at' => in_array($status, ['submitted', 'graded'], true) ? now() : null,
        ]);
        $ids = fn (StudentExam ...$attempts) => StudentExam::counted(collect($attempts))->pluck('id')->all();

        $high = $make(1, 1, 1, 1, 'graded', 9);
        $low = $make(2, 1, 1, 2, 'graded', 8);
        $tie = $make(3, 1, 1, 3, 'graded', 9);
        $awaiting = $make(4, 1, 1, 4, 'submitted', 20);
        $otherStudent = $make(5, 1, 2, 1, 'not_started');
        $zero = $make(6, 2, 1, 1, 'graded', 0);
        $open = $make(7, 2, 1, 2, 'in_progress', 5);

        $this->assertSame([5, 1], $ids($otherStudent, $high));
        $this->assertSame([1], $ids($low, $awaiting, $high));
        $this->assertSame([5, 3, 6], $ids($high, $open, $otherStudent, $tie, $zero, $awaiting));
        $this->assertSame([4], $ids($awaiting, $make(8, 1, 1, 5, 'in_progress')));
    }

    public function test_student_pages_and_grade_transfer_use_the_counted_grade(): void
    {
        $first = $this->submit($this->start(), [$this->question->id => 'صح']);
        $this->travel(1)->minute();
        $this->submit($this->start(), [$this->question->id => 'خطأ']);
        $this->assertStudentGrades($first);

        $report = GradeReport::create([
            'school_id' => $this->student->school_id, 'class_id' => $this->class->id, 'title' => 'كشف الاختبار',
        ]);
        $column = $report->columns()->create(['title' => 'الدرجة', 'max_score' => 10]);
        $this->actingAs($this->createSuperAdmin())->post(route('admin.exams.push-to-grade-report', $this->exam), [
            'grade_report_id' => $report->id, 'grade_report_column_id' => $column->id,
        ])->assertRedirect(route('admin.exams.results', $this->exam))->assertSessionHas('success');
        $this->assertEquals(10, StudentGradeValue::sole()->score);
        $this->get(route('admin.exams.show', $this->exam))->assertViewHas('counted', fn ($results) => $results->sole()->is($first));
        $this->get(route('admin.exams.results', $this->exam))->assertViewHas('counted', fn ($results) => $results->sole()->is($first));
    }

    private function assertStudentGrades(StudentExam $attempt): void
    {
        foreach ([
            'student.exams' => 'completedExams',
            'student.dashboard' => 'recentExamResults',
            'student.reports.exam-schedule' => 'resultsByExam',
            'student.portfolio' => 'examResults',
        ] as $route => $variable) {
            $this->get(route($route))->assertOk()->assertViewHas($variable, fn ($results) => $results->sole()->is($attempt))
                ->assertSee($attempt->status === 'submitted' ? 'بانتظار التصحيح' : $attempt->score);
        }
    }

    private function manualAttempt(): StudentExam
    {
        $this->exam->update(['attempts_allowed' => 1, 'total_marks' => 11, 'show_results' => true]);
        $this->question->update(['type' => 'multiple_choice', 'options' => ['أ', 'ب'], 'correct_answer' => 'أ']);
        $essay = $this->exam->questions()->create([
            'question' => 'سؤال مقالي خاص', 'type' => 'essay', 'correct_answer' => 'نموذج الإجابة', 'marks' => 5, 'order' => 2,
        ]);
        $this->exam->questions()->create(['question' => 'إجابة قصيرة خاصة', 'type' => 'short_answer', 'marks' => 4, 'order' => 3]);

        return $this->submit($this->start(), [
            $this->question->id => 'أ', $essay->id => "<!--rich--><strong>عبارة</strong>\nسطر آخر",
        ]);
    }

    private function markingUrl(StudentExam $attempt, string $action = 'mark', string $prefix = 'admin'): string
    {
        return route($prefix.'.exams.attempts.'.$action, [$this->exam, $attempt]);
    }

    public function test_partial_marking_hides_manual_marks_and_all_marked_calculates_grade_and_shows_feedback(): void
    {
        $attempt = $this->manualAttempt();
        [$essay, $short] = $attempt->manualAnswers()->values()->all();
        $stamp = ['submitted_at' => $attempt->submitted_at->toDateTimeString()];
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin)->get(route('admin.exams.results', $this->exam))
            ->assertSee('تصحيح الإجابات')->assertSee('بانتظار التصحيح (1)');
        $this->get($this->markingUrl($attempt, 'marking'))->assertOk()->assertSee('لم يُجب')
            ->assertSee('نموذج الإجابة')->assertSee('&lt;strong&gt;عبارة&lt;/strong&gt;<br', false)
            ->assertDontSee('<strong>عبارة</strong>', false)
            ->assertDontSee($this->question->question);
        $this->put($this->markingUrl($attempt), $stamp + [
            'marks' => [$essay->id => '3.13', $short->id => ''],
            'feedback' => [$essay->id => 'ملاحظة خاصة'],
        ])->assertRedirect(route('admin.exams.results', $this->exam));
        $this->assertSame('submitted', $attempt->refresh()->status);
        $this->assertSame('3.13', $essay->fresh()->marks_obtained);
        $this->actingAs($this->student)->get($this->url('result'))->assertSee('بانتظار التصحيح')
            ->assertDontSee('3.13')->assertDontSee('ملاحظة خاصة')->assertDontSee('<strong>عبارة</strong>', false);
        $this->assertStudentGrades($attempt);

        $this->actingAs($admin)->put($this->markingUrl($attempt), $stamp + [
            'marks' => [$short->id => 0],
        ])->assertSessionHas('success');
        $this->assertSame('0.00', $short->fresh()->marks_obtained);
        $this->assertSame('graded', $attempt->refresh()->status);
        $this->assertSame('5.13', $attempt->score);
        $this->assertSame('46.64', $attempt->percentage);
        $this->get(route('admin.exams.results', $this->exam))->assertSee('تعديل التصحيح')->assertDontSee('بانتظار التصحيح (1)');
        $this->actingAs($this->student)->get($this->url('result'))->assertSee('3.13 / 5')->assertSee('ملاحظة خاصة');
        $this->actingAs($admin)->putJson($this->markingUrl($attempt), $stamp + [
            'marks' => [$essay->id => 5],
        ])->assertUnprocessable()->assertJsonValidationErrors('marks.'.$short->id);
        $this->assertSame('5.13', $attempt->fresh()->score);
        $this->put($this->markingUrl($attempt), $stamp + [
            'marks' => [$essay->id => 5, $short->id => 4],
        ])->assertSessionHas('success');
        $this->assertSame('11.00', $attempt->fresh()->score);
    }

    public function test_invalid_marks_are_atomic_including_foreign_and_auto_graded_answers_and_stale_submissions(): void
    {
        $attempt = $this->manualAttempt();
        [$essay, $short] = $attempt->manualAnswers()->values()->all();
        $choice = $attempt->answers()->where('question_id', $this->question->id)->sole();
        $this->exam->update(['attempts_allowed' => 2]);
        $second = $this->submit($this->start());
        $foreign = $second->manualAnswers()->first();
        $stamp = ['submitted_at' => $attempt->submitted_at->toDateTimeString()];
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        foreach ([-1, '4.01', 'نص', '1.001'] as $bad) {
            $this->putJson($this->markingUrl($attempt), $stamp + ['marks' => [$essay->id => 1, $short->id => $bad]])
                ->assertUnprocessable()->assertJsonValidationErrors('marks.'.$short->id);
        }
        foreach ([$choice, $foreign] as $other) {
            $this->putJson($this->markingUrl($attempt), $stamp + ['marks' => [$essay->id => 1, $other->id => 0]])
                ->assertUnprocessable()->assertJsonValidationErrors('marks');
        }
        $this->travel(1)->minute();
        $this->post(route('admin.exams.attempts.reopen', [$this->exam, $attempt]))->assertSessionHas('success');
        $this->actingAs($this->student)->get($this->url('show'))->assertOk();
        $this->submit($attempt->refresh());
        $this->actingAs($admin);
        $this->putJson($this->markingUrl($attempt), $stamp + ['marks' => [$essay->id => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors('submitted_at');
        $this->assertNull($essay->fresh()->marks_obtained);
        $this->assertNull($short->fresh()->marks_obtained);
        $this->assertSame('2.00', $choice->fresh()->marks_obtained);
        $this->assertSame('2.00', $attempt->fresh()->score);

        $this->from($this->markingUrl($attempt, 'marking'))->put($this->markingUrl($attempt), [
            'submitted_at' => $attempt->submitted_at->toDateTimeString(), 'marks' => [$short->id => 'نص'],
            'feedback' => [$short->id => 'ملاحظة محفوظة'],
        ])->assertSessionHasErrors('marks.'.$short->id);
        $this->get($this->markingUrl($attempt, 'marking'))->assertSee('value="نص"', false)
            ->assertSee('ملاحظة محفوظة')->assertSee('أدخل الدرجة بالأرقام.');
    }

    public function test_marking_uses_exam_ownership_school_and_staff_permissions_and_attempt_belongs_to_exam(): void
    {
        $attempt = $this->manualAttempt();
        $school = $this->class->section->school;
        $teacher = $this->createTeacher($school);
        $this->exam->update(['teacher_id' => $teacher->id]);
        $this->actingAs($teacher)->get($this->markingUrl($attempt, 'marking', 'teacher'))->assertOk();
        $stamp = ['submitted_at' => $attempt->submitted_at->toDateTimeString()];
        $this->put($this->markingUrl($attempt, 'mark', 'teacher'), $stamp)->assertSessionHas('success');
        $otherTeacher = User::factory()->create(['school_id' => $school->id]);
        $otherTeacher->roles()->attach(Role::where('slug', 'teacher')->firstOrFail());
        $this->actingAs($otherTeacher)->get($this->markingUrl($attempt, 'marking', 'teacher'))->assertForbidden();
        $this->putJson($this->markingUrl($attempt, 'mark', 'teacher'), $stamp)->assertForbidden();

        $title = JobTitle::create(['school_id' => $school->id, 'slug' => 'exam-staff', 'name_ar' => 'موظف', 'name_en' => 'Staff']);
        $staff = User::factory()->create(['school_id' => $school->id, 'job_title_id' => $title->id]);
        $staff->roles()->attach(Role::firstOrCreate(['slug' => 'staff'], ['name' => 'موظف']));
        $title->permissions()->attach(Permission::firstOrCreate(['slug' => 'exams.view'], ['name' => 'عرض الاختبارات', 'group' => 'exams']));
        $this->actingAs($staff)->get(route('admin.exams.results', $this->exam))->assertOk()->assertDontSee('تصحيح الإجابات');
        $this->get($this->markingUrl($attempt, 'marking'))->assertForbidden();
        $this->putJson($this->markingUrl($attempt), $stamp)->assertForbidden();
        $title->permissions()->attach(Permission::firstOrCreate(['slug' => 'exams.edit'], ['name' => 'تعديل الاختبارات', 'group' => 'exams']));
        $this->get($this->markingUrl($attempt, 'marking'))->assertOk();
        $this->put($this->markingUrl($attempt), $stamp)->assertSessionHas('success');

        $this->actingAs($this->createSchoolAdmin($school))->get($this->markingUrl($attempt, 'marking'))->assertOk();
        $this->put($this->markingUrl($attempt), $stamp)->assertSessionHas('success');
        $otherExam = $this->exam->replicate();
        $otherExam->save();
        $this->get(route('admin.exams.attempts.marking', [$otherExam, $attempt]))->assertNotFound();
        $this->putJson(route('admin.exams.attempts.mark', [$otherExam, $attempt]), $stamp)->assertNotFound();
    }

    public function test_imported_short_answer_grade_without_answers_is_displayed_and_cannot_be_marked(): void
    {
        $this->exam->update(['attempts_allowed' => 1]);
        $this->question->update(['type' => 'short_answer']);
        $attempt = $this->exam->studentExams()->create([
            'student_id' => $this->student->id, 'submitted_at' => now(), 'status' => 'graded', 'score' => 1.75, 'percentage' => 87.5,
        ]);
        $this->assertStudentGrades($attempt);
        $this->get($this->url('result'))->assertSee('1.75')->assertDontSee('بانتظار التصحيح');
        $this->exam->update(['status' => 'completed', 'end_time' => now()->subMinute()]);
        $this->get(route('student.exams'))->assertViewHas('upcomingExams', fn ($exams) => $exams->isEmpty());
        $this->get($this->url('show'))->assertRedirect($this->url('result'));
        $this->actingAs($this->createSuperAdmin())->get(route('admin.exams.results', $this->exam))
            ->assertSee('87.5%')->assertDontSee('بانتظار التصحيح')->assertDontSee('تعديل التصحيح')->assertDontSee('تصحيح الإجابات');
        $this->get(route('admin.exams.show', $this->exam))->assertSee('87.5%')->assertDontSee('بانتظار التصحيح');
        $this->get($this->markingUrl($attempt, 'marking'))->assertNotFound();
        $this->putJson($this->markingUrl($attempt), ['submitted_at' => $attempt->submitted_at->toDateTimeString()])->assertNotFound();
        $this->assertSame('1.75', $attempt->fresh()->score);
    }
}
