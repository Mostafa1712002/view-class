<?php

namespace Tests\Feature\ReportsCenter;

use App\Models\AcademicYear;
use App\Models\ClassRoom;
use App\Models\Role;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

final class StudentPerformanceReportTest extends TestCase
{
    use DatabaseTransactions;

    private const REPORT = '/admin/reports-center/students/performance';

    private const RANGE = '?period=custom&from=2026-11-29&to=2026-12-03';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql' || DB::getDatabaseName() !== 'viewclass_reports_test') {
            $this->markTestSkipped('Run against the migrated viewclass_reports_test MySQL database.');
        }
    }

    public function test_performance_deduplicates_enrollments_and_attempts_and_counts_distinct_login_days(): void
    {
        $school = School::factory()->create();
        $year = AcademicYear::create([
            'school_id' => $school->id, 'name' => 'Current year', 'is_current' => true,
            'start_date' => '2026-08-01', 'end_date' => '2027-07-01',
        ]);
        $section = Section::create(['school_id' => $school->id, 'name' => 'Grade seven', 'level' => 'intermediate']);
        $home = ClassRoom::create(['section_id' => $section->id, 'academic_year_id' => $year->id, 'name' => '1', 'grade_level' => 7]);
        $second = ClassRoom::create(['section_id' => $section->id, 'academic_year_id' => $year->id, 'name' => '2', 'grade_level' => 7]);
        $student = $this->user('student', $school, ['class_room_id' => $home->id, 'last_login_at' => '2026-11-30 09:00:00']);
        $anotherStudent = $this->user('student', $school, ['class_room_id' => $second->id]);
        $foreign = $this->user('student', School::factory()->create());
        $teacher = $this->user('teacher', $school);
        $admin = $this->user('school-admin', $school);
        $student->enrolledClasses()->attach([$home->id, $second->id]);
        DB::table('student_profiles')->insert(['user_id' => $student->id, 'academic_id' => 'RC-PERFORMANCE']);
        $subject = DB::table('subjects')->insertGetId([
            'school_id' => $school->id, 'name' => 'Math', 'grade_levels' => '[7]',
        ]);
        $exam = [
            'teacher_id' => $teacher->id, 'subject_id' => $subject, 'academic_year_id' => $year->id,
            'title' => 'Quiz', 'type' => 'quiz', 'total_marks' => 10, 'is_published' => true,
            'start_time' => '2026-11-30 10:00:00', 'status' => 'active',
        ];
        $assessed = DB::table('exams')->insertGetId($exam + ['class_id' => $home->id]);
        DB::table('exams')->insert($exam + ['class_id' => $second->id]);
        $targeted = DB::table('exams')->insertGetId($exam + ['class_id' => $second->id]);
        DB::table('exam_students')->insert(['exam_id' => $targeted, 'student_id' => $anotherStudent->id]);
        DB::table('student_exams')->insert([
            ['exam_id' => $assessed, 'student_id' => $student->id, 'status' => 'graded', 'attempt_number' => 1],
            ['exam_id' => $assessed, 'student_id' => $student->id, 'status' => 'submitted', 'attempt_number' => 2],
        ]);
        foreach (['2026-11-30 08:00:00', '2026-12-01 08:00:00'] as $date) {
            DB::table('activity_logs')->insert([
                'school_id' => $school->id, 'user_id' => $student->id, 'action' => 'login',
                'description' => 'Test login', 'created_at' => $date,
            ]);
        }
        DB::table('subject_contents')->insert([
            'school_id' => $school->id, 'subject_id' => $subject, 'teacher_id' => $teacher->id, 'title' => 'Worksheet',
            'type' => 'attachment', 'is_published' => true, 'created_at' => '2026-11-30 09:00:00',
        ]);

        $this->actingAs($admin);
        $this->getJson(self::REPORT.'/data'.self::RANGE.'&student_ids[]='.$student->id.'&student_ids[]='.$foreign->id)
            ->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.student_id', $student->id)
            ->assertJsonPath('rows.0.active_subjects', 1)->assertJsonPath('rows.0.exams', 2)
            ->assertJsonPath('rows.0.exam_interaction', 50)->assertJsonPath('rows.0.student_login_rate', 40)
            ->assertJsonPath('rows.0.interactive_contents', 1)->assertJsonPath('rows.0.content_interaction', null);
        $this->postJson(self::REPORT.'/data'.self::RANGE, ['student_ids' => [$student->id, $foreign->id]])
            ->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.student_id', $student->id);
        $this->getJson(self::REPORT.'/picker'.self::RANGE.'&academic_id=RC-PERFORMANCE')
            ->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0._select_id', $student->id)
            ->assertJsonPath('meta.page_size', 10);
        $this->getJson(self::REPORT.'/drill/subjects'.self::RANGE.'&student_id='.$student->id)
            ->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.attachments', 1)
            ->assertJsonPath('rows.0.attachment_interaction', null);
        $this->getJson(self::REPORT.'/drill/subjects'.self::RANGE.'&student_id='.$foreign->id)
            ->assertOk()->assertJsonCount(0, 'rows');
    }

    private function user(string $role, School $school, array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['school_id' => $school->id]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => $role], ['name' => $role]));

        return $user;
    }
}
