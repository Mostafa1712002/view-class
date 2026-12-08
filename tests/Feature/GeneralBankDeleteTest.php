<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class GeneralBankDeleteTest extends TestCase
{
    use BuildsAwwalPlusFixtures;

    public function test_owning_school_admin_can_delete_a_general_bank(): void
    {
        $school = School::factory()->create();
        $bank = $this->bank($school, ['visibility' => 'public']);
        $delete = route('admin.question-banks.destroy', $bank);

        $this->actingAs($this->createSchoolAdmin($school))
            ->get(route('admin.question-banks.index'))->assertOk()
            ->assertSee('action="'.$delete.'"', false)
            ->assertSee(route('admin.question-banks.questions.index', $bank))
            ->assertSee(route('admin.question-banks.edit', $bank))
            ->assertDontSee('qb-dropdown', false)
            ->assertDontSee(route('admin.question-banks.copy-to-my-school', $bank));

        $this->delete($delete)->assertRedirect(route('admin.question-banks.index'));
        $this->assertSoftDeleted($bank);
    }

    public function test_other_school_admin_sees_the_bank_without_a_delete_button_and_gets_403(): void
    {
        $bank = $this->bank(School::factory()->create(), ['visibility' => 'public']);
        $delete = route('admin.question-banks.destroy', $bank);

        $this->actingAs($this->createSchoolAdmin())
            ->get(route('admin.question-banks.index'))->assertOk()
            ->assertSee($bank->name_ar)
            ->assertDontSee('action="'.$delete.'"', false);

        $this->delete($delete)->assertForbidden();
        $this->assertNotSoftDeleted($bank);
    }

    public function test_teachers_and_staff_cannot_delete_a_general_bank_owned_by_their_school(): void
    {
        $school = School::factory()->create();
        $bank = $this->bank($school, ['visibility' => 'public']);

        $this->actingAs($this->createTeacher($school))
            ->delete(route('admin.question-banks.destroy', $bank))->assertForbidden();
        $staff = User::factory()->for($school)->create();
        $staff->roles()->attach(Role::where('slug', 'staff')->sole());
        $this->actingAs($staff)
            ->delete(route('admin.question-banks.destroy', $bank))->assertForbidden();
        $this->assertNotSoftDeleted($bank);
    }

    public function test_super_admin_can_delete_across_school_scopes(): void
    {
        $owner = School::factory()->create();
        $other = School::factory()->create();
        $general = $this->bank($owner, ['visibility' => 'public']);
        $general->sharedSchools()->attach($owner);
        $private = $this->bank($owner);

        $this->actingAs($this->createSuperAdmin())->withSession(['scope.school_id' => $other->id]);
        foreach ([$general, $private] as $bank) {
            $this->delete(route('admin.question-banks.destroy', $bank))
                ->assertRedirect(route('admin.question-banks.index'));
            $this->assertSoftDeleted($bank);
        }
    }

    public function test_only_super_admin_can_delete_a_general_bank_with_no_school(): void
    {
        $bank = $this->bank(null, ['visibility' => 'public']);
        $delete = route('admin.question-banks.destroy', $bank);

        $this->actingAs($this->createSchoolAdmin())->delete($delete)->assertForbidden();
        $this->actingAs($this->createTeacher())->delete($delete)->assertForbidden();
        $this->assertNotSoftDeleted($bank);

        $this->actingAs($this->createSuperAdmin())->delete($delete)
            ->assertRedirect(route('admin.question-banks.index'));
        $this->assertSoftDeleted($bank);
    }
}
