<?php

namespace Tests\Feature;

use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Modules\QuestionBankCore\Models\SkillImportBatch;
use App\Support\AwwalPlus\AwwalPlusSkillSync;
use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class AwwalPlusSkillSyncTest extends TestCase
{
    private const ROUTE = 'admin.qb.skills.';

    public function refreshDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config([
            'awwal_plus.sync' => true,
            'academic_calendar.fixed_terms_weeks' => true,
            'awwal_plus.skill_usage_tables' => ['questions', 'student_training_details'],
            'database.connections.awwal_plus' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);

        $paths = [];
        foreach (['0001_01_01_000000_*', '2025_11_30_*', '2026_04_21_*', '2026_04_26_*', '2026_04_27_*',
            '2026_04_28_10000[123]_*', '2026_04_28_11000*', '2026_05_17_100001_*', '2026_05_17_100002_*',
            '2026_05_18_12006[123]_*', '2026_05_25_120000_su_*', '2026_05_25_120001_qb_*',
            '2026_06_12_210001_*', '2026_06_14_300000_*', '2026_06_15_500003_qbcore_*', '2026_06_16_500001_qbcore_*',
            '2026_07_09_030000_*', '2026_07_11_*', '2026_07_25_000100_*', '2026_08_05_120000_*',
            '2026_11_30_210000_*', '2026_12_09_[123]00000_*'] as $pattern) {
            $paths = array_merge($paths, glob(database_path('migrations/'.$pattern.'.php')));
        }
        sort($paths);
        foreach ($paths as $path) {
            $migration = require $path;
            if ($migration->shouldRun()) {
                try {
                    $migration->up();
                } catch (QueryException $exception) {
                    if (! str_contains($exception->getMessage(), 'MODIFY COLUMN type')) {
                        throw $exception;
                    }
                }
            }
        }

        $schema = $this->plus()->getSchemaBuilder();
        $schema->create('subjects', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type')->nullable();
            $table->timestamps();
        });
        $schema->create('grades', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('school_type_id');
        });
        $schema->create('classrooms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('Grade_id');
            $table->string('Name_Class');
        });
        $schema->create('classroom_subject', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('classroom_id');
            $table->unsignedBigInteger('subject_id');
            $table->timestamps();
        });
        $schema->create('skills', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->enum('term', ['first', 'second', 'third']);
            $table->timestamps();
        });
        $schema->create('skill_weeks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('skill_id');
            $table->integer('week');
            $table->timestamps();
        });
        $schema->create('skill_classroom', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('skill_id');
            $table->unsignedBigInteger('classroom_id');
            $table->timestamps();
        });
        foreach (config('awwal_plus.skill_usage_tables') as $tableName) {
            $schema->create($tableName, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('skill_id')->nullable();
            });
        }

        $this->plus()->table('grades')->insert([
            ['id' => 1, 'school_type_id' => 1],
            ['id' => 2, 'school_type_id' => 2],
        ]);
        $this->plus()->table('classrooms')->insert([
            ['id' => 11, 'Grade_id' => 1, 'Name_Class' => 'الصف الأول'],
            ['id' => 12, 'Grade_id' => 2, 'Name_Class' => 'الصف الأول'],
            ['id' => 13, 'Grade_id' => 1, 'Name_Class' => 'الصف الأول'],
            ['id' => 14, 'Grade_id' => 1, 'Name_Class' => 'غير محدد'],
        ]);
    }

    public function test_pull_imports_regular_skills_and_counts_data_issues(): void
    {
        $subjectId = $this->plusSubject();
        $specialId = $this->plusSubject('qiyas');
        $id = $this->plusSkill($subjectId, [9, 2, 2, 20], [12, 11, 13, 14, 888], 'third');
        $missingSubject = $this->plusSkill(999);
        $noSubject = $this->plusSkill(null);
        $special = $this->plusSkill($specialId);
        $this->plus()->table('skill_weeks')->insert(['skill_id' => 999, 'week' => 1]);
        $this->plus()->table('skill_classroom')->insert(['skill_id' => 999, 'classroom_id' => 11]);
        $this->plus()->table('questions')->insert([['skill_id' => 999], ['skill_id' => null], ['skill_id' => $special]]);

        $this->assertSame([
            'added' => 3, 'updated' => 0, 'deleted' => 0, 'pushed' => 0, 'conflicts' => 0,
            'issues' => [
                'plus_skills_missing_subject' => 1, 'week_rows_missing_skill' => 1,
                'classroom_rows_missing_skill' => 1, 'questions_missing_skill' => 1, 'weeks_out_of_range' => 1,
            ],
        ], $this->pull());

        $skill = Skill::where('external_id', $id)->firstOrFail();
        $this->assertNull($skill->school_id);
        $this->assertSame(Subject::where('external_id', $subjectId)->sole()->id, $skill->subject_id);
        $this->assertSame(['awwal_plus', 'linked', 'active', 'normal'], [$skill->external_platform, $skill->sync_status, $skill->status, $skill->skill_type]);
        $this->assertSame([3, 2, 1], [$skill->term_number, $skill->week_number, $skill->grade_level]);
        $this->assertSame([2, 9], $skill->weekNumbers());
        $this->assertSame([1, 7], $skill->gradeLevels());
        $this->assertDatabaseHas('skills', ['external_id' => $missingSubject, 'subject_id' => null]);
        $this->assertDatabaseHas('skills', ['external_id' => $noSubject, 'subject_id' => null]);
        $this->assertDatabaseMissing('skills', ['external_id' => $special]);
    }

    public function test_pull_compares_renames_and_pivots_without_plus_timestamp_changes(): void
    {
        $id = $this->plusSkill($this->plusSubject(), [2, 3], [11]);
        $this->pull();
        $skill = Skill::sole();
        $this->plus()->table('skills')->where('id', $id)->update(['name' => 'مهارة معدّلة']);
        $this->plus()->table('skill_weeks')->where('skill_id', $id)->where('week', 3)->update(['week' => 5]);

        $this->assertSame(1, $this->pull()['updated']);
        $this->assertSame('مهارة معدّلة', $skill->refresh()->name);
        $this->assertSame([2, 5], $skill->weekNumbers());

        $this->travel(1)->minutes();
        $updatedAt = $skill->updated_at;
        $this->plus()->table('skill_weeks')->where('skill_id', $id)->where('week', 5)->update(['week' => 9]);
        $this->assertSame(1, $this->pull()['updated']);
        $this->assertSame([2, 9], $skill->refresh()->weekNumbers());
        $this->assertTrue($skill->updated_at->greaterThan($updatedAt));
        $this->assertSame(0, $this->pull()['updated']);
    }

    public function test_pull_archives_deleted_and_special_skills_without_resurrecting_them(): void
    {
        $subjectId = $this->plusSubject();
        $deleted = $this->plusSkill($subjectId);
        $special = $this->plusSkill($subjectId);
        $this->pull();
        $this->plus()->table('skills')->where('id', $deleted)->delete();
        $this->plus()->table('skills')->where('id', $special)->update(['subject_id' => $this->plusSubject('qq')]);

        $this->assertSame(2, $this->pull()['deleted']);
        $this->assertSame(2, Skill::onlyTrashed()->count());

        $this->plus()->table('skills')->insert(['id' => $deleted, 'name' => 'اسم جديد', 'subject_id' => $subjectId, 'term' => 'first']);
        $this->assertSame(0, $this->pull()['added']);
        $this->assertSame(0, Skill::count());
        $this->assertSame('مهارة', Skill::onlyTrashed()->where('external_id', $deleted)->sole()->name);
    }

    public function test_pull_creates_a_separate_link_for_a_plus_skill_with_the_same_name(): void
    {
        $subject = $this->readySubject();
        $local = Skill::create(['name' => 'مهارة', 'subject_id' => $subject->id, 'term_number' => 1]);
        $remote = $this->plusSkill($subject->external_id);

        $counts = $this->pull();
        $this->assertSame([1, 1], [$counts['added'], $counts['pushed']]);
        $this->assertDatabaseCount('skills', 2);
        $this->assertNotSame($remote, $local->refresh()->external_id);
        $this->assertDatabaseHas('skills', ['external_id' => $remote, 'name' => 'مهارة']);
    }

    public function test_create_pushes_the_skill_weeks_and_all_classrooms_for_the_selected_grades(): void
    {
        $subject = $this->readySubject();
        $this->travelTo(now('Africa/Cairo')->setDate(2026, 12, 9)->setTime(12, 0));
        $this->asSuperAdmin()->post(route(self::ROUTE.'store'), $this->payload($subject))
            ->assertRedirect(route(self::ROUTE.'index'))->assertSessionMissing('warning');

        $skill = Skill::sole();
        $this->assertSame('linked', $skill->sync_status);
        $this->assertDatabaseHas('skills', [
            'id' => $skill->external_id, 'subject_id' => $subject->external_id, 'name' => $skill->name, 'term' => 'second',
            'created_at' => '2026-12-09 10:00:00', 'updated_at' => '2026-12-09 10:00:00',
        ], 'awwal_plus');
        $this->assertSame([2, 8], $this->plus()->table('skill_weeks')->orderBy('week')->pluck('week')->all());
        $this->assertSame([11, 12, 13], $this->plus()->table('skill_classroom')->orderBy('classroom_id')->pluck('classroom_id')->all());
    }

    public function test_edit_keeps_plus_pivot_ids_and_removes_only_the_deselected_grade(): void
    {
        $subject = $this->readySubject();
        $id = $this->plusSkill($subject->external_id, [2, 8, 20], [11, 12, 13, 14, 888], 'second');
        $this->pull();
        $skill = Skill::sole();
        $classrooms = $this->plus()->table('skill_classroom')->orderBy('id')->pluck('id', 'classroom_id')->all();
        $weeks = $this->plus()->table('skill_weeks')->orderBy('id')->pluck('id', 'week')->all();

        $this->asSuperAdmin()->put(route(self::ROUTE.'update', $skill->id), $this->payload($subject, ['name' => 'اسم جديد']))
            ->assertSessionMissing('warning');
        $this->assertDatabaseHas('skills', ['id' => $id, 'name' => 'اسم جديد'], 'awwal_plus');
        $this->assertSame($classrooms, $this->plus()->table('skill_classroom')->orderBy('id')->pluck('id', 'classroom_id')->all());
        $this->assertSame($weeks, $this->plus()->table('skill_weeks')->orderBy('id')->pluck('id', 'week')->all());

        $this->put(route(self::ROUTE.'update', $skill->id), $this->payload($subject, ['grade_levels' => [1], 'weeks' => [8, 19]]))
            ->assertSessionMissing('warning');
        unset($classrooms[12]);
        $this->assertSame($classrooms, $this->plus()->table('skill_classroom')->orderBy('id')->pluck('id', 'classroom_id')->all());
        $this->assertSame([8, 19, 20], $this->plus()->table('skill_weeks')->orderBy('week')->pluck('week')->all());
        $this->assertDatabaseHas('skill_weeks', ['id' => $weeks[8], 'week' => 8], 'awwal_plus');
    }

    public function test_edit_keeps_partial_classroom_links_and_adds_all_classrooms_for_a_new_grade(): void
    {
        $subject = $this->readySubject();
        $this->plus()->table('classrooms')->insert(['id' => 15, 'Grade_id' => 2, 'Name_Class' => 'الصف الأول']);
        $id = $this->plusSkill($subject->external_id, [2, 8], [11], 'second');
        $this->pull();
        $skill = Skill::sole();
        $classroomRows = $this->plus()->table('skill_classroom')->where('skill_id', $id)->orderBy('classroom_id');
        $classrooms = $classroomRows->pluck('id', 'classroom_id')->all();

        $renamed = $this->payload($subject, ['name' => 'اسم جديد', 'grade_levels' => [1]]);
        $this->asSuperAdmin()->put(route(self::ROUTE.'update', $skill->id), $renamed)
            ->assertSessionMissing('warning');
        $this->assertDatabaseHas('skills', ['id' => $id, 'name' => 'اسم جديد'], 'awwal_plus');
        $this->assertSame($classrooms, $classroomRows->pluck('id', 'classroom_id')->all());

        $this->put(route(self::ROUTE.'update', $skill->id), array_replace($renamed, ['grade_levels' => [1, 7]]))
            ->assertSessionMissing('warning');
        $updatedClassrooms = $classroomRows->pluck('id', 'classroom_id')->all();
        $this->assertSame([11, 12, 15], array_keys($updatedClassrooms));
        $this->assertSame($classrooms[11], $updatedClassrooms[11]);
    }

    public function test_failed_create_is_retried_after_subject_linking_without_changing_the_edit_timestamp(): void
    {
        $subject = Subject::factory()->create(['school_id' => null, 'grade_levels' => [1, 7]]);
        $this->asSuperAdmin()->post(route(self::ROUTE.'store'), $this->payload($subject))
            ->assertSessionHas('success')->assertSessionHas('warning');
        $skill = Skill::sole();
        $this->assertSame('failed', $skill->sync_status);
        $this->assertSame('المادة غير مربوطة بالأول بلس', $skill->sync_error);
        $this->assertNull($skill->external_id);
        $this->assertDatabaseEmpty('skills', 'awwal_plus');
        $this->get(route(self::ROUTE.'index'))->assertOk()
            ->assertSeeText('فشل الإرسال')->assertSee('title="المادة غير مربوطة بالأول بلس"', false);

        $this->travel(1)->minutes();
        $this->assertSame(1, $this->pull()['pushed']);
        $updatedAt = $skill->updated_at;
        $this->assertSame('linked', $skill->refresh()->sync_status);
        $this->assertNull($skill->sync_error);
        $this->assertTrue($skill->updated_at->equalTo($updatedAt));
        $this->assertTrue($skill->last_synced_at->greaterThan($updatedAt));
        $this->assertDatabaseHas('skills', ['id' => $skill->external_id, 'subject_id' => $subject->refresh()->external_id], 'awwal_plus');
    }

    public function test_push_reports_a_missing_plus_row_and_a_missing_term(): void
    {
        app()->setLocale('ar');
        $subject = $this->readySubject();
        $skill = Skill::create(['name' => 'مهارة', 'subject_id' => $subject->id]);
        $sync = app(AwwalPlusSkillSync::class);
        $this->assertFalse($sync->push($skill));
        $this->assertSame('الفصل الدراسي مطلوب للإرسال إلى الأول بلس', $skill->sync_error);

        $skill->update(['term_number' => 1, 'external_platform' => 'awwal_plus', 'external_id' => 999]);
        $this->assertFalse($sync->push($skill));
        $this->assertSame('المهارة المرتبطة (999) غير موجودة في الأول بلس.', $skill->sync_error);
        $this->assertSame(999, $skill->external_id);
        $this->assertDatabaseEmpty('skills', 'awwal_plus');
    }

    public function test_failed_local_edit_wins_and_logs_the_plus_values(): void
    {
        $subject = $this->readySubject();
        $id = $this->plusSkill($subject->external_id, [2], [11, 13]);
        $this->pull();
        $skill = Skill::sole();
        $this->plus()->getSchemaBuilder()->rename('skill_classroom', 'unavailable_classrooms');
        $this->asSuperAdmin()->put(route(self::ROUTE.'update', $skill->id), $this->payload($subject, ['name' => 'التعديل المحلي']))
            ->assertSessionHas('warning');
        $this->assertSame('failed', $skill->refresh()->sync_status);
        $this->assertDatabaseHas('skills', ['id' => $id, 'name' => 'مهارة', 'term' => 'first'], 'awwal_plus');
        $this->plus()->getSchemaBuilder()->rename('unavailable_classrooms', 'skill_classroom');
        $this->plus()->table('skills')->where('id', $id)->update(['name' => 'تعديل بلس']);

        Log::shouldReceive('info')->once()->with('Awwal Plus skill values before retrying a local edit', [
            'id' => $id, 'name' => 'تعديل بلس', 'subject_id' => $subject->external_id,
            'term' => 'first', 'weeks' => [2], 'grades' => [1],
        ]);
        $this->assertSame(1, $this->pull()['pushed']);
        $this->assertSame('التعديل المحلي', $skill->refresh()->name);
        $this->assertSame('linked', $skill->sync_status);
        $this->assertDatabaseHas('skills', ['id' => $id, 'name' => 'التعديل المحلي', 'term' => 'second'], 'awwal_plus');
        $this->assertDatabaseHas('skill_weeks', ['skill_id' => $id, 'week' => 8], 'awwal_plus');
        $this->assertDatabaseHas('skill_classroom', ['skill_id' => $id, 'classroom_id' => 12], 'awwal_plus');
    }

    public function test_delete_keeps_used_skills_and_displays_every_usage_count(): void
    {
        $id = $this->plusSkill($this->plusSubject(), [2], [11]);
        $this->pull();
        $skill = Skill::sole();
        $this->plus()->table('questions')->insert([['skill_id' => $id], ['skill_id' => $id]]);
        $this->plus()->table('student_training_details')->insert(['skill_id' => $id]);

        $this->asSuperAdmin()->delete(route(self::ROUTE.'destroy', $skill->id))
            ->assertSessionHas('warning', 'بقيت المهارة في الأول بلس لأنها مستخدمة هناك: questions (2)، student_training_details (1)');
        $this->assertSoftDeleted($skill);
        $this->assertSame('kept_in_plus', $skill->refresh()->sync_status);
        $this->assertDatabaseHas('skills', ['id' => $id], 'awwal_plus');
        $this->assertDatabaseHas('skill_weeks', ['skill_id' => $id], 'awwal_plus');
        $this->assertDatabaseHas('skill_classroom', ['skill_id' => $id], 'awwal_plus');
        $this->get(route(self::ROUTE.'index', ['plus_deletions' => 1]))->assertOk()
            ->assertSeeText('محفوظة في الأول بلس')->assertSeeText('student_training_details (1)');
    }

    public function test_delete_removes_an_unused_skill_and_its_pivots(): void
    {
        $id = $this->plusSkill($this->plusSubject(), [2], [11, 14]);
        $this->pull();
        $skill = Skill::sole();

        $this->asSuperAdmin()->delete(route(self::ROUTE.'destroy', $skill->id))->assertSessionMissing('warning');
        $this->assertSoftDeleted($skill);
        $this->assertDatabaseMissing('skills', ['id' => $id], 'awwal_plus');
        $this->assertDatabaseMissing('skill_weeks', ['skill_id' => $id], 'awwal_plus');
        $this->assertDatabaseMissing('skill_classroom', ['skill_id' => $id], 'awwal_plus');
    }

    public function test_delete_requires_every_usage_table_and_retries_on_the_next_pull(): void
    {
        $id = $this->plusSkill($this->plusSubject(), [2], [11]);
        $this->pull();
        $skill = Skill::sole();
        $schema = $this->plus()->getSchemaBuilder();
        $schema->rename('student_training_details', 'unavailable_usage');

        $this->asSuperAdmin()->delete(route(self::ROUTE.'destroy', $skill->id))->assertSessionHas('warning');
        $this->assertSoftDeleted($skill);
        $this->assertSame('pending_delete', $skill->refresh()->sync_status);
        $this->assertStringContainsString('student_training_details', $skill->sync_error);
        $this->assertDatabaseHas('skills', ['id' => $id], 'awwal_plus');
        $this->assertDatabaseHas('skill_weeks', ['skill_id' => $id], 'awwal_plus');
        $this->assertDatabaseHas('skill_classroom', ['skill_id' => $id], 'awwal_plus');
        $this->get(route(self::ROUTE.'index', ['plus_deletions' => 1]))->assertOk()->assertSeeText('بانتظار الحذف');

        $schema->rename('unavailable_usage', 'student_training_details');
        $this->pull();
        $this->assertNull($skill->refresh()->sync_error);
        $this->assertDatabaseMissing('skills', ['id' => $id], 'awwal_plus');
    }

    public function test_import_confirmation_sends_each_created_skill_and_warns_about_failures(): void
    {
        $subject = $this->readySubject();
        $unlinked = Subject::factory()->create(['school_id' => null, 'grade_levels' => [1]]);
        $this->asSuperAdmin();
        $import = function (Subject $ready, array $skills) {
            $batch = SkillImportBatch::create([
                'original_filename' => 'skills.xlsx', 'status' => 'previewed', 'created_by' => auth()->id(),
                'preview_data' => array_map(fn (array $skill) => ['status' => 'valid', 'payload' => [
                    'name' => $skill[0], 'subject_id' => $ready->id, 'term_number' => 1, 'week_number' => $skill[1], 'grade_level' => 1,
                ]], $skills),
            ]);

            return $this->post(route(self::ROUTE.'import.confirm', $batch->id))->assertSessionHas('success');
        };

        $import($subject, [['مهارة 1', 6], ['مهارة 1', 7], ['مهارة 2', 6]])->assertSessionMissing('warning');
        $import($unlinked, [['مهارة 3', 6]])->assertSessionHas('warning');
        $this->assertDatabaseCount('skills', 3);
        $this->assertDatabaseCount('skills', 2, 'awwal_plus');
        $this->assertDatabaseCount('skill_weeks', 3, 'awwal_plus');
        $this->assertDatabaseCount('skill_classroom', 4, 'awwal_plus');
        $this->assertDatabaseHas('skills', ['name' => 'مهارة 3', 'sync_status' => 'failed']);
    }

    public function test_sync_now_is_super_admin_only_and_shares_the_run_lock_and_summary(): void
    {
        $id = $this->plusSkill($this->plusSubject(), [20]);
        $route = route(self::ROUTE.'sync');
        $this->actingAs($this->createSchoolAdmin())->post($route)->assertForbidden();
        $this->get(route(self::ROUTE.'index'))->assertOk()->assertDontSee($route);
        $this->asSuperAdmin();

        $lock = Cache::lock('awwal-plus-sync', 300);
        $this->assertTrue($lock->get());
        try {
            $this->post($route)->assertSessionHas('warning', 'مزامنة الأول بلس قيد التشغيل بالفعل.');
            $this->post(route('admin.subjects.ready.sync'))->assertSessionHas('warning');
            $this->assertNull(Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY));
        } finally {
            $lock->release();
        }

        $this->post($route)->assertRedirect(route(self::ROUTE.'index'))->assertSessionHas('success');
        $summary = Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY);
        $this->assertSame(1, $summary['added']);
        $this->assertSame(1, $summary['skills']['added']);
        $this->assertSame(1, $summary['skills']['issues']['weeks_out_of_range']);
        $this->assertDatabaseHas('skills', ['external_id' => $id]);
        $this->get(route(self::ROUTE.'index'))->assertOk()->assertSeeText('مزامنة الآن')->assertSeeText('مربوطة')
            ->assertSeeText('آخر مزامنة: '.$summary['time'])->assertSeeText('أسابيع خارج النطاق (1)');

        $this->plusSkill($this->plusSubject());
        $this->post(route('admin.subjects.ready.sync'))->assertSessionHas('success');
        $this->assertDatabaseCount('skills', 2);
        $this->plusSkill($this->plusSubject());
        $this->artisan('awwal-plus:sync')->assertSuccessful();
        $this->assertDatabaseCount('skills', 3);

        config(['awwal_plus.sync' => false]);
        $this->post($route)->assertNotFound();
        $this->get(route(self::ROUTE.'index'))->assertOk()->assertDontSeeText('مزامنة الآن');
    }

    private function plus(): Connection
    {
        return DB::connection('awwal_plus');
    }

    private function pull(): array
    {
        return app(AwwalPlusSubjectSync::class)->pull(withSkills: true)['skills'];
    }

    private function asSuperAdmin(): static
    {
        return $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar']);
    }

    private function plusSubject(?string $type = null): int
    {
        $id = $this->plus()->table('subjects')->insertGetId(['name' => 'اللغة العربية', 'type' => $type]);
        $this->plus()->table('classroom_subject')->insert([
            ['subject_id' => $id, 'classroom_id' => 11],
            ['subject_id' => $id, 'classroom_id' => 12],
        ]);

        return $id;
    }

    private function readySubject(): Subject
    {
        $id = $this->plusSubject();
        app(AwwalPlusSubjectSync::class)->pull();

        return Subject::where('external_id', $id)->sole();
    }

    private function plusSkill(?int $subjectId, array $weeks = [], array $classrooms = [], string $term = 'first'): int
    {
        $id = $this->plus()->table('skills')->insertGetId(['name' => 'مهارة', 'subject_id' => $subjectId, 'term' => $term]);
        $this->plus()->table('skill_weeks')->insert(array_map(fn ($week) => ['skill_id' => $id, 'week' => $week], $weeks));
        $this->plus()->table('skill_classroom')->insert(array_map(fn ($classroom) => ['skill_id' => $id, 'classroom_id' => $classroom], $classrooms));

        return $id;
    }

    private function payload(Subject $subject, array $overrides = []): array
    {
        return $overrides + [
            'name' => 'مهارة', 'subject_id' => $subject->id, 'term_number' => 2,
            'weeks' => [8, 2], 'grade_levels' => [1, 7], 'status' => 'active',
        ];
    }
}
