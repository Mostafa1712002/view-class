<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\School;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Actions\Import\ParseSkillsExcel;
use App\Modules\QuestionBankCore\Actions\Import\ReadySubjectSkillsExcel;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Modules\QuestionBanks\Support\QuestionBankClassification;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class PlatformSkillsTest extends TestCase
{
    use BuildsAwwalPlusFixtures;

    private const MIGRATION = '2026_12_09_300000_platform_skills_awwal_plus';

    private const ROUTE = 'admin.qb.skills.';

    public function refreshDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config([
            'awwal_plus.sync' => true,
            'academic_calendar.fixed_terms_weeks' => true,
            'database.connections.awwal_plus' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);

        $paths = [];
        foreach (['0001_01_01_000000_*', '2025_11_30_*', '2026_04_21_*', '2026_04_26_*', '2026_04_27_*',
            '2026_04_28_10000[123]_*', '2026_04_28_11000*', '2026_05_17_100001_*', '2026_05_17_100002_*',
            '2026_05_18_12006[123]_*', '2026_05_25_120000_su_*', '2026_05_25_120001_qb_*',
            '2026_06_12_210001_*', '2026_06_14_300000_*',
            '2026_06_15_500001_qbcore_*', '2026_06_15_500003_qbcore_*', '2026_06_15_500004_qbcore_*',
            '2026_06_15_500006_qbcore_*', '2026_06_15_500008_qbcore_*', '2026_06_16_500001_qbcore_*',
            '2026_07_09_030000_*', '2026_07_11_*', '2026_07_25_000100_*', '2026_08_05_120000_*', '2026_11_30_210000_*',
            '2026_12_09_100000_*', '2026_12_09_200000_*', self::MIGRATION] as $pattern) {
            $paths = array_merge($paths, glob(database_path('migrations/'.$pattern.'.php')));
        }
        sort($paths);
        foreach ($paths as $path) {
            $migration = require $path;
            if ($migration->shouldRun()) {
                try {
                    $migration->up();
                } catch (QueryException $e) {
                    // SQLite can add the fields, but cannot widen the type with MySQL's MODIFY.
                    if (! str_contains($e->getMessage(), 'MODIFY COLUMN type')) {
                        throw $e;
                    }
                }
            }
        }
    }

    public function test_migration_globalizes_and_merges_skills_and_repoints_references(): void
    {
        $migration = require database_path('migrations/'.self::MIGRATION.'.php');
        $migration->down();
        config(['awwal_plus.sync' => false]);
        $this->assertFalse($migration->shouldRun());
        $migration->up();
        $this->assertFalse(Schema::hasTable('skill_weeks'));
        $this->assertFalse(Schema::hasColumn('skills', 'external_id'));
        config(['awwal_plus.sync' => true]);

        $school = School::factory()->create();
        $admin = $this->createSchoolAdmin($school);
        $ready = Subject::factory()->create(['school_id' => null, 'name' => 'القراءة']);
        $decoy = Subject::factory()->create(['school_id' => null, 'name' => 'مادة المدرسة']);
        $template = Subject::factory()->for($school)->create(['name' => $decoy->name, 'template_subject_id' => $ready->id]);
        $trashedTemplate = Subject::factory()->create(['school_id' => null]);
        $trashedTemplate->delete();
        $sameName = Subject::factory()->for($school)->create(['name' => 'القِراءة', 'template_subject_id' => $trashedTemplate->id]);
        $unmatched = Subject::factory()->for($school)->create(['name' => 'مادة بلا نظير']);
        $data = ['school_id' => $school->id, 'term_number' => 1];
        $kept = Skill::create($data + ['name' => 'إتقان القراءة', 'subject_id' => $template->id, 'week_number' => 8, 'grade_level' => 5]);
        $merged = Skill::create($data + ['name' => 'اتْقان  القراءة', 'subject_id' => $sameName->id, 'week_number' => 3, 'grade_level' => 4]);
        $trashed = Skill::create($data + ['name' => $kept->name, 'subject_id' => $ready->id, 'week_number' => 9]);
        $trashed->delete();
        $mergedTrashed = Skill::create($data + ['name' => $kept->name, 'subject_id' => $sameName->id, 'week_number' => 10]);
        $mergedTrashed->delete();
        $legacy = Skill::create($data + ['name' => 'مهارة قديمة', 'subject_id' => $unmatched->id]);
        $question = $this->question($this->bank($school), $admin, ['skill_id' => $merged->id]);
        $passageId = DB::table('passages')->insertGetId(['skill_id' => $merged->id]);

        $migration->up();
        $migration->up();

        $kept->refresh();
        $this->assertSame(3, Skill::withTrashed()->count());
        $this->assertSame(0, Skill::withTrashed()->whereNotNull('school_id')->count());
        $this->assertSame([$ready->id, 3, 4], [$kept->subject_id, $kept->week_number, $kept->grade_level]);
        $this->assertSame([3, 8], $kept->weekNumbers());
        $this->assertSame([4, 5], $kept->gradeLevels());
        $archived = Skill::onlyTrashed()->sole();
        $this->assertSame($trashed->id, $archived->id);
        $this->assertEquals($trashed->deleted_at, $archived->deleted_at);
        $this->assertSame([9, 10], $archived->weekNumbers());
        $this->assertDatabaseHas('bank_questions', ['id' => $question->id, 'skill_id' => $kept->id]);
        $this->assertDatabaseHas('passages', ['id' => $passageId, 'skill_id' => $kept->id]);
        $this->assertSame($unmatched->id, $legacy->fresh()->subject_id);
    }

    public function test_super_admin_can_create_update_and_filter_multiple_weeks_and_grades(): void
    {
        $school = School::factory()->create();
        $this->actingAs($this->createSuperAdmin())->withSession(['scope.school_id' => $school->id, 'locale' => 'ar']);
        $ready = Subject::factory()->create(['school_id' => null, 'name' => 'القراءة', 'grade_levels' => [3, 5]]);
        $schoolSubject = Subject::factory()->for($school)->create(['name' => 'مادة خاصة بالمدرسة']);
        $this->get(route(self::ROUTE.'create'))->assertOk()
            ->assertSee('name="weeks[]"', false)->assertSee('name="grade_levels[]"', false)
            ->assertSee($ready->name)->assertDontSee($schoolSubject->name);

        $data = ['name' => 'مهارة القراءة', 'status' => 'active', 'subject_id' => $ready->id, 'term_number' => 1];
        $this->post(route(self::ROUTE.'store'), $data + ['weeks' => [19, 2], 'grade_levels' => [5, 3], 'school_id' => $school->id])
            ->assertSessionHasNoErrors()->assertRedirect(route(self::ROUTE.'index'));
        $skill = Skill::sole();
        $this->assertSame([null, 2, 3], [$skill->school_id, $skill->week_number, $skill->grade_level]);
        $this->assertSame([2, 19], $skill->weekNumbers());
        $this->assertSame([3, 5], $skill->gradeLevels());
        $this->get(route(self::ROUTE.'index', ['week_number' => 19, 'grade_level' => 5]))->assertOk()
            ->assertViewHas('skills', fn ($skills) => $skills->total() === 1)
            ->assertSee('الأسبوع 2، الأسبوع 19')->assertSee('الثالث الابتدائي، الخامس الابتدائي');

        $skill->update(['term_number' => 3]);
        $ready->update(['grade_levels' => [3, 6]]);
        $this->get(route(self::ROUTE.'edit', $skill->id))->assertOk()
            ->assertSee('الفصل الثالث')->assertSee('<option value="5" selected>', false);
        $this->put(route(self::ROUTE.'update', $skill->id), array_replace($data, [
            'term_number' => 3, 'weeks' => [4, 14], 'grade_levels' => [5, 6],
        ]))->assertSessionHasNoErrors();
        $skill->refresh();
        $this->assertSame([3, 4, 5], [$skill->term_number, $skill->week_number, $skill->grade_level]);
        $this->assertSame([4, 14], $skill->weekNumbers());
        $this->assertSame([5, 6], $skill->gradeLevels());
    }

    public function test_school_admin_with_write_permissions_can_only_view_platform_skills(): void
    {
        $admin = $this->createSchoolAdmin();
        $role = $admin->roles()->firstOrFail();
        foreach (['view', 'create', 'edit', 'delete', 'import'] as $action) {
            $slug = 'skills.'.$action;
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'skills'])->id]);
        }
        $skill = Skill::create(['name' => 'مهارة عامة', 'status' => 'active']);
        $this->actingAs($admin);
        $this->get(route(self::ROUTE.'index'))->assertOk()->assertSee($skill->name)
            ->assertSee('المهارات تُدار من إدارة المنصة وتظهر هنا للاطلاع فقط')
            ->assertDontSee('إضافة مهارة')->assertDontSee('استيراد Excel')
            ->assertDontSee('title="تعديل"', false)->assertDontSee('title="حذف"', false);
        $this->get(route(self::ROUTE.'create'))->assertForbidden();
        $this->post(route(self::ROUTE.'store'))->assertForbidden();
        $this->get(route(self::ROUTE.'edit', $skill->id))->assertForbidden();
        $this->put(route(self::ROUTE.'update', $skill->id))->assertForbidden();
        $this->delete(route(self::ROUTE.'destroy', $skill->id))->assertForbidden();
        $this->get(route(self::ROUTE.'import.index'))->assertForbidden();
        $this->get(route(self::ROUTE.'import.template'))->assertForbidden();
        $this->post(route(self::ROUTE.'import.preview'))->assertForbidden();
        $this->post(route(self::ROUTE.'import.confirm', 1))->assertForbidden();
    }

    public function test_platform_skill_requires_ready_subject_fixed_term_and_valid_selections(): void
    {
        $this->actingAs($this->createSuperAdmin());
        $ready = Subject::factory()->create(['school_id' => null, 'grade_levels' => [3, 5]]);
        $schoolSubject = Subject::factory()->create();
        $trashed = Subject::factory()->create(['school_id' => null]);
        $trashed->delete();
        $url = route(self::ROUTE.'store');
        $base = ['name' => 'مهارة', 'status' => 'active'];
        $this->post($url, $base)->assertSessionHasErrors(['subject_id', 'term_number', 'weeks', 'grade_levels']);
        foreach ([$schoolSubject, $trashed] as $subject) {
            $this->post($url, $base + ['subject_id' => $subject->id, 'term_number' => 1, 'weeks' => [3], 'grade_levels' => [3]])
                ->assertSessionHasErrors('subject_id');
        }
        $this->post($url, $base + ['subject_id' => $ready->id, 'term_number' => 3, 'weeks' => [3, 3, 20], 'grade_levels' => [3, 3, 13]])
            ->assertSessionHasErrors(['term_number', 'weeks.0', 'weeks.2', 'grade_levels.0', 'grade_levels.2']);
        $this->post($url, $base + ['subject_id' => $ready->id, 'term_number' => 1, 'weeks' => [3], 'grade_levels' => [9]])
            ->assertSessionHasErrors('grade_levels');
        $this->assertDatabaseEmpty('skills');
    }

    public function test_skills_import_takes_the_subject_from_the_page_and_merges_the_weeks_of_a_skill(): void
    {
        $this->actingAs($this->createSuperAdmin());
        $ready = Subject::factory()->create(['school_id' => null, 'name' => 'اللغة العربية', 'grade_levels' => [3, 4]]);
        $local = Subject::factory()->create(['name' => 'مادة محلية']);
        $existing = Skill::create(['name' => 'مهارة مسجلة', 'subject_id' => $ready->id, 'term_number' => 1, 'grade_level' => 3, 'week_number' => 1]);
        $existing->grades()->create(['grade_level' => 3]);
        $rows = [
            ['مهارة ممتدة', 3, 1, 8],
            ['مهارة ممتدة', 3, 1, 7],
            ['مهارة ممتدة', 3, 1, 8],      // repeated row
            ['مهارة ممتدة', 4, 1, 7],      // another grade is another skill
            ['مهارة ممتدة', '٣', '٢', '١٩'], // Arabic digits, another term
            ['مُهارة مسجلة', 3, 1, 5],     // already saved
            ['مهارة', 5, 1, 1],            // grade not linked to the subject
            ['مهارة', 3, 3, 1],
            ['مهارة', 3, 1, 20],
            ['مهارة', 3, 1, '1,2'],
            ['', 3, 1, 1],
        ];
        $preview = route(self::ROUTE.'import.preview');

        $this->post($preview, ['file' => $this->skillsFile($rows)])->assertSessionHasErrors('subject_id');
        $this->post($preview, ['file' => $this->skillsFile($rows), 'subject_id' => $local->id])->assertSessionHasErrors('subject_id');
        $response = $this->post($preview, ['file' => $this->skillsFile($rows), 'subject_id' => $ready->id])->assertOk()
            ->assertViewHas('skillCount', 3);
        $this->assertSame(
            ['valid', 'valid', 'invalid', 'valid', 'valid', 'invalid', 'invalid', 'invalid', 'invalid', 'invalid', 'invalid'],
            array_column($response->viewData('rows'), 'status'),
        );

        $confirm = route(self::ROUTE.'import.confirm', $response->viewData('batch')->id);
        $this->post($confirm)->assertRedirect(route(self::ROUTE.'index'));
        $this->post($confirm)->assertSessionHasErrors('file');
        $imported = Skill::whereKeyNot($existing->id)->orderBy('id')->get();
        $this->assertSame([[3, 1, [7, 8]], [4, 1, [7]], [3, 2, [19]]], $imported->map(fn ($skill) => [
            $skill->gradeLevels()[0], $skill->term_number, $skill->weekNumbers(),
        ])->all());
        $this->assertSame([$ready->id], $imported->pluck('subject_id')->unique()->all());
        $this->assertSame(['active'], $imported->pluck('status')->unique()->all());
    }

    public function test_skills_import_rejects_stale_previews_and_files_that_do_not_match_the_template(): void
    {
        $this->actingAs($this->createSuperAdmin());
        $ready = Subject::factory()->create(['school_id' => null, 'grade_levels' => [3]]);
        $preview = fn ($file) => $this->post(route(self::ROUTE.'import.preview'), ['file' => $file, 'subject_id' => $ready->id]);

        $first = $preview($this->skillsFile([['مهارة', 3, 1, 1]]))->viewData('batch');
        $second = $preview($this->skillsFile([['مهارة', 3, 1, 2]]))->viewData('batch');
        $this->post(route(self::ROUTE.'import.confirm', $first->id))->assertSessionHasNoErrors();
        $this->post(route(self::ROUTE.'import.confirm', $second->id))->assertSessionHasErrors('file');
        $this->assertSame(1, Skill::count());

        $preview($this->skillsFile([['مهارة', $ready->name, 3, 1, 1, 'active']], ParseSkillsExcel::COLUMNS))->assertSessionHasErrors('file');

        $path = $this->get(route(self::ROUTE.'import.template'))->assertOk()->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        $this->assertSame(array_values(ReadySubjectSkillsExcel::COLUMNS), $sheet->rangeToArray('A1:D1')[0]);
        $this->assertNull($sheet->getCell('A2')->getValue());
        $preview(UploadedFile::fake()->createWithContent('empty.xlsx', file_get_contents($path)))->assertSessionHasErrors('file');
        $sheet->fromArray(['مهارة من النموذج', 3, 2, 4], null, 'A2');
        $preview($this->xlsx($sheet->getParent()))->assertOk()->assertViewHas('skillCount', 1)->assertViewHas('rows', fn ($rows) => count($rows) === 1);
    }

    private function skillsFile(array $rows, ?array $header = null): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([$header ?? array_values(ReadySubjectSkillsExcel::COLUMNS), ...$rows]);

        return $this->xlsx($spreadsheet);
    }

    private function xlsx(Spreadsheet $spreadsheet): UploadedFile
    {
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');

        return UploadedFile::fake()->createWithContent('skills.xlsx', ob_get_clean());
    }

    public function test_classification_expands_weeks_and_matches_template_and_normalized_subject_name(): void
    {
        $school = School::factory()->create();
        $this->actingAs($this->createSchoolAdmin($school));
        $ready = Subject::factory()->create(['school_id' => null, 'name' => 'القراءة']);
        $template = Subject::factory()->for($school)->create(['name' => 'مطالعة', 'template_subject_id' => $ready->id]);
        $sameName = Subject::factory()->for($school)->create(['name' => 'القِراءة']);
        $bank = $this->bank($school, ['term_number' => 1, 'grade_level' => 5]);
        $base = ['subject_id' => $ready->id, 'term_number' => 1];
        $multi = Skill::create($base + ['name' => 'مهارة متعددة', 'grade_level' => 3, 'week_number' => 2]);
        $multi->weeks()->createMany([['week_number' => 8], ['week_number' => 2]]);
        $multi->grades()->createMany([['grade_level' => 3], ['grade_level' => 5]]);
        $general = Skill::create($base + ['name' => 'مهارة عامة']);
        $hidden = Skill::create($base + ['name' => 'مهارة غير نشطة', 'status' => 'inactive']);
        $wrongGrade = Skill::create($base + ['name' => 'مهارة صف آخر']);
        $wrongGrade->grades()->create(['grade_level' => 3]);

        foreach ([$template, $sameName] as $subject) {
            $bank->subjects()->sync([$subject->id]);
            $classification = new QuestionBankClassification($bank, $school->id);
            $weeks = $classification->weeks();
            $skills = $classification->skills($weeks);
            $this->assertCount(3, $skills);
            $this->assertSame([2, 8], $skills->where('id', $multi->id)->pluck('week_number')->all());
            $this->assertSame([null], $skills->where('id', $general->id)->pluck('week_number')->all());
            $this->assertSame([8], $classification->skills($weeks->where('id', 8))->where('id', $multi->id)->pluck('week_number')->all());
            $this->assertTrue($classification->skills($weeks, $hidden->id)->contains('id', $hidden->id));
            $this->getJson(route('admin.qb.scope.skills', ['subject_id' => $subject->id]))
                ->assertOk()->assertJsonFragment(['id' => $multi->id, 'name' => $multi->name]);
        }

        $this->get(route('admin.question-banks.questions.index', [$bank, 'skill_id' => $multi->id]))->assertOk()
            ->assertViewHas('skills', fn ($skills) => $skills->where('id', $multi->id)->count() === 1);

        $bank->grade_level = null;
        $classification = new QuestionBankClassification($bank, $school->id);
        $this->assertSame([$general->id], $classification->skills($classification->weeks())->pluck('id')->all());
    }
}
