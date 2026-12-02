<?php

namespace Tests\Feature;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\ClassRoom;
use App\Models\Role;
use App\Models\School;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Support\ActiveSchool;
use Tests\TestCase;

class ActiveSchoolScopeTest extends TestCase
{
    public function refreshDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $paths = [];
        foreach (['0001_01_01_000000_*', '2025_11_30_*', '2026_04_21_*', '2026_04_26_*', '2026_04_27_*',
            '2026_05_17_100001_create_school_branches*', '2026_05_17_100002_add_card51*', '2026_06_14_300000_*',
            '2026_04_28_100001_*', '2026_07_09_030000_*', '2026_07_11_*', '2026_07_25_000100_*'] as $pattern) {
            $paths = array_merge($paths, glob(database_path('migrations/'.$pattern.'.php')));
        }
        sort($paths);
        foreach ($paths as $path) {
            (require $path)->up();
        }
    }

    public function test_active_school_respects_the_header_and_the_users_allowed_schools(): void
    {
        [$schoolA, $schoolB] = School::factory()->count(2)->create();
        $this->actingAs($this->createSuperAdmin());

        $this->assertNull(ActiveSchool::id());
        $this->assertTrue(ActiveSchool::seesAllSchools());

        $this->withSession(['scope.school_id' => null, 'admin.scope.school_id' => $schoolB->id]);
        $this->assertTrue(ActiveSchool::seesAllSchools());

        $this->withSession(['scope.school_id' => $schoolA->id]);
        $this->assertSame($schoolA->id, ActiveSchool::id());
        $this->assertFalse(ActiveSchool::seesAllSchools());

        $this->actingAs($this->createSchoolAdmin($schoolB));
        $this->assertSame($schoolB->id, ActiveSchool::id());
        $this->assertFalse(ActiveSchool::seesAllSchools());

        $admin = $this->createSchoolAdminWithoutPrimarySchool();
        $admin->managedSchools()->attach($schoolA);
        $this->actingAs($admin);
        $this->assertSame($schoolA->id, ActiveSchool::id());
    }

    public function test_local_scopes_filter_through_sections_and_academic_years(): void
    {
        [$schoolA, $schoolB] = School::factory()->count(2)->create();
        $classA = $this->classFor($schoolA, 'School A Classroom');
        $classB = $this->classFor($schoolB, 'School B Classroom');
        $termA = $this->termFor($classA->academicYear);
        $this->termFor($classB->academicYear);
        $subjectA = Subject::factory()->for($schoolA)->create();
        Subject::factory()->for($schoolB)->create();
        $userA = $this->createTeacher($schoolA);
        $this->createStudent($schoolB);

        $this->actingAs($this->createSuperAdmin())->withSession(['scope.school_id' => $schoolA->id]);

        $this->assertSame([$classA->id], ClassRoom::forActiveSchool()->pluck('id')->all());
        $this->assertSame([$termA->id], AcademicTerm::forActiveSchool()->pluck('id')->all());
        $this->assertSame([$subjectA->id], Subject::forActiveSchool()->pluck('id')->all());
        $this->assertSame([$userA->id], User::forActiveSchool()->pluck('id')->all());
        $this->assertSame(2, ClassRoom::forSchool(null)->count());

        $admin = $this->createSchoolAdminWithoutPrimarySchool();
        $admin->managedSchools()->attach($schoolA);
        $this->actingAs($admin)->withSession(['scope.school_id' => null]);
        $this->assertNull(ActiveSchool::id());
        $this->assertSame([$classA->id], ClassRoom::forActiveSchool()->pluck('id')->all());
    }

    public function test_users_without_a_school_or_managed_schools_see_no_rows(): void
    {
        $school = School::factory()->create();
        $class = $this->classFor($school, 'School A Classroom');
        $this->termFor($class->academicYear);
        Subject::factory()->for($school)->create();
        $this->actingAs($this->createSchoolAdminWithoutPrimarySchool());

        $this->assertNull(ActiveSchool::id());
        $this->assertFalse(ActiveSchool::seesAllSchools());
        $this->assertFalse(ClassRoom::forActiveSchool()->exists());
        $this->assertFalse(AcademicTerm::forActiveSchool()->exists());
        $this->assertFalse(Subject::forActiveSchool()->exists());
        $this->assertFalse(User::forActiveSchool()->exists());
    }

    public function test_grade_and_attendance_class_options_follow_the_active_school(): void
    {
        [$schoolA, $schoolB] = School::factory()->count(2)->create();
        $classA = $this->classFor($schoolA, 'School A Classroom');
        $classB = $this->classFor($schoolB, 'School B Classroom');
        $this->actingAs($this->createSuperAdmin());

        foreach (['/admin/grades', '/admin/attendance'] as $url) {
            $this->withSession(['scope.school_id' => $schoolA->id])->get($url)
                ->assertOk()->assertSee($classA->name)->assertDontSee($classB->name);
            $this->withSession(['scope.school_id' => null])->get($url)
                ->assertOk()->assertSee($classA->name)->assertSee($classB->name);
        }

        $this->actingAs($this->createSchoolAdmin($schoolA))->withSession(['scope.school_id' => $schoolB->id]);
        foreach (['/admin/grades', '/admin/attendance'] as $url) {
            $this->get($url)->assertOk()->assertSee($classA->name)->assertDontSee($classB->name);
        }

        $this->get('/admin/attendance?class_id='.$classB->id)->assertNotFound();
    }

    public function test_student_grade_report_and_attendance_calendar_render(): void
    {
        [$schoolA, $schoolB] = School::factory()->count(2)->create();
        $classA = $this->classFor($schoolA, 'School A Classroom');
        $student = $this->createStudent($schoolA);
        $otherStudent = User::factory()->for($schoolB)->create();
        $otherStudent->roles()->attach($student->roles()->firstOrFail());
        $superAdmin = $this->createSuperAdmin();
        Attendance::factory()->absent()->create([
            'class_id' => $classA->id,
            'academic_year_id' => $classA->academic_year_id,
            'student_id' => $student->id,
            'teacher_id' => $superAdmin->id,
            'date' => '2026-04-01',
        ]);

        $this->actingAs($superAdmin)->withSession(['scope.school_id' => $schoolA->id]);
        $this->get('/admin/grades/student-report')->assertOk()->assertSee($student->name)->assertDontSee($otherStudent->name);
        $this->get('/admin/attendance/calendar?class_id='.$classA->id.'&month=2026-04')
            ->assertOk()->assertSee($classA->name)->assertSee('غائب: 1');
    }

    public function test_management_class_form_uses_the_header_school(): void
    {
        [$schoolA, $schoolB] = School::factory()->count(2)->create();
        AcademicYear::factory()->for($schoolA)->create(['name' => 'School A Academic Year']);
        AcademicYear::factory()->for($schoolB)->create(['name' => 'School B Academic Year']);
        $this->actingAs($this->createSuperAdmin())->withSession(['scope.school_id' => $schoolA->id]);

        $this->get('/manage/classes/create')
            ->assertOk()->assertSee('School A Academic Year')->assertDontSee('School B Academic Year');
    }

    public function test_file_form_only_lists_the_school_admins_academic_years(): void
    {
        [$schoolA, $schoolB] = School::factory()->count(2)->create();
        AcademicYear::factory()->for($schoolA)->create(['name' => 'School A Academic Year']);
        AcademicYear::factory()->for($schoolB)->create(['name' => 'School B Academic Year']);
        $this->actingAs($this->createSchoolAdmin($schoolA))->withSession(['scope.school_id' => $schoolB->id]);

        $this->get('/admin/files/create')
            ->assertOk()->assertSee('School A Academic Year')->assertDontSee('School B Academic Year');
    }

    public function test_teacher_keeps_classes_and_subjects_assigned_in_a_sibling_school(): void
    {
        [$schoolA, $schoolB] = School::factory()->count(2)->create();
        $classA = $this->classFor($schoolA, 'School A Classroom');
        $assigned = $this->classFor($schoolB, 'Assigned B Classroom');
        $other = $this->classFor($schoolB, 'Other B Classroom');
        $subjectB = Subject::factory()->for($schoolB)->create();
        Subject::factory()->for($schoolB)->create();
        $teacher = $this->createTeacher($schoolA);
        \DB::table('class_teacher')->insert(['class_id' => $assigned->id, 'teacher_id' => $teacher->id]);
        \DB::table('subject_teacher')->insert(['subject_id' => $subjectB->id, 'user_id' => $teacher->id]);

        $this->actingAs($teacher);

        $this->assertEqualsCanonicalizing([$classA->id, $assigned->id], ClassRoom::forActiveSchool()->pluck('id')->all());
        $this->assertSame([$subjectB->id], Subject::forActiveSchool()->where('school_id', $schoolB->id)->pluck('id')->all());
        $this->assertNotContains($other->id, ClassRoom::forActiveSchool()->pluck('id')->all());
    }

    private function classFor(School $school, string $name): ClassRoom
    {
        return ClassRoom::factory()->create([
            'name' => $name,
            'section_id' => Section::factory()->for($school),
            'academic_year_id' => AcademicYear::factory()->for($school),
        ]);
    }

    private function termFor(AcademicYear $year): AcademicTerm
    {
        return $year->terms()->create([
            'name' => 'Term 1',
            'start_date' => $year->start_date,
            'end_date' => $year->end_date,
        ]);
    }

    private function createSchoolAdminWithoutPrimarySchool(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('slug', 'school-admin')->firstOrFail());

        return $admin;
    }
}
