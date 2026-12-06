<?php

namespace Tests\Feature;

use App\Models\MasterSubject;
use App\Models\School;
use App\Models\Subject;
use App\Support\SubjectKey;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class MasterSubjectsTest extends TestCase
{
    use BuildsAwwalPlusFixtures;

    public function test_master_subject_management_requires_a_super_admin(): void
    {
        $routes = 'admin.master-subjects.';
        $this->actingAs($this->createSchoolAdmin());
        $this->get(route($routes.'index'))->assertForbidden();
        $this->get(route($routes.'mapping'))->assertForbidden();

        $this->actingAs($this->createSuperAdmin())->post(route($routes.'store'), [
            'name_ar' => 'اللغة العربية',
            'name_en' => 'Arabic',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $master = MasterSubject::sole();
        $this->assertTrue($master->is_active);
        $this->get(route($routes.'index'))->assertOk()->assertSee('اللغة العربية');
        $this->schoolSubject('عربي', School::factory()->create(), $master);
        $this->delete(route($routes.'destroy', $master))->assertSessionHas('error');
        $this->put(route($routes.'update', $master), ['name_ar' => $master->name_ar, 'is_active' => '0'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse($master->fresh()->is_active);
    }

    public function test_mapping_suggests_normalized_names_and_saves_individual_and_bulk_links(): void
    {
        $this->assertSame(SubjectKey::normalize('اللغة العربية'), SubjectKey::normalize('العربي'));
        $this->assertSame(SubjectKey::normalize('العربي'), SubjectKey::normalize('عربي'));
        $this->assertSame('عربي', SubjectKey::normalize('  مَادَة  اللُّغَة الْعَرَبِـيَّة  '));

        $school = School::factory()->create();
        $arabic = $this->schoolSubject('عربي', $school);
        $second = $this->schoolSubject('العربي', $school);
        $third = $this->schoolSubject('لغة عربية', $school);
        $master = MasterSubject::create(['name_ar' => 'اللغة العربية']);
        $routes = 'admin.master-subjects.';
        $this->actingAs($this->createSuperAdmin());
        $this->get(route($routes.'mapping', ['school_id' => $school->id, 'unmapped' => 1, 'q' => 'عربي']))
            ->assertOk()->assertSee('مقترح')->assertSee('name="map['.$arabic->id.']"', false)
            ->assertSee('value="'.$master->id.'" selected', false);
        $this->assertNull($arabic->fresh()->master_subject_id);

        $this->put(route($routes.'save-mapping'), ['map' => [$arabic->id => $master->id]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals($master->id, $arabic->fresh()->master_subject_id);

        $this->put(route($routes.'save-mapping'), [
            'bulk_ids' => [$second->id, $third->id],
            'bulk_master_id' => $master->id,
            'map' => [$arabic->id => ''],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertCount(3, $master->subjects);

        $this->put(route($routes.'save-mapping'), ['map' => [$arabic->id => '']])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($arabic->fresh()->master_subject_id);
    }

    public function test_school_subject_form_can_keep_or_clear_its_inactive_master(): void
    {
        $admin = $this->createSchoolAdmin();
        $master = MasterSubject::create(['name_ar' => 'اللغة العربية']);
        $other = MasterSubject::create(['name_ar' => 'الرياضيات', 'is_active' => false]);
        $routes = 'admin.subjects.';
        $this->actingAs($admin)->get(route($routes.'create'))->assertOk()
            ->assertSee($master->name_ar)->assertDontSee($other->name_ar);
        $this->post(route($routes.'store'), ['name' => 'عربي', 'master_subject_id' => $master->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        $subject = Subject::sole();
        $this->assertEquals($master->id, $subject->master_subject_id);

        $master->update(['is_active' => false]);
        $this->get(route($routes.'edit', $subject))->assertOk()
            ->assertSee('value="'.$master->id.'" selected', false)->assertDontSee($other->name_ar);
        $this->put(route($routes.'update', $subject), ['name' => 'العربي', 'master_subject_id' => $master->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals($master->id, $subject->fresh()->master_subject_id);
        $this->put(route($routes.'update', $subject), ['name' => 'العربي', 'master_subject_id' => ''])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($subject->fresh()->master_subject_id);
    }

    public function test_review_filters_and_copies_across_schools_with_a_shared_master(): void
    {
        $admin = $this->createSuperAdmin();
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();
        $arabic = MasterSubject::create(['name_ar' => 'اللغة العربية']);
        $math = MasterSubject::create(['name_ar' => 'الرياضيات']);
        $subjectA = $this->schoolSubject('عربي', $schoolA, $arabic);
        $subjectB = $this->schoolSubject('العربية', $schoolB, $arabic);
        $unmapped = $this->schoolSubject('عربي', $schoolB);
        $bankB = $this->bank($schoolB, ['grade_level' => 5]);
        $bankB->subjects()->attach($subjectB);
        $questionA = $this->question($this->bank($schoolA), $admin, ['subject_id' => $subjectA->id, 'grade_id' => 5, 'body_ar' => 'Arabic question A']);
        $questionB = $this->question($bankB, $admin, ['body_ar' => 'Arabic question B']);
        $this->question($this->bank($schoolB), $admin, ['subject_id' => $unmapped->id, 'body_ar' => 'Unmapped question']);

        $destination = $this->bank(null, ['is_owner_bank' => true]);
        $otherSubject = $this->schoolSubject('رياضيات', null, $math);
        $destination->subjects()->attach($otherSubject);

        $routes = 'admin.question-banks.owner-review';
        $this->actingAs($admin)->get(route($routes, ['subject_id' => 'm'.$arabic->id]))
            ->assertOk()->assertSee('Arabic question A')->assertSee('Arabic question B')->assertDontSee('Unmapped question')
            ->assertSee('data-subject="m'.$arabic->id.'"', false)->assertSee('data-subjects="m'.$math->id.'"', false)
            ->assertSee('data-schools="'.$schoolA->id.','.$schoolB->id.'"', false);
        $this->get(route($routes, ['subject_id' => $unmapped->id]))
            ->assertOk()->assertSee('Unmapped question')->assertDontSee('Arabic question A');

        $data = ['question_ids' => [$questionA->id, $questionB->id], 'destination_bank_id' => $destination->id];
        $this->post(route($routes.'.copy'), $data)->assertSessionHasErrors([
            'question_ids' => __('master_subjects.destination_missing_subject', ['subject' => $arabic->name_ar]),
        ]);
        $this->assertSame(0, $destination->questions()->count());

        $destinationSubject = $this->schoolSubject('عربي موحد', null, $arabic);
        $destination->subjects()->attach($destinationSubject);
        $this->post(route($routes.'.copy'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals(
            [$questionA->id => $destinationSubject->id, $questionB->id => $destinationSubject->id],
            $destination->questions()->pluck('subject_id', 'copied_from_question_id')->all(),
        );
    }

    public function test_review_rejects_mixed_subject_keys_and_grades(): void
    {
        $admin = $this->createSuperAdmin();
        $arabic = MasterSubject::create(['name_ar' => 'اللغة العربية']);
        $math = MasterSubject::create(['name_ar' => 'الرياضيات']);
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();
        $bankA = $this->bank($schoolA);
        $bankB = $this->bank($schoolB);
        $unmappedA = $this->schoolSubject('عربي', $schoolA);
        $unmappedB = $this->schoolSubject('عربي', $schoolB);
        $mappedA = $this->schoolSubject('العربي', $schoolA, $arabic);
        $mappedB = $this->schoolSubject('رياضيات', $schoolB, $math);
        $unmappedQuestionA = $this->question($bankA, $admin, ['subject_id' => $unmappedA->id, 'grade_id' => 5]);
        $unmappedQuestionB = $this->question($bankB, $admin, ['subject_id' => $unmappedB->id, 'grade_id' => 5]);
        $mappedQuestionA = $this->question($bankA, $admin, ['subject_id' => $mappedA->id, 'grade_id' => 5]);
        $mappedQuestionB = $this->question($bankB, $admin, ['subject_id' => $mappedB->id, 'grade_id' => 5]);
        $otherGrade = $this->question($bankA, $admin, ['subject_id' => $mappedA->id, 'grade_id' => 6]);
        $destination = $this->bank(null, ['is_owner_bank' => true]);

        $this->actingAs($admin);
        foreach ([
            [$unmappedQuestionA, $unmappedQuestionB],
            [$mappedQuestionA, $mappedQuestionB],
            [$mappedQuestionA, $unmappedQuestionB],
            [$mappedQuestionA, $otherGrade],
        ] as [$first, $second]) {
            $this->post(route('admin.question-banks.owner-review.copy'), [
                'question_ids' => [$first->id, $second->id],
                'destination_bank_id' => $destination->id,
            ])->assertSessionHasErrors(['question_ids' => __('question_banks.awwal_plus_review.mixed_selection')]);
        }
        $this->assertSame(0, $destination->questions()->count());
    }

    private function schoolSubject(string $name, ?School $school, ?MasterSubject $master = null): Subject
    {
        return Subject::create(['name' => $name, 'school_id' => $school?->id, 'master_subject_id' => $master?->id]);
    }
}
