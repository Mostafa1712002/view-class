<?php

namespace Tests\Feature;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\ClassRoom;
use App\Models\School;
use App\Models\Section;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class PlatformAcademicCalendarSwitchTermTest extends TestCase
{
    use BuildsAwwalPlusFixtures {
        refreshDatabase as private refreshFixtureDatabase;
    }

    public function refreshDatabase(): void
    {
        config(['academic_calendar.platform' => true]);
        $this->refreshFixtureDatabase();
    }

    public function test_super_admin_switches_all_current_years_and_can_switch_back(): void
    {
        $school = School::factory()->create();
        $otherSchool = School::factory()->create();
        $fallbackSchool = School::factory()->create();
        $own = AcademicYear::factory()->for($school)->create(['is_current' => true]);
        $other = AcademicYear::factory()->for($otherSchool)->create(['is_current' => true]);
        $platform = AcademicYear::factory()->create(['school_id' => null, 'is_current' => true]);
        $historical = AcademicYear::factory()->for($school)->create(['is_current' => false]);
        $class = ClassRoom::factory()->for(Section::factory()->for($school), 'section')->for($own)->create();

        $first = $own->terms()->create(['name' => 'School term', 'sort_order' => 0, 'is_current' => true]);
        $otherThird = $other->terms()->create(['name' => 'Third', 'sort_order' => 10, 'is_current' => true]);
        $otherFirst = $other->terms()->create(['name' => 'First', 'sort_order' => 5, 'is_current' => true]);
        $otherSecond = $other->terms()->create(['name' => 'Second', 'sort_order' => 5, 'is_current' => false]);
        $historicTerm = $historical->terms()->create(['name' => 'Historical term', 'is_current' => true])->fresh();

        $this->actingAs($this->createSuperAdmin());
        $page = route('admin.terms-weeks.landing');
        $switch = route('admin.terms-weeks.switch-term');

        $this->from($page)->post($switch, ['term' => '2'])
            ->assertRedirect($page)
            ->assertSessionHas('success', 'تم تبديل الفصل الحالي في 3 مدرسة و3 عامًا دراسيًا.');

        $this->assertFalse($first->fresh()->is_current);
        $this->assertDatabaseHas('academic_terms', [
            'academic_year_id' => $own->id,
            'name' => 'الفصل الدراسي الثاني',
            'sort_order' => 1,
            'start_date' => null,
            'end_date' => null,
            'is_current' => true,
        ]);
        $this->assertSame([$first->id, $own->terms()->where('is_current', true)->sole()->id], $own->terms()->pluck('id')->all());
        $this->assertSame(3, $other->terms()->count());
        $this->assertTrue($other->terms()->where('is_current', true)->sole()->is($otherSecond));
        $this->assertFalse($otherThird->fresh()->is_current);
        $this->assertSame(['الفصل الدراسي الأول', 'الفصل الدراسي الثاني'], $platform->terms()->pluck('name')->all());
        $this->assertSame([false, true], $platform->terms()->pluck('is_current')->all());

        $this->post($switch, ['term' => 2])
            ->assertSessionHas('success', 'تم تبديل الفصل الحالي في 0 مدرسة و0 عامًا دراسيًا.');
        $this->assertDatabaseCount('academic_terms', 8);

        $this->post($switch, ['term' => 1])
            ->assertRedirect()
            ->assertSessionHas('success', 'تم تبديل الفصل الحالي في 3 مدرسة و3 عامًا دراسيًا.');
        $this->assertTrue($own->terms()->where('is_current', true)->sole()->is($first));
        $this->assertTrue($other->terms()->where('is_current', true)->sole()->is($otherFirst));
        $this->assertSame([true, false], $platform->terms()->pluck('is_current')->all());
        $this->assertDatabaseCount('academic_terms', 8);

        $this->assertSame($historicTerm->getAttributes(), $historical->terms()->sole()->getAttributes());
        $this->assertSame($own->id, $class->fresh()->academic_year_id);
        $this->assertTrue(AcademicYear::currentForSchool($school->id)->is($own));
        $this->assertTrue(AcademicYear::currentForSchool($fallbackSchool->id)->is($platform));
    }

    public function test_switch_is_unavailable_when_platform_calendar_is_off(): void
    {
        config(['academic_calendar.platform' => false]);

        $this->actingAs($this->createSuperAdmin())
            ->post(route('admin.terms-weeks.switch-term'), ['term' => 2])
            ->assertNotFound();
    }

    public function test_school_admin_cannot_switch_terms(): void
    {
        $this->actingAs($this->createSchoolAdmin())
            ->post(route('admin.terms-weeks.switch-term'), ['term' => 2])
            ->assertForbidden();
    }

    public function test_switch_requires_term_one_or_two(): void
    {
        $year = AcademicYear::factory()->create(['school_id' => null, 'is_current' => true]);
        $this->actingAs($this->createSuperAdmin());
        $switch = route('admin.terms-weeks.switch-term');

        $this->post($switch)->assertSessionHasErrors('term');
        $this->post($switch, ['term' => '1.5'])->assertSessionHasErrors('term');
        $this->post($switch, ['term' => 3])->assertSessionHasErrors('term');
        $this->assertSame(0, $year->terms()->count());
    }

    public function test_unified_page_previews_both_targets_without_writing(): void
    {
        [$school, $unspecified, $fallback] = School::factory()->count(3)->create()->all();
        School::factory()->create();
        $own = AcademicYear::factory()->for($school)->create(['is_current' => true]);
        $own->terms()->create(['name' => 'School term', 'sort_order' => 0, 'is_current' => true]);
        AcademicYear::factory()->for($unspecified)->create(['is_current' => true]);
        AcademicYear::factory()->for($fallback)->create(['is_current' => false]);
        $platform = AcademicYear::factory()->create(['school_id' => null, 'is_current' => true]);
        $platform->terms()->create(['name' => 'First platform term', 'sort_order' => 0]);
        $platform->terms()->create(['name' => 'Second platform term', 'sort_order' => 3, 'is_current' => true]);

        $termsBefore = AcademicTerm::orderBy('id')->get()->toArray();
        $page = route('admin.terms-weeks.landing');
        $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar']);

        $this->get($page)->assertOk()
            ->assertSee('الفصل الحالي لكل المدارس')
            ->assertSee('المدارس المشمولة: 4 | الأعوام الحالية: 3 | على الفصل الأول: 1 | على الفصل الثاني: 2 | غير محدد: 1')
            ->assertSee('أعوام تحتاج إلى إضافة الفصل الأول: 1 | أعوام تحتاج إلى إضافة الفصل الثاني: 2')
            ->assertSee('سيتم جعل الفصل الدراسي الأول هو الفصل الحالي في 4 مدرسة، وسيُضاف الفصل الدراسي الأول إلى 1 عامًا لا يتضمنه.')
            ->assertSee('سيتم جعل الفصل الدراسي الثاني هو الفصل الحالي في 4 مدرسة، وسيُضاف الفصل الدراسي الثاني إلى 2 عامًا لا يتضمنه.');
        $this->assertSame($termsBefore, AcademicTerm::orderBy('id')->get()->toArray());

        $platform->update(['is_current' => false]);
        $unspecified->academicYears()->sole()->terms()->create(['name' => 'School term']);

        $this->get($page)->assertOk()
            ->assertSee('المدارس المشمولة: 2 | الأعوام الحالية: 2 | على الفصل الأول: 1 | على الفصل الثاني: 0 | غير محدد: 1')
            ->assertSee('سيتم جعل الفصل الدراسي الأول هو الفصل الحالي في 2 مدرسة. هل تريد المتابعة؟');
    }
}
