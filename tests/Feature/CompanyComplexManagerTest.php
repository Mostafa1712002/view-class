<?php

namespace Tests\Feature;

use App\Models\EducationalCompany;
use App\Models\Permission;
use App\Models\School;
use App\Models\User;
use App\Modules\QuestionBankCore\Models\Compound;
use App\Support\ActiveSchool;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class CompanyComplexManagerTest extends TestCase
{
    use BuildsAwwalPlusFixtures;

    public function test_manager_migration_is_idempotent_and_reversible(): void
    {
        $migration = require database_path('migrations/2026_12_08_100000_add_company_and_complex_manager_roles.php');
        $migration->up();
        $this->assertTrue(Schema::hasIndex('users', ['educational_company_id']));
        $this->assertTrue(Schema::hasIndex('users', ['compound_id']));
        $this->assertDatabaseHas('roles', ['slug' => 'company-manager', 'name' => 'مدير شركة']);
        $this->assertDatabaseHas('roles', ['slug' => 'complex-manager', 'name' => 'مدير مجمع']);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('users', 'educational_company_id'));
        $this->assertFalse(Schema::hasColumn('users', 'compound_id'));
        $this->assertDatabaseMissing('roles', ['slug' => 'company-manager']);
        $this->assertDatabaseMissing('roles', ['slug' => 'complex-manager']);
    }

    public function test_super_admin_can_create_both_manager_types_and_edit_their_links(): void
    {
        $company = EducationalCompany::create(['name_ar' => 'الشركة الأولى', 'name_en' => 'First Company']);
        $otherCompany = EducationalCompany::create(['name_ar' => 'الشركة الثانية', 'name_en' => 'Second Company']);
        $compound = Compound::create(['name_ar' => 'المجمع الأول', 'educational_company_id' => $company->id]);
        $school = School::factory()->create();

        $this->actingAs($this->createSuperAdmin())->withSession(['scope.school_id' => $school->id]);
        foreach (['company' => ['educational_company_id', $company], 'complex' => ['compound_id', $compound]] as $type => [$field, $link]) {
            $this->get(route('admin.users.admins.create', ['manager_type' => $type, 'job_title_id' => 1]))
                ->assertOk()->assertSee('name="'.$field.'"', false)
                ->assertSee($link->name_ar)
                ->assertDontSee('name="job_title_id"', false)
                ->assertDontSee('name="school_ids[]"', false);

            $manager = $this->createManager($type, $link->id, ['school_ids' => [$school->id]]);
            $this->assertEqualsCanonicalizing(['school-admin', $type.'-manager'], $manager->roles->pluck('slug')->all());
            $this->assertSame($link->id, (int) $manager->{$field});
            $this->assertNull($manager->{$type === 'company' ? 'compound_id' : 'educational_company_id'});
            $this->assertNull($manager->school_id);
            $this->assertNull($manager->job_title_id);
            $this->assertSame(__("users.{$type}_manager"), $manager->role_name);

            $this->get(route('admin.users.admins.edit', $manager))->assertOk()
                ->assertSee('name="'.$field.'"', false)
                ->assertDontSee('name="job_title_id"', false);
        }

        $this->get($this->adminsTab())->assertOk()
            ->assertSee(__('users.company_manager').' — '.$company->name_ar)
            ->assertSee(__('users.complex_manager').' — '.$compound->name_ar)
            ->assertViewHas('stats', fn ($stats) => $stats['total'] === 3);

        $manager = User::where('username', 'qa-company-manager')->sole();
        $this->put(route('admin.users.admins.update', $manager), [
            'username' => $manager->username,
            'educational_company_id' => $otherCompany->id,
        ])->assertRedirect(route('admin.users.admins.index'))->assertSessionHasNoErrors();
        $this->assertSame($otherCompany->id, (int) $manager->fresh()->educational_company_id);
    }

    public function test_school_admin_cannot_create_or_manage_manager_accounts(): void
    {
        $company = EducationalCompany::create(['name_ar' => 'شركة', 'name_en' => 'Company']);
        $school = School::factory()->for($company, 'educationalCompany')->create();
        $admin = $this->createSchoolAdmin($school);

        $this->actingAs($this->createSuperAdmin());
        $manager = $this->createManager('company', $company->id);

        $this->actingAs($admin);
        foreach ([
            ['manager_type' => 'company', 'educational_company_id' => $company->id],
            ['educational_company_id' => $company->id],
            ['compound_id' => 1],
        ] as $fields) {
            $this->post(route('admin.users.admins.store'), ['username' => 'unauthorized-manager'] + $fields)
                ->assertForbidden();
        }
        $this->assertDatabaseMissing('users', ['username' => 'unauthorized-manager']);
        $this->get(route('admin.users.admins.create', ['manager_type' => 'company']))->assertForbidden();

        foreach (['show', 'edit'] as $action) {
            $this->get(route('admin.users.admins.'.$action, $manager))
                ->assertRedirect(route('admin.users.admins.index'))->assertSessionHas('error', __('users.not_found'));
        }
        $this->put(route('admin.users.admins.update', $manager), ['username' => 'changed-manager'])
            ->assertRedirect(route('admin.users.admins.index'))->assertSessionHas('error', __('users.not_found'));
        $this->delete(route('admin.users.admins.destroy', $manager))->assertSessionHas('error', __('users.not_found'));
        $this->assertSame($manager->username, $manager->fresh()->username);
        $this->get($this->adminsTab())->assertOk()->assertDontSee($manager->username);
    }

    public function test_company_manager_can_scope_only_to_schools_in_their_company(): void
    {
        $company = EducationalCompany::create(['name_ar' => 'شركة المدير', 'name_en' => 'Manager Company']);
        $otherCompany = EducationalCompany::create(['name_ar' => 'شركة أخرى', 'name_en' => 'Other Company']);
        $school = School::factory()->for($company, 'educationalCompany')->create();
        $second = School::factory()->for($company, 'educationalCompany')->create();
        $outside = School::factory()->for($otherCompany, 'educationalCompany')->create();
        $complex = Compound::create(['name_ar' => 'مجمع متاح', 'educational_company_id' => $company->id]);
        $complex->schools()->attach($second);
        $otherComplex = Compound::create(['name_ar' => 'مجمع آخر', 'educational_company_id' => $otherCompany->id]);
        $otherComplex->schools()->attach($outside);

        $this->actingAs($this->createSuperAdmin());
        $manager = $this->createManager('company', $company->id);
        $manager->managedSchools()->attach($outside);
        $manager->update(['school_id' => $outside->id]);

        $this->actingAs($manager);
        $this->assertEqualsCanonicalizing([$school->id, $second->id], $manager->managedSchoolIds());
        $this->get($this->adminsTab())->assertOk()->assertSee($company->name_ar)
            ->assertDontSee('<select name="company_id"', false)
            ->assertSee('<select name="compound_id"', false)
            ->assertSee('<select name="school_id"', false)
            ->assertSee($complex->name_ar)->assertDontSee($otherComplex->name_ar);
        $this->post(route('scope.set'), ['company_id' => $otherCompany->id, 'compound_id' => $otherComplex->id, 'school_id' => $outside->id])
            ->assertSessionHas('scope.company_id', $company->id);
        $this->assertNull(session('scope.compound_id'));
        $this->assertContains(session('scope.school_id'), [$school->id, $second->id]);
        $this->post(route('scope.set'), ['compound_id' => $complex->id, 'school_id' => $second->id])
            ->assertSessionHas('scope.compound_id', $complex->id)
            ->assertSessionHas('scope.school_id', $second->id);
        $this->get($this->adminsTab())->assertOk();
    }

    public function test_complex_manager_is_locked_to_their_company_and_complex(): void
    {
        $company = EducationalCompany::create(['name_ar' => 'شركة المجمع', 'name_en' => 'Complex Company']);
        $otherCompany = EducationalCompany::create(['name_ar' => 'شركة أخرى', 'name_en' => 'Other Company']);
        $mine = Compound::create(['name_ar' => 'مجمع المدير', 'educational_company_id' => $company->id]);
        $other = Compound::create(['name_ar' => 'مجمع آخر', 'educational_company_id' => $company->id]);
        $school = School::factory()->for($company, 'educationalCompany')->create();
        $second = School::factory()->for($company, 'educationalCompany')->create();
        $outside = School::factory()->for($company, 'educationalCompany')->create();
        $mine->schools()->attach([$school->id, $second->id]);
        $other->schools()->attach($outside);

        $this->actingAs($this->createSuperAdmin());
        $manager = $this->createManager('complex', $mine->id);
        $this->actingAs($manager);
        $this->assertEqualsCanonicalizing([$school->id, $second->id], $manager->managedSchoolIds());
        $this->get($this->adminsTab())->assertOk()->assertSee($company->name_ar)->assertSee($mine->name_ar)
            ->assertDontSee('<select name="company_id"', false)
            ->assertDontSee('<select name="compound_id"', false)
            ->assertSee('<select name="school_id"', false)
            ->assertDontSee($other->name_ar);

        $this->post(route('scope.set'), ['company_id' => $otherCompany->id, 'compound_id' => $other->id, 'school_id' => $outside->id])
            ->assertSessionHas('scope.company_id', $company->id)->assertSessionHas('scope.compound_id', $mine->id);
        $this->assertContains(session('scope.school_id'), [$school->id, $second->id]);
        $this->get($this->adminsTab())->assertOk();

        $mine->schools()->detach($second);
        $this->actingAs($manager->fresh());
        $this->post(route('scope.set'), ['company_id' => $otherCompany->id, 'compound_id' => $other->id, 'school_id' => $outside->id])
            ->assertSessionHas('scope.company_id', $company->id)
            ->assertSessionHas('scope.compound_id', $mine->id)
            ->assertSessionHas('scope.school_id', $school->id);
    }

    public function test_manager_of_a_company_without_schools_has_no_active_scope(): void
    {
        $company = EducationalCompany::create(['name_ar' => 'شركة بلا مدارس', 'name_en' => 'Company Without Schools']);
        $outside = School::factory()->create();

        $this->actingAs($this->createSuperAdmin());
        $manager = $this->createManager('company', $company->id);
        $this->actingAs($manager)->withSession(['scope.school_id' => $outside->id]);
        $this->assertNull(ActiveSchool::id());
        $this->assertFalse(ActiveSchool::seesAllSchools());
        $this->post(route('scope.set'), ['school_id' => $outside->id])->assertSessionHas('scope.company_id', $company->id);
        $this->assertNull(session('scope.school_id'));
        $this->get($this->adminsTab())->assertForbidden();
        $this->get(route('admin.question-banks.index'))->assertForbidden();
    }

    public function test_null_school_ids_do_not_authorize_impersonation_or_password_resets(): void
    {
        $company = EducationalCompany::create(['name_ar' => 'شركة', 'name_en' => 'Company']);
        School::factory()->for($company, 'educationalCompany')->create();
        $compound = Compound::create(['name_ar' => 'مجمع', 'educational_company_id' => $company->id]);
        $this->actingAs($this->createSuperAdmin());
        $actor = $this->createManager('company', $company->id);
        $target = $this->createManager('complex', $compound->id);
        $permission = Permission::firstOrCreate(['slug' => 'viewing.login_as_user'], [
            'name' => 'View as user', 'group' => 'viewing',
        ]);
        $actor->roles()->where('slug', 'school-admin')->sole()->permissions()->syncWithoutDetaching($permission);

        $this->actingAs($actor->fresh());
        $this->get(route('admin.users.impersonate.confirm', $target))->assertForbidden();
        $schoollessUser = User::factory()->create();
        $this->get(route('admin.users.impersonate.confirm', $schoollessUser))->assertForbidden();
        $this->post(route('admin.users.cards.regenerate', $target))->assertForbidden();
    }

    public function test_company_manager_can_delete_general_banks_only_within_their_company(): void
    {
        $company = EducationalCompany::create(['name_ar' => 'شركة', 'name_en' => 'Company']);
        $active = School::factory()->for($company, 'educationalCompany')->create();
        $owner = School::factory()->for($company, 'educationalCompany')->create();
        $ownBank = $this->bank($owner, ['visibility' => 'public']);
        $ownBank->sharedSchools()->attach($owner);
        $otherBank = $this->bank(School::factory()->create(), ['visibility' => 'public']);

        $this->actingAs($this->createSuperAdmin());
        $manager = $this->createManager('company', $company->id);
        $this->actingAs($manager)->withSession(['scope.school_id' => $active->id]);
        $this->delete(route('admin.question-banks.destroy', $otherBank))->assertForbidden();
        $this->delete(route('admin.question-banks.destroy', $ownBank))->assertRedirect(route('admin.question-banks.index'));
        $this->assertNotNull($otherBank->fresh());
        $this->assertSoftDeleted($ownBank);
    }

    public function test_only_super_admin_sees_the_manager_creation_buttons(): void
    {
        $this->actingAs($this->createSuperAdmin());
        $company = route('admin.users.admins.create', ['manager_type' => 'company']);
        $complex = route('admin.users.admins.create', ['manager_type' => 'complex']);
        $this->get($this->adminsTab())->assertOk()->assertSee($company)->assertSee($complex);

        $this->actingAs($this->createSchoolAdmin());
        $this->get($this->adminsTab())->assertOk()->assertDontSee($company)->assertDontSee($complex);
    }

    private function createManager(string $type, int $linkId, array $extra = []): User
    {
        $username = 'qa-'.$type.'-manager';
        $field = $type === 'company' ? 'educational_company_id' : 'compound_id';
        $this->post(route('admin.users.admins.store'), [
            'username' => $username,
            'manager_type' => $type,
            $field => $linkId,
        ] + $extra)->assertRedirect(route('admin.users.admins.index'))->assertSessionHasNoErrors();

        return User::where('username', $username)->sole();
    }

    private function adminsTab(): string
    {
        return route('admin.users.team.index', ['tab' => 'admins']);
    }
}
