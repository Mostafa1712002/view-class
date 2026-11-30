<?php

namespace Tests\Feature\ReportsCenter;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\ClassRoom;
use App\Models\Role;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

final class PointsAndLoginReportsTest extends TestCase
{
    use DatabaseTransactions;

    private const ROOT = '/admin/reports-center/students';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'viewclass_reports_test') {
            $this->markTestSkipped('Run against the migrated viewclass_reports_test MySQL database.');
        }
    }

    public function test_points_use_the_academic_calendar_and_deduplicate_class_memberships(): void
    {
        $school = School::factory()->create();
        $other = School::factory()->create();
        $year = AcademicYear::create([
            'school_id' => $school->id, 'name' => 'Academic year', 'start_date' => '2026-08-01',
            'end_date' => '2027-07-01', 'is_current' => true,
        ]);
        $first = AcademicTerm::create([
            'academic_year_id' => $year->id, 'name' => 'First term', 'start_date' => '2026-08-01',
            'end_date' => '2026-10-31', 'sort_order' => 1,
        ]);
        $current = AcademicTerm::create([
            'academic_year_id' => $year->id, 'name' => 'Second term', 'start_date' => '2026-11-01',
            'end_date' => '2027-02-01', 'sort_order' => 2, 'is_current' => true,
        ]);
        $section = Section::create(['school_id' => $school->id, 'name' => 'Grade one', 'level' => 'intermediate']);
        $class = ClassRoom::create(['section_id' => $section->id, 'academic_year_id' => $year->id, 'name' => 'A', 'grade_level' => 7]);
        $high = $this->user('student', $school, ['class_room_id' => $class->id]);
        $zero = $this->user('student', $school);
        $low = $this->user('student', $school, ['class_room_id' => $class->id]);
        $class->students()->attach([$high->id, $zero->id]);
        $this->transaction($school, $high, 1, 11, '2026-09-15');
        $this->transaction($school, $high, 2, 7, '2026-11-30');
        $this->transaction($school, $high, 3, 50, '2026-07-31');
        $this->transaction($other, $high, 4, 100, '2026-11-30');
        $this->transaction($school, $low, 1, -3, '2026-11-30');

        $this->actingAs($this->user('school-admin', $school));
        $data = self::ROOT.'/points/data';
        $this->getJson($data.'?type=grades&date=2030-01-01')->assertOk()
            ->assertJsonPath('rows.0._id', $high->id)->assertJsonPath('rows.0.rank', 1)
            ->assertJsonPath('rows.0.term_points', 7)->assertJsonPath('rows.0.year_points', 18)
            ->assertJsonPath('rows.1._id', $zero->id)->assertJsonPath('rows.1.year_points', 0)
            ->assertJsonPath('rows.2._id', $low->id)->assertJsonPath('rows.2.year_points', -3);
        $this->getJson($data.'?type=schools')->assertOk()->assertJsonPath('rows.0.points', 18);
        $this->getJson($data.'?type=school')->assertOk()
            ->assertJsonPath('columns.3.label', 'First term')->assertJsonPath('columns.4.label', 'Second term')
            ->assertJsonPath('rows.0.term_'.$first->id, 11)->assertJsonPath('rows.0.term_'.$current->id, 7);
        $this->getJson($data.'?type=classes')->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.average_points', 5);
    }

    public function test_logins_count_distinct_active_students_and_scope_the_users_drill(): void
    {
        $school = School::factory()->create();
        $other = School::factory()->create();
        $active = ['is_active' => true, 'status' => 'active'];
        $tracked = $this->user('student', $school, $active);
        $legacy = $this->user('student', $school, $active + ['last_login_at' => '2026-11-30 09:00:00']);
        $missing = $this->user('student', $school, $active);
        $inactive = $this->user('student', $school, ['is_active' => false, 'status' => 'active']);
        $foreign = $this->user('student', $other, $active);
        $stamp = '2026-11-30 08:00:00';
        DB::table('activity_logs')->insert([
            ['school_id' => $school->id, 'user_id' => $tracked->id, 'action' => 'login', 'created_at' => $stamp, 'description' => 'Login'],
            ['school_id' => $school->id, 'user_id' => $tracked->id, 'action' => 'login', 'created_at' => $stamp, 'description' => 'Repeat login'],
            ['school_id' => $other->id, 'user_id' => $missing->id, 'action' => 'login', 'created_at' => $stamp, 'description' => 'Foreign log'],
            ['school_id' => $school->id, 'user_id' => $inactive->id, 'action' => 'login', 'created_at' => $stamp, 'description' => 'Inactive user'],
            ['school_id' => $other->id, 'user_id' => $foreign->id, 'action' => 'login', 'created_at' => $stamp, 'description' => 'Foreign user'],
        ]);

        $this->actingAs($this->user('school-admin', $school));
        $date = '?date=2026-11-30';
        $this->getJson(self::ROOT.'/logins/data'.$date)->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.login_count', 2)->assertJsonPath('rows.0.active_students', 3)
            ->assertJsonPath('rows.0.login_rate', 66.7);
        $drill = self::ROOT.'/logins/drill/users'.$date.'&school_id=';
        $this->getJson($drill.$school->id)->assertOk()->assertJsonCount(3, 'rows')->assertJsonPath('meta.page_size', 100)
            ->assertJsonPath('rows.2._id', $missing->id)
            ->assertJsonFragment(['_id' => $legacy->id, 'last_activity' => '2026-11-30']);
        $this->getJson($drill.$other->id)->assertForbidden();
    }

    private function user(string $role, School $school, array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['school_id' => $school->id, 'language_preference' => 'ar']);
        $user->roles()->attach(Role::firstOrCreate(['slug' => $role], ['name' => $role]));

        return $user;
    }

    private function transaction(School $school, User $student, int $revision, int $points, string $date): void
    {
        DB::table('point_transactions')->insert([
            'school_id' => $school->id,
            'user_id' => $student->id,
            'rule_key' => 'manual',
            'source_type' => 'manual',
            'source_id' => 0,
            'revision' => $revision,
            'points' => $points,
            'kind' => 'manual',
            'created_at' => $date.' 10:00:00',
        ]);
    }
}
