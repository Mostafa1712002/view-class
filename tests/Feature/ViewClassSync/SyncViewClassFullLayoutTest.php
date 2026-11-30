<?php

namespace Tests\Feature\ViewClassSync;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * vc:sync-viewclass on the full-crawl layout (table__/data__ files), synthetic data only.
 * MySQL scratch DB (RefreshDatabase wipes it):
 *   DB_CONNECTION=mysql DB_DATABASE=<scratch db> php artisan test --filter=SyncViewClassFullLayoutTest
 */
class SyncViewClassFullLayoutTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/vc-sync-full-'.uniqid();
        $this->writeSnapshot();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_imports_graduates_staff_classes_and_history_then_reruns_clean(): void
    {
        $this->artisan('vc:sync-viewclass', ['dir' => $this->dir])->assertSuccessful();

        // graduates: inactive, flagged, no class; graduated here but active in 901 = active student
        $grad = User::where('national_id', '1000000002')->firstOrFail();
        $this->assertSame('2026-06-20', $grad->graduated_at->format('Y-m-d'));
        $this->assertFalse((bool) $grad->is_active);
        $this->assertTrue($grad->roles()->where('slug', 'student')->exists());
        $this->assertFalse(DB::table('class_student')->where('student_id', $grad->id)->exists());
        $moved = User::where('national_id', '1000000003')->firstOrFail();
        $this->assertNull($moved->graduated_at);
        $this->assertTrue(DB::table('class_student')->where('student_id', $moved->id)->exists());

        // staff: only manager/leader/vice get school-admin; others = job title + the «موظف» staff role
        $counselor = User::where('username', 'counselor1')->firstOrFail();
        $this->assertSame('counselor', $counselor->jobTitle->slug);
        $this->assertSame(['staff'], $counselor->roles()->pluck('slug')->all());
        $this->assertFalse(DB::table('admin_school')->where('admin_id', $counselor->id)->exists());
        $multi = User::where('username', 'multi1')->firstOrFail(); // supervisor in 900, vice in 901
        $this->assertSame('vice', $multi->jobTitle->slug); // power 50 > 10
        $this->assertTrue($multi->roles()->where('slug', 'school-admin')->exists());
        $this->assertSame(1, DB::table('admin_school')->where('admin_id', $multi->id)->count());
        $clerk = User::where('username', 'clerk1')->firstOrFail();
        $this->assertSame('admin_assistant', $clerk->jobTitle->slug);
        $this->assertSame(['staff'], $clerk->roles()->pluck('slug')->all());

        // titles carry the source role's permissions; login-as / permissions / canteen never map
        $this->assertSame(['behavior.view', 'students.create', 'students.view'],
            $counselor->jobTitle->permissions()->orderBy('slug')->pluck('slug')->all());
        $this->assertSame(['books.view'], $clerk->jobTitle->permissions()->pluck('slug')->all());

        // full class list: the empty class too
        $this->assertTrue(DB::table('classes')->where('name', 'فارغ')->exists());

        // attendance: status map, ordinal period, unnamed slot → 21, daily row period NULL, old date → past year
        $student = User::where('national_id', '1000000001')->firstOrFail();
        $att = DB::table('attendances')->where('student_id', $student->id)->orderBy('date')->orderBy('period')->get();
        $this->assertSame([['present', 3], ['absent', 21], ['excused', null]], $att->map(fn ($a) => [$a->status, $a->period])
            ->sortBy(fn ($x) => $x[1] ?? 99)->values()->all());
        $this->assertTrue((bool) $att->firstWhere('period', 3)->notified_parent);
        $past = DB::table('academic_years')->where('name', '2025 - 2026')->value('id');
        $this->assertSame($past, $att->firstWhere('period', null)->academic_year_id);

        $this->assertSame(1, DB::table('class_periods')->count());
        $this->assertSame('ended', DB::table('virtual_classes')->value('status'));
        $this->assertSame(1, DB::table('announcements')->where('status', 'stopped')->count());

        $users = User::count();
        $rows = DB::table('attendances')->count();
        $this->artisan('vc:sync-viewclass', ['dir' => $this->dir])
            ->expectsOutputToContain('Totals: 0 created, 0 updated')
            ->assertSuccessful();
        $this->assertSame($users, User::count());
        $this->assertSame($rows, DB::table('attendances')->count());
    }

    public function test_skip_attendance_imports_the_rest_of_the_history(): void
    {
        $this->artisan('vc:sync-viewclass', ['dir' => $this->dir, '--skip-attendance' => true])->assertSuccessful();

        $this->assertSame(0, DB::table('attendances')->count());
        $this->assertSame(1, DB::table('class_periods')->count());
        $this->assertSame(1, DB::table('virtual_classes')->count());
        $this->assertSame(1, DB::table('announcements')->count());
    }

    private function writeSnapshot(): void
    {
        $put = function (string $path, mixed $data): void {
            File::ensureDirectoryExists(dirname($this->dir.'/'.$path));
            File::put($this->dir.'/'.$path, json_encode($data, JSON_UNESCAPED_UNICODE));
        };
        $student = fn (array $o) => $o + [
            'name' => 'طالب تجريبي', 'first_name' => 'طالب', 'father_name' => 'أب', 'grand_father_name' => 'جد', 'last_name' => 'عائلة',
            'en_name' => null, 'gender' => 'male', 'birthdate' => '2015-01-02', 'mobile_number' => '', 'email' => '',
            'grade' => 'الأول الابتدائي', 'grade_id' => 11, 'class' => '1', 'class_id' => 21, 'graduated' => null, 'is_licensed' => 1,
            'father_id' => null, 'mother_id' => null, 'father_user_name' => null, 'mother_user_name' => null,
            'father_identity_number' => null, 'mother_identity_number' => null, 'father_mobile_number' => null, 'mother_mobile_number' => null,
        ];
        $graduated = ['graduated' => ['id' => 9, 'created_at' => '2026-06-20T10:00:00.000000Z'], 'grade' => '', 'grade_id' => '', 'class' => '', 'class_id' => ''];
        $school = fn (int $id) => [
            'id' => $id, 'title' => ['ar' => "مدرسة {$id}"], 'gender' => 'male', 'level' => 1, 'is_active' => 'yes', 'students_count' => 1,
        ];
        $ok = fn ($payload) => [true, $payload];
        $att = fn (array $o) => $o + [
            'user_id' => 1, 'class_id' => 21, 'grade_id' => 11, 'subject_id' => 61, 'author' => 41, 'excused' => null, 'note' => null,
            'period_start_time' => null, 'period' => null,
        ];

        $put('selector.json', [
            'schools_groups' => [['id' => 1, 'title' => 'شركة تجريبية']],
            'schools' => [['id' => 900], ['id' => 901]],
            'season_id' => 5, 'seasons' => [['id' => 5, 'title' => 'الفصل الدراسي الأول 2026 - 2027']],
        ]);
        foreach ([900, 901] as $sid) {
            $put("{$sid}/table__schools.all.json", [$school(900), $school(901)]);
            $put("{$sid}/data__roles.full_list.json", $ok([['id' => 5, 'power' => 10], ['id' => 14, 'power' => 50], ['id' => 6, 'power' => 20]]));
        }
        $put('900/table__student.getAll#graduated.json', [
            $student(['id' => 1, 'identity_number' => '1000000001', 'username' => 's1']),
            $student(['id' => 2, 'identity_number' => '1000000002', 'username' => 's2'] + $graduated),
            $student(['id' => 3, 'identity_number' => '1000000003', 'username' => 's3'] + $graduated),
        ]);
        $put('901/table__student.getAll#graduated.json', [
            $student(['id' => 3, 'identity_number' => '1000000003', 'username' => 's3', 'class_id' => 22]),
        ]);
        $put('900/data__schools.getClasses.json', $ok(['data' => [
            ['id' => 21, 'title' => '1', 'school_grade_id' => 'الأول الابتدائي', 'grade_id' => 11, 'capacity' => 25, 'is_active' => 'yes'],
            ['id' => 23, 'title' => 'فارغ', 'school_grade_id' => 'الثاني الابتدائي', 'grade_id' => 12, 'capacity' => 25, 'is_active' => 'yes'],
        ]]));
        $put('900/data__years.getList.json', $ok(['years' => [
            ['id' => 70, 'title' => '2026 - 2027', 'seasons' => [['id' => 5, 'title' => 'الأول', 'sort_order' => 1, 'is_current' => 'yes']]],
            ['id' => 69, 'title' => '2025 - 2026', 'seasons' => [['id' => 4, 'title' => 'الأول', 'sort_order' => 1, 'is_current' => 'no']]],
        ]]));
        $put('900/table__users.teacher_datatable#all.json', [[
            'id' => 41, 'name' => 'معلم', 'identity_number' => '2000000001', 'username' => 't1', 'email' => null, 'mobile_number' => '', 'teacher' => [],
        ]]);
        $role = fn (int $school, int $id) => ['school_id' => $school, 'role_id' => $id, 'role_title' => 'r'.$id];
        $put('900/table__users.users_list#all.json', [
            ['id' => 51, 'name' => 'موجه', 'username' => 'counselor1', 'roles' => [$role(900, 6)]],
            ['id' => 52, 'name' => 'متعدد', 'username' => 'multi1', 'roles' => [$role(900, 5), $role(901, 14)]],
            ['id' => 53, 'name' => 'مساعد', 'username' => 'clerk1', 'roles' => [$role(900, 13)]],
        ]);
        // source role matrix (roles/<school>.json): counselor (6) differs between schools → common part only
        $perm = fn (string $group, array $on) => ['group_key' => $group, 'permissions' => array_map(
            fn ($a) => ['permition' => $a, 'permition_id_value' => in_array($a, $on, true) ? 1 : 0], ['index', 'create', 'edit', 'delete', 'login_as'])];
        $put('roles/900.json', [true, [
            ['role_id' => 6, 'permissions_group' => [$perm('students', ['index', 'create', 'login_as']), $perm('behaviors', ['index', 'create']),
                $perm('permissions', ['index', 'edit']), $perm('rests', ['index'])]],
            ['role_id' => 13, 'permissions_group' => [$perm('books', ['index'])]],
        ]]);
        $put('roles/901.json', [true, [
            ['role_id' => 6, 'permissions_group' => [$perm('students', ['index', 'create']), $perm('behaviors', ['index'])]],
        ]]);
        $put('900/table__materials.schoolsMaterials.json', [[
            'id' => 61, 'title' => 'الرياضيات', 'title_en' => null, 'grade' => 'الأول الابتدائي', 'order' => 1,
            'teacherLecture' => [['class_id' => 21, 'user_id' => 41]],
        ]]);
        $put('900/table__Lectures.index.json', [['id' => 1, 'subect_id' => 61, 'teacher_id' => 41, 'class_id' => 21]]);
        $put('900/table__attendees.period.report.json', [
            $att(['id' => 1, 'period_id' => 800, 'period' => 'الحصة الثالثة', 'period_start_time' => '09:00:00', 'attendance_type' => '1', 'attendance_date' => '2026-11-01']),
            $att(['id' => 2, 'period_id' => 801, 'attendance_type' => '2', 'attendance_date' => '2026-11-01']),
        ]);
        $put('900/table__attendees.day.report.json', [
            $att(['id' => 3, 'attendance_type' => '2', 'excused' => 1, 'attendance_date' => '2025-10-01']),
        ]);
        $put('900/table__smart_class.index.json', [[
            'id' => 7, 'title' => 'درس', 'teacher_id' => 41, 'start_time' => '2026-10-01 10:00:00', 'class_period' => 40,
            'platform' => 'zoom', 'is_active' => true, 'classes' => ["الأول الابتدائي\n1 <br/> الحصة الأولى"], 'class_url' => 'https://zoom.example/j/1',
        ]]);
        $put('900/table__Advertisement.index.json', [[
            'id' => 8, 'title' => 'إعلان', 'start_date' => '2023-09-29', 'end_date' => '2023-10-14', 'is_active' => true, 'status' => false,
        ]]);
    }
}
