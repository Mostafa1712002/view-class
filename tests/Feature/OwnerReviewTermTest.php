<?php

namespace Tests\Feature;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\School;
use App\Models\Subject;
use Tests\Concerns\BuildsAwwalPlusFixtures;

class OwnerReviewTermTest extends AwwalPlusPermissionsTest
{
    use BuildsAwwalPlusFixtures;

    public function test_copy_requires_the_same_effective_term_name(): void
    {
        $reviewer = $this->createTeacher();
        $reviewer->update(['is_awwal_plus_reviewer' => true]);
        $school = School::factory()->create();
        $first = $this->term($school, 'الفصل الدراسي الأول');
        $second = $this->term($school, 'الفصل الدراسي الثاني');
        $otherSchool = School::factory()->create();
        $matching = $this->term($otherSchool, ' الفصل الدراسي الأول ');
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $bank = $this->bank($school, ['semester_id' => $first->id, 'grade_level' => 5]);
        $otherBank = $this->bank($otherSchool, ['semester_id' => $matching->id, 'grade_level' => 5]);
        $owner = $this->bank(null, ['is_owner_bank' => true, 'visibility' => 'public', 'semester_id' => $matching->id, 'grade_level' => 5]);
        $owner->subjects()->attach($subject);
        $creator = $this->createSuperAdmin();
        $attributes = ['subject_id' => $subject->id];

        $inherited = $this->question($bank, $creator, $attributes + ['body_ar' => 'Inherited term question']);
        $overridden = $this->question($bank, $creator, $attributes + ['semester_id' => $second->id, 'body_ar' => 'Different term question']);
        $sameName = $this->question($otherBank, $creator, $attributes + ['body_ar' => 'Matching term question']);
        $route = route('admin.question-banks.owner-review.copy');
        $destination = ['destination_bank_id' => $owner->id];

        $this->actingAs($reviewer)->post($route, $destination + ['question_ids' => [$inherited->id, $overridden->id]])
            ->assertSessionHasErrors('question_ids');
        $this->assertSame(0, $owner->questions()->count());

        $this->post($route, $destination + ['question_ids' => [$inherited->id, $sameName->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(
            [$inherited->id, $sameName->id],
            $owner->questions()->pluck('copied_from_question_id')->all(),
        );
    }

    public function test_review_page_shows_and_filters_effective_terms(): void
    {
        $reviewer = $this->createTeacher();
        $reviewer->update(['is_awwal_plus_reviewer' => true]);
        $school = School::factory()->create();
        $first = $this->term($school, ' الفصل الدراسي الأول ');
        $second = $this->term($school, 'الفصل الدراسي الثاني');
        $bank = $this->bank($school, ['semester_id' => $first->id]);
        $creator = $this->createSuperAdmin();
        $this->question($bank, $creator, ['body_ar' => 'Inherited term question']);
        $this->question($bank, $creator, ['semester_id' => $second->id, 'body_ar' => 'Overridden term question']);

        app()->setLocale('ar');
        $route = 'admin.question-banks.owner-review';
        $this->actingAs($reviewer)->get(route($route))->assertOk()
            ->assertSee('<th>الفصل الدراسي</th>', false)
            ->assertSee('<td>الفصل الدراسي الأول</td>', false)
            ->assertSee('<td>الفصل الدراسي الثاني</td>', false)
            ->assertSee('value="الفصل الدراسي الأول"', false)
            ->assertSee('value="الفصل الدراسي الثاني"', false)
            ->assertSee('<title>صفحة مراجعة بنوك الأسئلة —', false);

        $this->get(route($route, ['term' => 'الفصل الدراسي الأول']))->assertOk()
            ->assertSee('Inherited term question')->assertDontSee('Overridden term question');
        $this->get(route($route, ['term' => 'الفصل الدراسي الثاني']))->assertOk()
            ->assertSee('Overridden term question')->assertDontSee('Inherited term question');
    }

    private function term(School $school, string $name): AcademicTerm
    {
        $year = AcademicYear::firstOrCreate(['school_id' => $school->id, 'name' => '1447'], [
            'start_date' => '2025-09-01',
            'end_date' => '2026-06-30',
        ]);

        return AcademicTerm::create(['academic_year_id' => $year->id, 'name' => $name]);
    }
}
