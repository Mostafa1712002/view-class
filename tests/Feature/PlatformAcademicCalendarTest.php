<?php

namespace Tests\Feature;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\ClassRoom;
use App\Models\QuestionBank;
use App\Models\School;
use App\Models\Section;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Actions\Import\ParseQuestionsExcel;
use App\Modules\Scope\Repositories\EloquentScopeRepository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class PlatformAcademicCalendarTest extends TestCase
{
    use BuildsAwwalPlusFixtures {
        refreshDatabase as private refreshFixtureDatabase;
    }

    public function refreshDatabase(): void
    {
        // Use an isolated schema so the flag is enabled when the migration runs.
        config(['academic_calendar.platform' => true]);
        $this->refreshFixtureDatabase();
    }

    public function test_super_admin_manages_the_platform_calendar(): void
    {
        $school = School::factory()->create();
        $own = AcademicYear::factory()->for($school)->create(['is_current' => true]);
        $this->actingAs($this->createSuperAdmin());
        $page = route('admin.terms-weeks.landing');

        $this->get($page)->assertOk()->assertSee(__('shell.nav_terms_weeks'));
        $this->get(route('admin.schools.academic-years.index', $school))->assertRedirect($page);
        $this->post(route('admin.schools.academic-years.store', $school))->assertForbidden();

        $dates = ['start_date' => '2026-09-01', 'end_date' => '2027-06-30'];
        $this->from($page)->post(route('admin.terms-weeks.store'), [
            'name' => 'عام المنصة', 'is_current' => true,
        ] + $dates)->assertRedirect($page)->assertSessionHasNoErrors();
        $year = AcademicYear::whereNull('school_id')->sole();
        $this->assertTrue($year->is_current);
        $this->assertTrue($own->fresh()->is_current);

        $this->post(route('admin.terms-weeks.terms.store', $year), ['name' => 'فصل المنصة'] + $dates)
            ->assertRedirect()->assertSessionHasNoErrors();
        $term = $year->terms()->sole();
        $this->put(route('admin.terms-weeks.terms.set-current', [$year, $term]))->assertRedirect();
        $this->assertTrue($term->fresh()->is_current);

        $weekRoute = route('admin.terms-weeks.terms.weeks.store', [$year, $term]);
        $weekData = ['name' => 'أسبوع المنصة', 'start_date' => '2026-09-01', 'end_date' => '2026-09-07'];
        $this->post($weekRoute, $weekData)->assertRedirect()->assertSessionHasNoErrors();
        $week = $term->weeks()->sole();
        $this->post($weekRoute, $weekData)->assertSessionHasErrors('start_date');
        $this->post($weekRoute, array_replace($weekData, ['start_date' => '2026-08-30']))
            ->assertSessionHasErrors('start_date');
        $this->get($page)->assertOk()->assertSee($week->name);

        $this->delete(route('admin.terms-weeks.destroy', $year))->assertSessionHas('error');
        $this->delete(route('admin.terms-weeks.terms.weeks.destroy', [$year, $term, $week]))->assertRedirect();
        $this->delete(route('admin.terms-weeks.terms.destroy', [$year, $term]))->assertRedirect();
        $class = ClassRoom::factory()->for(Section::factory()->for($school), 'section')->for($year)->create();
        $this->delete(route('admin.terms-weeks.destroy', $year))->assertSessionHas('error');
        $this->assertModelExists($class);
        $class->delete();
        $this->delete(route('admin.terms-weeks.destroy', $year))->assertSessionHas('success');
        $this->assertModelMissing($year);
    }

    public function test_school_admin_cannot_manage_the_calendar(): void
    {
        $this->actingAs($this->createSchoolAdmin());
        $this->get(route('admin.terms-weeks.landing'))->assertForbidden();
        $this->post(route('admin.terms-weeks.store'))->assertForbidden();
        $this->post(route('manage.academic-years.store'))->assertForbidden();
        $this->post(route('admin.qb.weeks.store'))->assertForbidden();
    }

    public function test_school_actions_only_link_to_the_calendar_when_the_flag_is_off(): void
    {
        $school = School::factory()->create();
        $this->actingAs($this->createSuperAdmin());
        $url = route('admin.schools.academic-years.index', $school);

        $this->get(route('admin.schools.index'))->assertOk()->assertDontSee($url);
        config(['academic_calendar.platform' => false]);
        $this->get(route('admin.schools.index'))->assertOk()->assertSee($url);
    }

    public function test_school_calendar_prefers_own_current_year_and_falls_back_to_platform(): void
    {
        $platform = AcademicYear::factory()->create(['school_id' => null, 'is_current' => true]);
        $school = School::factory()->create();
        $own = AcademicYear::factory()->for($school)->create(['is_current' => true]);
        $other = School::factory()->create();

        $platformTerm = $platform->terms()->create(['name' => 'فصل المنصة', 'sort_order' => 1]);
        $ownTerm = $own->terms()->create(['name' => 'فصل المدرسة', 'sort_order' => 2]);

        $this->assertTrue(AcademicYear::orderBy('id')->forSchool($school->id)->current()->first()->is($own));
        $this->assertTrue(AcademicTerm::orderBy('sort_order')->forSchool($school->id)->first()->is($ownTerm));

        $admin = $this->createSchoolAdmin($school);
        $scope = app(EloquentScopeRepository::class);
        $this->assertSame([$own->id, $platform->id], array_column($scope->yearsFor($admin, $school->id), 'id'));
        $this->assertTrue($scope->yearExistsFor($admin, $platform->id));
        $this->assertTrue($scope->termExistsFor($admin, $platformTerm->id));
        $this->actingAs($admin)->post(route('scope.set'), [
            'school_id' => $school->id, 'academic_year_id' => $platform->id, 'academic_term_id' => $platformTerm->id,
        ])->assertSessionHas('scope.academic_term_id', $platformTerm->id);
        $this->assertTrue(AcademicYear::forSchool($other->id)->current()->first()->is($platform));

        $next = AcademicYear::factory()->create(['school_id' => null, 'is_current' => false]);
        $this->actingAs($this->createSuperAdmin())
            ->put(route('admin.terms-weeks.set-current', $next))->assertRedirect();
        $this->assertTrue($own->fresh()->is_current);
        $this->assertFalse($platform->fresh()->is_current);
        $this->assertTrue($next->fresh()->is_current);
    }

    public function test_exam_picker_and_store_accept_a_platform_term(): void
    {
        $school = School::factory()->create();
        $own = AcademicYear::factory()->for($school)->create();
        $platform = AcademicYear::factory()->create(['school_id' => null]);
        $term = $platform->terms()->create(['name' => 'الفصل المشترك']);
        $subject = Subject::factory()->for($school)->create();
        $class = ClassRoom::factory()->for(Section::factory()->for($school), 'section')->for($own)->create();

        $this->actingAs($this->createSchoolAdmin($school));
        $this->get(route('admin.exams.create'))->assertOk()->assertSee($term->name);
        $this->post(route('admin.exams.store'), [
            'title' => 'Platform term exam', 'subject_id' => $subject->id, 'class_id' => $class->id,
            'grade_level' => 3, 'semester_id' => $term->id, 'type' => 'quiz', 'total_marks' => 10,
            'attempts_allowed' => 1, 'max_exit_attempts' => 3, 'pass_percentage' => 60,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('exams', ['semester_id' => $term->id, 'academic_year_id' => $platform->id]);
    }

    public function test_platform_rows_are_excluded_from_school_scope_when_the_flag_is_off(): void
    {
        $school = School::factory()->create();
        $platform = AcademicYear::factory()->create(['school_id' => null, 'is_current' => true]);
        $platform->terms()->create(['name' => 'الفصل المشترك']);
        config(['academic_calendar.platform' => false]);

        $this->assertNull(AcademicYear::forSchool($school->id)->current()->first());
        $this->assertFalse(AcademicTerm::forSchool($school->id)->exists());
    }

    public function test_import_resolves_weeks_within_the_named_term(): void
    {
        $school = School::factory()->create();
        $own = AcademicYear::factory()->for($school)->create()->terms()->create(['name' => 'School term']);
        $platform = AcademicYear::factory()->create(['school_id' => null])->terms()->create(['name' => 'Platform term']);
        $dates = ['start_date' => '2026-09-01', 'end_date' => '2026-09-07'];
        $ownWeek = $own->weeks()->create(['name' => 'First week'] + $dates);
        $platformWeek = $platform->weeks()->create(['name' => 'First week'] + $dates);
        $bank = $this->bank($school);
        $file = UploadedFile::fake()->createWithContent('calendar.csv', implode("\n", [
            'question_type,question_text,correct_answer,semester,week',
            'essay,First question,Answer,School term,First week',
            'essay,Second question,Answer,Platform term,First week',
        ]));

        $rows = app(ParseQuestionsExcel::class)->execute($file, $bank, $school->id);

        $this->assertSame(['valid', 'valid'], array_column($rows, 'status'));
        $this->assertSame([$ownWeek->id, $platformWeek->id], array_column($rows, 'week_id'));
    }

    public function test_schema_change_preserves_existing_calendar_and_school_cascade(): void
    {
        $school = School::factory()->create();
        $year = AcademicYear::factory()->for($school)->create();
        $term = $year->terms()->create(['name' => 'فصل المدرسة']);
        $migration = require database_path('migrations/2026_12_08_110000_make_academic_year_school_nullable.php');

        $migration->down();
        $this->assertFalse(collect(Schema::getColumns('academic_years'))->firstWhere('name', 'school_id')['nullable']);
        $migration->up();
        $this->assertModelExists($term);
        $this->assertSame($school->id, $year->fresh()->school_id);

        $platform = AcademicYear::factory()->create(['school_id' => null]);
        $migration->down();
        $this->assertTrue(collect(Schema::getColumns('academic_years'))->firstWhere('name', 'school_id')['nullable']);

        $school->forceDelete();
        $this->assertModelMissing($year);
        $this->assertModelMissing($term);
        $this->assertModelExists($platform);
    }
}
