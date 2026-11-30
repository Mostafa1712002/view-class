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

final class ReportsCenterTest extends TestCase
{
    use DatabaseTransactions;

    private const ROOT = '/admin/reports-center';

    private const ABSENCE = self::ROOT.'/students/absence';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'viewclass_reports_test') {
            $this->markTestSkipped('Run against the migrated viewclass_reports_test MySQL database.');
        }
    }

    public function test_guest_redirects_and_teacher_and_student_are_denied(): void
    {
        $this->get(self::ROOT.'/students')->assertRedirect(route('login'));
        $school = School::factory()->create();
        foreach (['teacher', 'student'] as $role) {
            $this->actingAs($this->user($role, $school))->get(self::ROOT.'/students')->assertForbidden();
            $this->getJson(self::ABSENCE.'/data')->assertForbidden();
        }
    }

    public function test_admin_landing_has_all_cards_and_ready_report_shells(): void
    {
        $this->actingAs($this->user('super-admin'));
        $students = $this->get(self::ROOT.'/students')->assertOk();
        $teachers = $this->get(self::ROOT.'/teachers')->assertOk();

        $this->assertSame(11, substr_count($students->getContent(), 'data-report-card='));
        $this->assertSame(10, substr_count($teachers->getContent(), 'data-report-card='));
        $this->get(self::ROOT.'/teachers/performance')->assertOk()->assertSee('عرض التقرير');
        $this->get(self::ROOT.'/students/presence')->assertOk()->assertSee('نوع الحضور');
        $this->get(self::ROOT.'/students/certificates')->assertNotFound();
        $this->getJson(self::ABSENCE.'/drill/unknown')->assertNotFound();
    }

    public function test_scope_is_rechecked_for_data_drill_preview_and_send(): void
    {
        $home = $this->placement();
        $outside = $this->placement();
        $admin = $this->user('school-admin', $home['school']);
        $this->allowMessages($admin);
        $localRecord = $this->attendance($home, '2026-11-30', 1);
        $outsideRecord = $this->attendance($outside, '2026-11-30', 1);
        $parent = $this->user('parent', $home['school']);
        $muted = $this->user('parent', $home['school']);
        $foreignParent = $this->user('parent', $outside['school']);
        $home['student']->parents()->attach([
            $parent->id => ['can_receive_notifications' => true],
            $muted->id => ['can_receive_notifications' => false],
            $foreignParent->id => ['can_receive_notifications' => true],
        ]);

        $this->actingAs($admin)->getJson(self::ABSENCE.'/data?date=2026-11-30')
            ->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0._select_id', $localRecord->id);
        $this->getJson(self::ABSENCE.'/drill/records?date=2026-11-30&student_id='.$outside['student']->id)
            ->assertOk()->assertJsonCount(0, 'rows');
        $this->getJson(self::ABSENCE.'/drill/records?date=2026-11-30&student_id='.$home['student']->id)
            ->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0._select_id', $localRecord->id);
        $this->getJson(self::ABSENCE.'/data?date=2026-11-30&school_ids[]='.$outside['school']->id)
            ->assertOk()->assertJsonCount(0, 'rows');

        $payload = [
            'kind' => 'absence', 'selection' => 'records', 'ids' => [$localRecord->id, $outsideRecord->id],
            'audiences' => ['parents'], 'filters' => ['date' => '2026-11-30', 'type' => 'period'],
        ];
        $this->postJson(self::ROOT.'/messages/preview', $payload)->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('messages.0.recipients', [$parent->name]);
        $this->postJson(self::ROOT.'/messages/send', $payload + [
            'subject' => 'غياب {student}', 'body' => '{student} — {date} — {class} — {status}',
        ])->assertOk()->assertJsonPath('sent', 1);

        $mail = InternalMail::query()->where('sender_id', $admin->id)->sole();
        $this->assertSame($home['school']->id, $mail->school_id);
        $this->assertSame($home['student']->id, $mail->related_student_id);
        $this->assertStringContainsString('2026-11-30', $mail->body);
        $this->assertSame([$parent->id], $mail->recipients()->pluck('recipient_id')->all());
        $this->assertTrue($localRecord->fresh()->notified_parent);
        $this->assertFalse($outsideRecord->fresh()->notified_parent);
        $this->assertDatabaseHas('activity_logs', ['action' => 'reports_center.message', 'model_id' => $mail->id]);
    }

    public function test_unscoped_super_admin_sees_both_schools_and_respects_each_calendar(): void
    {
        $a = $this->placement('2026-11-29');
        $b = $this->placement('2026-11-30');
        $first = $this->attendance($a, '2026-11-30', 1);
        $second = $this->attendance($b, '2026-11-30', 1);
        $this->attendance($b, '2026-11-29', 1);
        $this->actingAs($this->user('super-admin'))->getJson(self::ABSENCE.'/data?date=2026-11-30')->assertOk()
            ->assertJsonCount(2, 'rows')->assertJsonFragment(['_select_id' => $first->id])
            ->assertJsonFragment(['_select_id' => $second->id]);
        $this->getJson(self::ABSENCE.'/data?period=weekly&date=2026-12-04')->assertOk()
            ->assertJsonPath('meta.from', '2026-11-29')->assertJsonPath('meta.to', '2026-12-03')
            ->assertJsonFragment(['student_id' => $b['student']->id, 'total_count' => 1]);
    }

    public function test_range_groups_excused_and_unexcused_and_clamps_to_term(): void
    {
        $home = $this->placement('2026-11-29');
        $this->attendance($home, '2026-11-29', 1, 'excused');
        $this->attendance($home, '2026-11-29', 2, 'absent', 'accepted');
        $this->attendance($home, '2026-11-30', 1);
        $this->attendance($home, '2026-11-28', 1);
        $this->attendance($home, '2026-11-30', 2, 'late');
        $day = $this->attendance($home, '2026-11-30', null);
        $this->actingAs($this->user('school-admin', $home['school']));
        $range = '?period=custom&from=2026-11-23&to=2026-11-30';

        $this->getJson(self::ABSENCE.'/data'.$range.'&type=period')->assertOk()
            ->assertJsonPath('meta.from', '2026-11-29')->assertJsonCount(2, 'notes')->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.excused_count', 2)->assertJsonPath('rows.0.unexcused_count', 1)
            ->assertJsonPath('rows.0.total_count', 3);
        $this->getJson(self::ABSENCE.'/data'.$range.'&type=day')->assertOk()
            ->assertJsonPath('rows.0.total_count', 1);
        $this->getJson(self::ABSENCE.'/data?date=2026-11-30&type=day')->assertOk()
            ->assertJsonPath('rows.0._select_id', $day->id)->assertJsonPath('rows.0.lesson', null)
            ->assertJsonPath('rows.0.subject', null);
        $this->getJson(self::ABSENCE.'/data?period=monthly&date=2026-10-10')->assertOk()
            ->assertJsonCount(0, 'rows');
    }

    public function test_advanced_search_and_inactive_filter(): void
    {
        $home = $this->placement();
        $student = $home['student'];
        $student->forceFill(['name' => 'Student Search', 'national_id' => '1000000009', 'username' => 'unique_search',
            'is_active' => false, 'status' => 'active'])->save();
        DB::table('student_profiles')->insert(['user_id' => $student->id, 'academic_id' => 'AC-001']);
        $this->attendance($home, '2026-11-30', 1);
        $this->actingAs($this->user('school-admin', $home['school']));
        $query = '?date=2026-11-30&name=Search&national_id=00009&username=unique_search&academic_id=AC-001';

        $this->getJson(self::ABSENCE.'/data'.$query)->assertOk()->assertJsonCount(1, 'rows');
        $this->getJson(self::ABSENCE.'/data'.$query.'&hide_inactive=1')->assertOk()->assertJsonCount(0, 'rows');
        $this->getJson(self::ABSENCE.'/data?date=2026-11-30&academic_id=other')->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_range_selection_sends_one_mail_per_student_for_matching_records(): void
    {
        $home = $this->placement();
        $outside = $this->placement();
        $admin = $this->user('school-admin', $home['school']);
        $this->allowMessages($admin);
        $first = $this->attendance($home, '2026-11-29', 1, 'excused');
        $second = $this->attendance($home, '2026-11-30', 2);
        $wrongType = $this->attendance($home, '2026-11-30', null);
        $foreign = $this->attendance($outside, '2026-11-30', 2);

        $this->actingAs($admin)->postJson(self::ROOT.'/messages/send', [
            'kind' => 'absence', 'selection' => 'students',
            'ids' => [$home['student']->id, $outside['student']->id], 'audiences' => ['students'],
            'filters' => ['period' => 'weekly', 'date' => '2026-11-30', 'type' => 'period'],
            'subject' => 'غياب {student}', 'body' => '{date} — {status}',
        ])->assertOk()->assertJsonPath('sent', 1);

        $mail = InternalMail::query()->where('sender_id', $admin->id)->sole();
        $this->assertSame([$home['student']->id], $mail->recipients()->pluck('recipient_id')->all());
        $this->assertStringContainsString('2026-11-29', $mail->body);
        $this->assertStringContainsString('2026-11-30', $mail->body);
        $this->assertTrue($first->fresh()->notified_parent);
        $this->assertTrue($second->fresh()->notified_parent);
        $this->assertFalse($wrongType->fresh()->notified_parent);
        $this->assertFalse($foreign->fresh()->notified_parent);
    }

    public function test_a_school_admin_without_notify_permission_cannot_preview_or_send(): void
    {
        $admin = $this->user('school-admin', School::factory()->create());
        $permission = Permission::where('slug', 'attendance.notify_parent')->firstOrFail();
        $admin->roles()->firstOrFail()->revokePermission($permission);

        $this->actingAs($admin)->postJson(self::ROOT.'/messages/preview', [])->assertForbidden();
        $this->postJson(self::ROOT.'/messages/send', [])->assertForbidden();
    }

    public function test_preferences_are_owned_by_the_actor_and_validate_size_and_namespace(): void
    {
        $admin = $this->user('super-admin');
        $other = $this->user('super-admin');
        $url = self::ROOT.'/prefs';
        $key = 'rc.pins.students';
        $this->actingAs($admin)->putJson($url, ['key' => $key, 'value' => ['absence'], 'user_id' => $other->id])
            ->assertOk()->assertJsonPath('value.0', 'absence');
        $this->getJson($url.'?key='.$key)->assertOk()->assertJsonPath('value.0', 'absence');
        $this->actingAs($other)->getJson($url.'?key='.$key)->assertOk()->assertJsonPath('value', null);
        $this->putJson($url, ['key' => 'other.layout', 'value' => []])->assertUnprocessable();
        $this->putJson($url, ['key' => $key, 'value' => str_repeat('x', 20480)])->assertUnprocessable();
    }

    public function test_web_jwt_and_legacy_api_login_record_once_each(): void
    {
        $school = School::factory()->create();
        $user = $this->user('student', $school);
        $credentials = ['email' => $user->email, 'password' => 'password'];
        $this->post(route('login'), $credentials)->assertRedirect(route('dashboard'));
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->postJson('/api/auth/login', ['username' => $user->email, 'password' => 'password'])->assertOk();
        $this->postJson('/api/login', $credentials + ['device_name' => 'Reports Center test'])->assertOk();

        $this->assertSame(3, DB::table('activity_logs')->where('user_id', $user->id)
            ->where('school_id', $school->id)->where('action', 'login')->count());
    }

    public function test_presence_lateness_and_aggregate_calculate_counts_and_scope_each_drill(): void
    {
        $home = $this->placement();
        $foreign = $this->placement();
        $admin = $this->user('school-admin', $home['school']);
        $this->allowMessages($admin);
        $this->attendance($home, '2026-11-29', null, 'present');
        $this->attendance($home, '2026-11-30', null, 'absent')->update(['notified_parent' => true]);
        $this->attendance($home, '2026-11-30', 1, 'present');
        $late = $this->attendance($home, '2026-11-30', 2, 'late', 'accepted');
        $this->attendance($foreign, '2026-11-30', 2, 'late');
        $this->actingAs($admin);
        $range = '?period=custom&from=2026-11-29&to=2026-11-30';
        $root = self::ROOT.'/students/';
        $this->getJson($root.'presence/data'.$range)->assertOk()->assertJsonPath('rows.0.total_count', 2)
            ->assertJsonPath('meta.send_kind', 'presence');
        $this->getJson($root.'late/data'.$range)->assertOk()->assertJsonPath('rows.0.total_count', 1)
            ->assertJsonPath('rows.0.excused_count', 1)->assertJsonPath('meta.send_kind', 'late');
        $this->getJson($root.'aggregate/data'.$range)->assertOk()->assertJsonPath('rows.0.day_presence', 1)
            ->assertJsonPath('rows.0.day_absent', 1)->assertJsonPath('rows.0.absence_percent', 50)
            ->assertJsonPath('rows.0.notified_count', 1)->assertJsonPath('totals.period_late', 1);

        foreach (['presence' => 2, 'late' => 1, 'aggregate' => 4] as $report => $count) {
            $this->getJson($root.$report.'/drill/records'.$range.'&student_id='.$home['student']->id)
                ->assertOk()->assertJsonCount($count, 'rows');
            $this->getJson($root.$report.'/drill/records'.$range.'&student_id='.$foreign['student']->id)
                ->assertOk()->assertJsonCount(0, 'rows');
        }
        foreach (['presence', 'late'] as $kind) {
            $this->postJson(self::ROOT.'/messages/preview', [
                'kind' => $kind, 'selection' => 'records', 'ids' => [$late->id], 'audiences' => ['students'],
                'filters' => ['date' => '2026-11-30'],
            ])->assertOk()->assertJsonPath('count', 1);
        }
    }

    public function test_absence_list_falls_back_to_primary_parent_and_links_to_attendance(): void
    {
        $home = $this->placement();
        $home['student']->update(['phone' => null]);
        $parent = $this->user('parent', $home['school'], ['phone' => '0501234567']);
        $home['student']->parents()->attach($parent->id, ['is_primary' => true]);
        $this->placement();

        $this->actingAs($this->user('school-admin', $home['school']))
            ->getJson(self::ROOT.'/students/absence-list/data?period=monthly&date=2025-01-01')
            ->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('rows.0.phone', '0501234567')
            ->assertJsonPath('rows.0.attendance_control.url', route('admin.student-attendance.daily', ['class_id' => $home['class']->id]));
    }

    public function test_attendance_status_uses_scans_and_day_record_drill_rechecks_school(): void
    {
        $home = $this->placement();
        $foreign = $this->placement();
        $this->attendance($home, '2026-11-30', null, 'late')->update(['arrival_time' => '08:10:00']);
        $this->attendance($home, '2026-11-30', 1, 'present');
        $this->attendance($foreign, '2026-11-30', null, 'present');
        foreach (['08:15:00', '13:40:00'] as $time) {
            DB::table('qr_scans')->insert([
                'student_id' => $home['student']->id, 'school_id' => $home['school']->id, 'scan_date' => '2026-11-30',
                'scanned_at' => '2026-11-30 '.$time, 'channel' => 'camera', 'result_status' => 'late',
            ]);
        }
        $this->actingAs($this->user('school-admin', $home['school']));
        $root = self::ROOT.'/students/status';
        $this->getJson($root.'/data?date=2026-11-30&status=late')->assertOk()
            ->assertJsonPath('rows.0.row_number', 1)->assertJsonPath('rows.0.arrival', '08:10:00')
            ->assertJsonPath('rows.0.departure', '13:40:00')->assertJsonPath('rows.0.attendance_source', 'ماسح QR');
        $this->getJson($root.'/drill/day-records?date=2026-11-30&student_id='.$home['student']->id)
            ->assertOk()->assertJsonCount(2, 'rows');
        $this->getJson($root.'/drill/day-records?date=2026-11-30&student_id='.$foreign['student']->id)
            ->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_behavior_returns_signed_points_in_period(): void
    {
        $home = $this->placement();
        $school = $home['school']->id;
        $group = DB::table('behavior_groups')->insertGetId([
            'school_id' => $school, 'scope' => 'student', 'name' => 'Conduct', 'type' => 'negative',
        ]);
        $behavior = DB::table('behaviors')->insertGetId(['school_id' => $school, 'behavior_group_id' => $group, 'name' => 'Late']);
        DB::table('behavior_records')->insert([
            'school_id' => $school, 'scope' => 'student', 'subject_user_id' => $home['student']->id,
            'behavior_id' => $behavior, 'points' => -2, 'recorded_by' => $home['teacher']->id, 'created_at' => '2026-11-30 09:00:00',
        ]);
        $this->actingAs($this->user('school-admin', $home['school']))
            ->getJson(self::ROOT.'/students/behavior/data?date=2026-11-30')->assertOk()
            ->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.points', -2)->assertJsonPath('rows.0.behavior', 'Late');
    }

    private function user(string $role, ?School $school = null, array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['school_id' => $school?->id, 'language_preference' => 'ar']);
        $user->roles()->attach(Role::firstOrCreate(['slug' => $role], ['name' => $role]));

        return $user;
    }

    private function placement(string $termStart = '2026-11-01'): array
    {
        $school = School::factory()->create();
        $year = AcademicYear::create(['school_id' => $school->id, 'name' => 'Academic year', 'start_date' => '2026-08-01',
            'end_date' => '2027-07-01', 'is_current' => true]);
        AcademicTerm::create(['academic_year_id' => $year->id, 'name' => 'Current term', 'start_date' => $termStart,
            'end_date' => '2027-02-01', 'is_current' => true]);
        $section = Section::create(['school_id' => $school->id, 'name' => 'الأول المتوسط', 'level' => 'intermediate']);
        $class = ClassRoom::create(['section_id' => $section->id, 'academic_year_id' => $year->id, 'name' => '1', 'grade_level' => 7]);
        $student = $this->user('student', $school, ['class_room_id' => $class->id, 'section_id' => $section->id]);
        $teacher = $this->user('teacher', $school);

        return compact('school', 'year', 'class', 'student', 'teacher');
    }

    private function attendance(array $placement, string $date, ?int $period, string $status = 'absent', ?string $excuse = null): Attendance
    {
        return Attendance::create([
            'student_id' => $placement['student']->id, 'class_id' => $placement['class']->id,
            'teacher_id' => $placement['teacher']->id, 'academic_year_id' => $placement['year']->id,
            'date' => $date, 'period' => $period, 'status' => $status, 'excuse_status' => $excuse,
        ]);
    }

    private function allowMessages(User $admin): void
    {
        $admin->roles()->firstOrFail()->givePermission(Permission::where('slug', 'attendance.notify_parent')->firstOrFail());
    }
}
