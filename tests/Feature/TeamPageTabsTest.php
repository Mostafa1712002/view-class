<?php

namespace Tests\Feature;

use Tests\TestCase;

class TeamPageTabsTest extends TestCase
{
    public function refreshDatabase(): void
    {
        // The full migration history contains MySQL-specific SQL.
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2025_11_30_163212_create_roles_table.php',
            '2025_11_30_163250_create_schools_table.php',
            '2025_11_30_163251_create_sections_table.php',
            '2025_11_30_163321_add_fields_to_users_table.php',
            '2025_11_30_181345_create_notifications_table.php',
            '2025_11_30_202105_add_settings_to_schools_table.php',
            '2026_04_21_100000_create_educational_companies_table.php',
            '2026_04_21_100001_add_multitenant_fields_to_schools_table.php',
            '2026_04_21_100002_add_multitenant_fields_to_users_table.php',
            '2026_04_27_100001_create_job_titles_table.php',
            '2026_04_27_100002_add_job_title_id_to_users_table.php',
            '2026_06_14_300000_create_job_title_permissions_table.php',
            '2026_06_14_300002_add_role_id_description_to_job_titles.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
    }

    public function test_super_admin_can_open_each_team_tab_and_legacy_redirect_preserves_flash(): void
    {
        $this->actingAs($this->createSuperAdmin());

        foreach ([
            'teachers' => 'users.team_tab_teachers',
            'admins' => 'users.team_tab_admins',
            'job-titles' => 'users.team_tab_job_titles',
            'roles' => 'users.team_tab_roles',
        ] as $tab => $label) {
            $this->get(route('admin.users.team.index', ['tab' => $tab]))
                ->assertOk()
                ->assertViewHas('tab', $tab)
                ->assertSeeText(__($label));
        }

        $query = ['q' => 'Sam', 'page' => 2];
        $team = route('admin.users.team.index', ['tab' => 'teachers'] + $query);
        $status = 'Teacher account saved.';
        session()->flash('status', $status);
        session()->ageFlashData();

        $this->get(route('admin.users.teachers.index', $query))->assertRedirect($team);
        $this->get($team)->assertOk()->assertSeeText($status);
    }
}
