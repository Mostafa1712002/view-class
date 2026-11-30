<?php

namespace Tests\Feature\ReportsCenter;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\ClassRoom;
use App\Models\InternalMail;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

final class TeacherReportsTest extends TestCase
{
    use DatabaseTransactions;

    private const ROOT = '/admin/reports-center/teachers/';

    private const WEEK = '?period=weekly&date=2026-11-30';

    private const STAMP = '2026-11-30 08:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql' || DB::getDatabaseName() !== 'viewclass_reports_test') {
            $this->markTestSkipped('Run against the migrated viewclass_reports_test MySQL database.');
        }
    }

    public function test_teacher_reports_compute_counts_and_scope_teachers_and_drills(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(12, 0));
        $home = $this->fixture();
        $foreign = $this->fixture();
        $teacher = $home['teacher'];
        $this->actingAs($home['admin']);

        $this->getJson(self::ROOT.'performance/data'.self::WEEK)->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.exams', 1)->assertJsonPath('rows.0.exams_rate', 100)
            ->assertJsonPath('rows.0.assignments_rate', 100)->assertJsonPath('rows.0.virtual_classes_rate', 100)
            ->assertJsonPath('rows.0.videos_rate', null)->assertJsonPath('rows.0.attachments_rate', null)
            ->assertJsonPath('rows.0.student_count', 1)->assertJsonPath('rows.0.teacher_login_rate', 20)
            ->assertJsonPath('totals.period_count', 3);
        $this->getJson(self::ROOT.'weekly/data?date=2026-11-30')->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('meta.from', '2026-11-29')->assertJsonPath('meta.to', '2026-12-03')
            ->assertJsonPath('rows.0.preps', 1)->assertJsonPath('rows.0.plans', 2)
            ->assertJsonPath('rows.0.assignments_target', 50);
        $this->getJson(self::ROOT.'weekly/picker?date=2026-11-30')->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0._select_id', $teacher->id);
        $this->postJson(self::ROOT.'weekly/data', ['date' => '2026-11-30', 'teacher_ids' => [$foreign['teacher']->id]])
            ->assertOk()->assertJsonCount(0, 'rows');

        $this->getJson(self::ROOT.'absence/data'.self::WEEK.'&type=period')->assertOk()
            ->assertJsonPath('rows.0.excused_count', 1)->assertJsonPath('rows.0.day_presence', 1);
        $this->getJson(self::ROOT.'absence/data'.self::WEEK.'&display=presence')->assertOk()->assertJsonCount(0, 'rows');
        $this->getJson(self::ROOT.'absence/data'.self::WEEK.'&display=presence&type=day')->assertOk()
            ->assertJsonPath('rows.0.total_count', 0);
        $this->getJson(self::ROOT.'period-recording/data'.self::WEEK)->assertOk()
            ->assertJsonPath('rows.0.scheduled_periods', 2)->assertJsonPath('rows.0.recorded_periods', 1)
            ->assertJsonPath('totals.unrecorded_periods', 1);
        $this->getJson(self::ROOT.'virtual-attendance/data'.self::WEEK)->assertOk()
            ->assertJsonPath('rows.0.executed_classes', 1)->assertJsonPath('rows.0.attendees', 1);
        $this->getJson(self::ROOT.'evaluated/data'.self::WEEK)->assertOk()
            ->assertJsonPath('rows.0.evaluation_count', 2)->assertJsonPath('rows.0.average_rate', 75)
            ->assertJsonPath('rows.0.last_grade', 'Very good');
        $this->getJson(self::ROOT.'points/data?type=schools')->assertOk()
            ->assertJsonPath('rows.0.rank', 1)->assertJsonPath('rows.0.points', 12);
        $this->getJson(self::ROOT.'points/data?type=school')->assertOk()
            ->assertJsonPath('rows.0.year_points', 12)->assertJsonPath('rows.0.current_term_points', 7);
        $this->getJson(self::ROOT.'logins/data'.self::WEEK)->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.teacher_login_count', 1)->assertJsonPath('rows.0.teacher_login_ratio', 100);

        $drills = [
            'performance' => ['subjects' => 1, 'exams' => 1, 'assignments' => 1, 'videos' => 1, 'attachments' => 1,
                'virtual-classes' => 1, 'discussions' => 1, 'preps' => 1],
            'weekly' => ['teacher' => 1, 'assignments' => 1, 'videos' => 1, 'attachments' => 1],
            'virtual-attendance' => ['virtual-classes' => 1],
            'evaluated' => ['evaluations' => 2],
            'lesson-prep' => ['preps&prep_state=added' => 2, 'preps&prep_state=published' => 1, 'preps&prep_state=unpublished' => 1],
        ];
        foreach ($drills as $report => $definitions) {
            foreach ($definitions as $key => $count) {
                [$drill, $state] = array_pad(explode('&', $key, 2), 2, null);
                $path = self::ROOT."$report/drill/$drill".self::WEEK.($state ? '&tab=totals&'.$state : '').'&teacher_id=';
                $this->getJson($path.$teacher->id)->assertOk()->assertJsonCount($count, 'rows');
                $this->getJson($path.$foreign['teacher']->id)->assertOk()->assertJsonCount(0, 'rows');
            }
        }
        $this->getJson(self::ROOT.'logins/drill/users'.self::WEEK.'&school_id='.$home['school']->id)->assertOk()
            ->assertJsonCount(1, 'rows')->assertJsonPath('meta.page_size', 1000);
        $this->getJson(self::ROOT.'logins/drill/users'.self::WEEK.'&school_id='.$foreign['school']->id)->assertForbidden();
        $this->getJson(self::ROOT.'performance/drill/videos'.self::WEEK.'&teacher_id='.$teacher->id)
            ->assertOk()->assertJsonPath('rows.0.published_at', null);
        $this->getJson(self::ROOT.'performance/drill/virtual-classes'.self::WEEK.'&drill_status=scheduled&teacher_id='.$teacher->id)
            ->assertOk()->assertJsonCount(0, 'rows');
        $this->getJson(self::ROOT.'performance/data'.self::WEEK.'&class_id='.$foreign['class']->id)
            ->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_lesson_prep_states_use_date_and_published_class_subject_teacher_match(): void
    {
        $home = $this->fixture();
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(12, 0));
        $this->actingAs($home['admin']);
        $url = self::ROOT.'lesson-prep/data?tab=daily&date=';
        $this->getJson($url.'2026-11-29')->assertOk()->assertJsonPath('rows.0.chips.0.state', 'prepared')
            ->assertJsonPath('meta.stats.prepared', 1)->assertJsonPath('meta.stats.prep_rate', 100);
        $this->getJson($url.'2026-11-30')->assertOk()->assertJsonPath('rows.0.chips.0.state', 'not_yet')
            ->assertJsonPath('meta.stats.not_yet', 1)->assertJsonPath('meta.stats.unprepared', 0);
        $this->getJson($url.'2026-12-01')->assertOk()->assertJsonPath('rows.0.chips.0.state', 'not_yet')
            ->assertJsonPath('rows.0.chips.0.plan', 'Lesson A');
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(12, 0));
        $this->getJson($url.'2026-11-30')->assertOk()->assertJsonPath('rows.0.chips.0.state', 'unprepared')
            ->assertJsonPath('meta.stats.unprepared', 1);
        $this->getJson(self::ROOT.'lesson-prep/data?tab=weekly&date=2026-11-30')->assertOk()
            ->assertJsonCount(3, 'meta.tables')->assertJsonPath('meta.tables.0.totals.scheduled', 3)
            ->assertJsonPath('meta.tables.0.totals.prepared', 1)->assertJsonPath('meta.tables.0.totals.unprepared', 1)
            ->assertJsonPath('meta.tables.0.totals.not_yet', 1)->assertJsonPath('meta.tables.1.rows.0.objectives', 1)
            ->assertJsonPath('meta.tables.1.rows.0.warmup', null)->assertJsonPath('meta.tables.2.rows.0.objectives', 100);
        $this->getJson(self::ROOT.'lesson-prep/data'.self::WEEK.'&tab=totals')->assertOk()
            ->assertJsonPath('rows.0.added', 2)->assertJsonPath('rows.0.published', 1)
            ->assertJsonPath('rows.0.unpublished', 1)->assertJsonPath('rows.0.linked_content', 1);
    }

    public function test_reminder_requires_permission_and_drops_foreign_teacher_ids_at_preview_and_send(): void
    {
        $school = School::factory()->create();
        $admin = $this->user('school-admin', $school);
        $teacher = $this->user('teacher', $school);
        $outside = $this->user('teacher', School::factory()->create());
        $permission = Permission::where('slug', 'attendance.notify_parent')->firstOrFail();
        $role = $admin->roles()->firstOrFail();
        $role->revokePermission($permission);
        $this->actingAs($admin);
        $payload = [
            'kind' => 'reminder', 'selection' => 'teachers', 'ids' => [$teacher->id, $outside->id],
            'audiences' => ['teachers'], 'filters' => ['date' => '2026-11-30', 'school_ids' => [$school->id]],
        ];
        $preview = '/admin/reports-center/messages/preview';
        $send = '/admin/reports-center/messages/send';
        $this->postJson($preview, $payload)->assertForbidden();
        $this->postJson($send, $payload + ['subject' => 'Reminder', 'body' => 'Prepare lessons.'])->assertForbidden();
        $this->get(self::ROOT.'lesson-prep')->assertOk()->assertDontSee('data-message-dialog');
        $role->givePermission($permission);

        $this->postJson($preview, $payload)->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('messages.0.recipients', [$teacher->name]);
        $this->postJson($send, $payload + ['subject' => 'Reminder', 'body' => 'Prepare lessons.'])
            ->assertOk()->assertJsonPath('sent', 1);
        $this->postJson($send, array_replace($payload, ['ids' => [$outside->id]]) + ['subject' => 'Reminder', 'body' => 'Prepare lessons.'])
            ->assertOk()->assertJsonPath('sent', 0);
        $mail = InternalMail::query()->where('sender_id', $admin->id)->sole();
        $this->assertSame($school->id, $mail->school_id);
        $this->assertSame([$teacher->id], $mail->recipients()->pluck('recipient_id')->all());
        $this->assertDatabaseHas('activity_logs', ['action' => 'reports_center.message', 'model_id' => $mail->id]);
    }

    private function fixture(): array
    {
        $school = School::factory()->create();
        $admin = $this->user('school-admin', $school);
        $teacher = $this->user('teacher', $school);
        $year = AcademicYear::create([
            'school_id' => $school->id, 'name' => 'Academic year', 'is_current' => true,
            'start_date' => '2026-08-01', 'end_date' => '2027-07-01',
        ]);
        AcademicTerm::create([
            'academic_year_id' => $year->id, 'name' => 'Current term', 'is_current' => true,
            'start_date' => '2026-11-01', 'end_date' => '2027-02-01',
        ]);
        $section = Section::create(['school_id' => $school->id, 'name' => 'Grade 7', 'level' => 'intermediate']);
        $class = ClassRoom::create(['section_id' => $section->id, 'academic_year_id' => $year->id, 'name' => 'A', 'grade_level' => 7]);
        $otherClass = ClassRoom::create(['section_id' => $section->id, 'academic_year_id' => $year->id, 'name' => 'B', 'grade_level' => 7]);
        $student = $this->user('student', $school);
        $student->forceFill(['class_room_id' => $class->id, 'last_login_at' => self::STAMP])->save();
        $class->students()->attach($student->id);
        $subject = DB::table('subjects')->insertGetId(['school_id' => $school->id, 'name' => 'Math', 'grade_levels' => '[7]']);
        $teacher->forceFill(['last_login_at' => self::STAMP])->save();
        $teaching = ['teacher_id' => $teacher->id, 'subject_id' => $subject, 'class_id' => $class->id];
        $context = ['school_id' => $school->id, 'created_at' => self::STAMP];

        foreach ([0 => $class->id, 1 => $otherClass->id, 2 => $class->id] as $weekday => $classId) {
            $schedule = DB::table('schedules')->where('class_id', $classId)->value('id')
                ?? DB::table('schedules')->insertGetId(['class_id' => $classId, 'academic_year_id' => $year->id, 'is_active' => true]);
            DB::table('schedule_periods')->insert(['schedule_id' => $schedule, 'teacher_id' => $teacher->id,
                'subject_id' => $subject, 'day_of_week' => $weekday, 'period_number' => 1]);
        }
        $week = ['week_start_date' => '2026-11-29', 'week_end_date' => '2026-12-03'];
        DB::table('weekly_plans')->insert($teaching + $week + ['lesson_title' => 'Lesson A', 'is_prepared' => true,
            'objectives' => 'Learning goal', 'attachments' => '[{"path":"handout.pdf"}]']);
        DB::table('weekly_plans')->insert(array_replace($teaching, ['class_id' => $otherClass->id]) + $week
            + ['lesson_title' => 'Draft lesson B', 'is_prepared' => false]);

        Attendance::create($teaching + [
            'academic_year_id' => $year->id, 'student_id' => $student->id, 'date' => '2026-11-29', 'period' => 1, 'status' => 'present',
        ]);
        DB::table('teacher_attendances')->insert([
            $teaching + $context + ['date' => '2026-11-29', 'period' => 1, 'status' => 'excused'],
            $teaching + $context + ['date' => '2026-11-30', 'period' => null, 'status' => 'late'],
        ]);

        $exam = DB::table('exams')->insertGetId($teaching + [
            'academic_year_id' => $year->id, 'title' => 'Quiz', 'type' => 'quiz', 'total_marks' => 10,
            'created_at' => self::STAMP, 'is_published' => true,
        ]);
        DB::table('student_exams')->insert(['exam_id' => $exam, 'student_id' => $student->id,
            'started_at' => self::STAMP, 'status' => 'graded', 'submitted_at' => self::STAMP]);
        $assignment = DB::table('assignments')->insertGetId($teaching + $context + [
            'academic_year_id' => $year->id, 'title' => 'Homework', 'due_date' => '2026-12-03', 'status' => 'published',
        ]);
        DB::table('assignment_submissions')->insert([
            'assignment_id' => $assignment, 'student_id' => $student->id, 'submitted_at' => self::STAMP, 'status' => 'submitted',
        ]);
        foreach (['video', 'attachment'] as $kind) {
            DB::table('subject_contents')->insert($context + [
                'teacher_id' => $teacher->id, 'subject_id' => $subject, 'title' => ucfirst($kind), 'type' => $kind, 'is_published' => true,
            ]);
        }
        $virtual = DB::table('virtual_classes')->insertGetId($teaching + $context + [
            'created_by' => $teacher->id, 'title' => 'Virtual class', 'status' => 'completed', 'scheduled_at' => self::STAMP,
            'started_at' => self::STAMP, 'target_type' => 'students', 'class_ids' => json_encode([$class->id]),
        ]);
        DB::table('virtual_class_attendees')->insert([
            'virtual_class_id' => $virtual, 'student_id' => $student->id, 'school_id' => $school->id, 'joined_at' => self::STAMP,
        ]);
        DB::table('discussion_rooms')->insert($context + [
            'created_by' => $teacher->id, 'subject_id' => $subject, 'title' => 'Discussion', 'scope_type' => 'class', 'scope_id' => $class->id,
        ]);

        $form = DB::table('evaluation_forms')->insertGetId($context + [
            'created_by' => $admin->id, 'title' => 'Teaching', 'type' => 'percentage', 'usage_domain' => 'teacher',
        ]);
        foreach ([['2026-11-29', 70, 'Good'], ['2026-11-30', 80, 'Very good']] as [$day, $score, $grade]) {
            DB::table('evaluations')->insert($context + [
                'form_id' => $form, 'evaluator_id' => $admin->id, 'subject_type' => 'user', 'subject_id' => $teacher->id,
                'status' => 'completed', 'submitted_at' => "$day 10:00:00", 'percentage' => $score, 'grade_label' => $grade,
            ]);
        }
        foreach ([['2026-09-15', 5], ['2026-11-29', 7]] as $index => [$day, $points]) {
            DB::table('point_transactions')->insert([
                'school_id' => $school->id, 'user_id' => $teacher->id, 'rule_key' => 'manual', 'source_type' => 'manual',
                'source_id' => 0, 'revision' => $index + 1, 'points' => $points, 'kind' => 'manual', 'created_at' => "$day 08:00:00",
            ]);
        }

        return compact('school', 'admin', 'teacher', 'class');
    }

    private function user(string $role, School $school): User
    {
        $user = User::factory()->create(['school_id' => $school->id, 'language_preference' => 'ar']);
        $user->roles()->attach(Role::firstOrCreate(['slug' => $role], ['name' => $role]));

        return $user;
    }
}
