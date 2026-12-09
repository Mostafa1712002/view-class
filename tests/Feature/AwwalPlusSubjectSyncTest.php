<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\Subject;
use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class AwwalPlusSubjectSyncTest extends TestCase
{
    public function refreshDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        config([
            'awwal_plus.sync' => true,
            'database.connections.awwal_plus' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);

        $paths = [];
        foreach (['0001_01_01_000000_*', '2025_11_30_*', '2026_04_21_*', '2026_04_26_*', '2026_04_27_*',
            '2026_04_28_100001_*', '2026_05_17_100001_*', '2026_05_17_100002_*', '2026_05_18_120061_*',
            '2026_05_25_120000_su_*', '2026_06_14_300000_*', '2026_07_09_030000_*', '2026_07_11_*',
            '2026_07_25_000100_*', '2026_12_09_200000_*', '2026_04_28_110001_*',
            '2026_05_18_120062_*', '2026_05_25_120002_qb_*', '2026_06_15_500004_qbcore_*'] as $pattern) {
            $paths = array_merge($paths, glob(database_path('migrations/'.$pattern.'.php')));
        }
        sort($paths);
        foreach ($paths as $path) {
            $migration = require $path;
            if ($migration->shouldRun()) {
                $migration->up();
            }
        }

        $schema = $this->plus()->getSchemaBuilder();
        $schema->create('subjects', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type', 50)->nullable();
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
            $table->unsignedInteger('school_type_id')->nullable();
        });
        $this->createPlusClassroomSubjectTable();
        foreach (['questions', 'skills', 'qiyas_exam_subjects', 'student_program_questions'] as $usageTable) {
            $schema->create($usageTable, function (Blueprint $table) {
                $table->id();
                $table->foreignId('subject_id')->constrained();
            });
        }

        $this->plus()->table('grades')->insert([
            ['id' => 1, 'school_type_id' => 1],
            ['id' => 2, 'school_type_id' => 2],
            ['id' => 3, 'school_type_id' => 3],
            ['id' => 4, 'school_type_id' => 1],
        ]);
        $this->plus()->table('classrooms')->insert([
            ['id' => 11, 'Grade_id' => 1, 'Name_Class' => 'الصف الأول'],
            ['id' => 12, 'Grade_id' => 2, 'Name_Class' => 'الصف الأول'],
            ['id' => 13, 'Grade_id' => 3, 'Name_Class' => 'الصف الثالث'],
            ['id' => 14, 'Grade_id' => 4, 'Name_Class' => 'الصف الأول'],
            ['id' => 15, 'Grade_id' => 3, 'Name_Class' => 'غير محدد'],
        ]);
    }

    public function test_manual_pull_creates_ready_subjects_with_derived_grades_and_skips_special_types(): void
    {
        $id = $this->plusSubject('العلوم', null, [13, 14, 12, 11, 15]);
        $this->plusSubject('الفنون', 'regular');
        foreach (['NaFiS', 'tahsili', 'qiyas', 'QL', ' qq ', 'IslamicStudies'] as $type) {
            $this->plusSubject($type, $type, [11]);
        }

        $readyUrl = route('admin.subjects.ready.index');
        $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar'])
            ->post(route('admin.subjects.ready.sync'))
            ->assertRedirect($readyUrl)
            ->assertSessionHas('success', 'تمت المزامنة: أُضيفت 2، وحُدّثت 0، وحُذفت 0، وأُرسلت 0.');

        $subject = Subject::where('external_id', $id)->firstOrFail();
        $this->assertNull($subject->school_id);
        $this->assertSame('viewclass', $subject->source);
        $this->assertTrue($subject->is_active);
        $this->assertSame('awwal_plus', $subject->external_platform);
        $this->assertSame('linked', $subject->sync_status);
        $this->assertNotNull($subject->last_synced_at);
        $this->assertSame('["1","7","12"]', $subject->getRawOriginal('grade_levels'));
        $this->assertNull(Subject::where('name', 'الفنون')->firstOrFail()->grade_levels);
        $this->assertDatabaseCount('subjects', 2);
        $this->assertSame(2, Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY)['added']);
        $this->get($readyUrl)->assertOk()
            ->assertSeeText('مزامنة الآن')
            ->assertSeeText('آخر مزامنة: '.Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY)['time'])
            ->assertSeeText('مربوطة');
    }

    public function test_pull_updates_a_linked_subject_after_a_rename_and_grade_change(): void
    {
        $id = $this->plusSubject('العلوم', 'regular', [11]);
        $this->sync()->pull();
        $subject = Subject::where('external_id', $id)->firstOrFail();

        $bankId = $this->keyedBank($subject);

        $this->plus()->table('subjects')->where('id', $id)->update(['name' => 'العلوم العامة']);
        $this->plus()->table('classroom_subject')->where('subject_id', $id)->update(['classroom_id' => 12]);

        $this->assertSame(1, $this->sync()->pull()['updated']);
        $this->assertSame('العلوم العامة', $subject->refresh()->name);
        $this->assertSame(['7'], $subject->grade_levels);
        $this->assertDatabaseHas('question_banks', ['id' => $bankId, 'name_ar' => 'العلوم العامة']);
        $this->assertSame(0, $this->sync()->pull()['updated']);
    }

    public function test_edit_writes_through_to_plus_and_the_next_manual_pull_keeps_the_changes(): void
    {
        $id = $this->plusSubject('العلوم', 'regular', [12, 13, 15]);
        $this->sync()->pull();
        $subject = Subject::where('external_id', $id)->firstOrFail();
        $bankId = $this->keyedBank($subject);
        $readyUrl = route('admin.subjects.ready.index');

        $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar'])
            ->put(route('admin.subjects.ready.update', $subject), [
                'name' => 'العلوم العامة', 'grade_levels' => ['12', '1'], 'name_en' => 'General Science',
            ])
            ->assertRedirect($readyUrl)
            ->assertSessionMissing('warning');

        $this->assertDatabaseHas('subjects', ['id' => $id, 'name' => 'العلوم العامة'], 'awwal_plus');
        $this->assertSame([11, 13, 14, 15], $this->plus()->table('classroom_subject')
            ->where('subject_id', $id)->orderBy('classroom_id')->pluck('classroom_id')->all());
        $this->assertSame('العلوم العامة', $subject->refresh()->name);
        $this->assertSame(['1', '12'], $subject->grade_levels);
        $this->assertSame('General Science', $subject->name_en);
        $this->assertDatabaseHas('question_banks', ['id' => $bankId, 'name_ar' => 'العلوم العامة']);

        $this->post(route('admin.subjects.ready.sync'))->assertRedirect($readyUrl)
            ->assertSessionHas('success', 'تمت المزامنة: أُضيفت 0، وحُدّثت 0، وحُذفت 0، وأُرسلت 0.');
        $this->assertSame('العلوم العامة', $subject->refresh()->name);
        $this->assertSame(['1', '12'], $subject->grade_levels);
    }

    public function test_an_empty_grade_selection_leaves_plus_classroom_links_intact(): void
    {
        $id = $this->plusSubject('العلوم', 'regular', [11, 15]);
        $this->sync()->pull();
        $subject = Subject::where('external_id', $id)->firstOrFail();

        $this->actingAs($this->createSuperAdmin())->put(route('admin.subjects.ready.update', $subject), [
            'name' => 'العلوم العامة', 'grade_levels' => [],
        ])->assertRedirect(route('admin.subjects.ready.index'))->assertSessionMissing('warning');

        $this->assertSame([], $subject->refresh()->grade_levels);
        $this->assertDatabaseHas('subjects', ['id' => $id, 'name' => 'العلوم العامة'], 'awwal_plus');
        $this->assertSame([11, 15], $this->plus()->table('classroom_subject')
            ->where('subject_id', $id)->orderBy('classroom_id')->pluck('classroom_id')->all());
    }

    public function test_failed_plus_edit_rolls_back_the_remote_write_and_only_saves_local_fields(): void
    {
        $id = $this->plusSubject('العلوم', 'regular', [11]);
        $this->sync()->pull();
        $subject = Subject::where('external_id', $id)->firstOrFail();
        $schema = $this->plus()->getSchemaBuilder();
        $schema->rename('classroom_subject', 'unavailable_classroom_subject');

        $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar'])
            ->put(route('admin.subjects.ready.update', $subject), [
                'name' => 'العلوم العامة', 'grade_levels' => ['7'], 'name_en' => 'General Science',
            ])
            ->assertRedirect(route('admin.subjects.ready.index'))
            ->assertSessionHas('warning', 'لم يُحفظ تغيير الاسم والصفوف لتعذّر الوصول إلى الأول بلس، وحُفظت بقية البيانات. حاول مرة أخرى لاحقًا.');

        $this->assertSame('العلوم', $subject->refresh()->name);
        $this->assertSame(['1'], $subject->grade_levels);
        $this->assertSame('General Science', $subject->name_en);
        $this->assertSame('linked', $subject->sync_status);
        $this->assertNull($subject->sync_error);
        $this->assertDatabaseHas('subjects', ['id' => $id, 'name' => 'العلوم'], 'awwal_plus');
        $this->assertDatabaseHas('unavailable_classroom_subject', ['subject_id' => $id, 'classroom_id' => 11], 'awwal_plus');
    }

    public function test_edit_pushes_an_unlinked_ready_subject_after_saving_its_changes(): void
    {
        $subject = Subject::factory()->create(['school_id' => null, 'name' => 'العلوم']);

        $this->actingAs($this->createSuperAdmin())->put(route('admin.subjects.ready.update', $subject), [
            'name' => 'العلوم العامة', 'grade_levels' => ['7'],
        ])->assertRedirect(route('admin.subjects.ready.index'))->assertSessionMissing('warning');

        $this->assertSame('linked', $subject->refresh()->sync_status);
        $this->assertDatabaseHas('subjects', ['id' => $subject->external_id, 'name' => 'العلوم العامة'], 'awwal_plus');
        $this->assertDatabaseHas('classroom_subject', ['subject_id' => $subject->external_id, 'classroom_id' => 12], 'awwal_plus');
    }

    public function test_pull_archives_deleted_and_newly_special_subjects_without_changing_school_copies(): void
    {
        $deletedId = $this->plusSubject('العلوم', 'regular', [11]);
        $specialId = $this->plusSubject('الرياضيات', 'regular');
        $this->sync()->pull();
        $subject = Subject::where('external_id', $deletedId)->firstOrFail();
        $special = Subject::where('external_id', $specialId)->firstOrFail();
        $copy = Subject::factory()->create([
            'school_id' => School::factory()->create()->id,
            'template_subject_id' => $subject->id,
            'name' => $subject->name,
            'grade_levels' => ['2'],
        ]);
        $originalCopy = $copy->refresh()->getAttributes();

        $this->plus()->table('subjects')->where('id', $deletedId)->delete();
        $this->plus()->table('subjects')->where('id', $specialId)->update(['type' => 'qiyas']);

        $this->assertSame(2, $this->sync()->pull()['deleted']);
        $this->assertSoftDeleted($subject);
        $this->assertSoftDeleted($special);
        $this->assertSame($originalCopy, $copy->refresh()->getAttributes());
    }

    public function test_pull_does_not_resurrect_a_linked_trashed_subject(): void
    {
        $id = $this->plusSubject('العلوم');
        $this->sync()->pull();
        $subject = Subject::where('external_id', $id)->firstOrFail();
        $subject->delete();
        $this->plus()->table('subjects')->where('id', $id)->update(['name' => 'العلوم العامة']);

        $this->assertSame(0, $this->sync()->pull()['added']);
        $this->assertSoftDeleted($subject);
        $this->assertSame('العلوم', $subject->refresh()->name);
        $this->assertDatabaseCount('subjects', 1);
    }

    public function test_pull_adopts_an_unlinked_ready_subject_by_normalized_name(): void
    {
        $subject = Subject::factory()->create(['school_id' => null, 'name' => 'اللُّغَـة  العَرَبِيَّة']);
        $id = $this->plusSubject('اللغة العربية', 'regular', [12]);

        $this->assertSame(['added' => 0, 'updated' => 1, 'deleted' => 0, 'pushed' => 0], $this->sync()->pull());
        $this->assertSame($id, $subject->refresh()->external_id);
        $this->assertSame('اللغة العربية', $subject->name);
        $this->assertSame(['7'], $subject->grade_levels);
        $this->assertDatabaseCount('subjects', 1);
    }

    public function test_store_pushes_the_subject_and_every_classroom_that_matches_its_grades(): void
    {
        $this->store('العلوم', ['1', '7'])->assertSessionHas('success')->assertSessionMissing('warning');
        $subject = Subject::where('name', 'العلوم')->firstOrFail();

        $this->assertSame('linked', $subject->sync_status);
        $this->assertDatabaseHas('subjects', ['id' => $subject->external_id, 'name' => 'العلوم', 'type' => null], 'awwal_plus');
        $links = $this->plus()->table('classroom_subject')->where('subject_id', $subject->external_id)
            ->orderBy('classroom_id')->get();
        $this->assertSame([11, 12, 14], $links->pluck('classroom_id')->all());
        $this->assertTrue($links->every(fn ($link) => $link->created_at !== null && $link->updated_at !== null));
    }

    public function test_store_adopts_the_exact_unlinked_regular_plus_subject_and_preserves_existing_links(): void
    {
        $this->plusSubject('العلوم', 'qq');
        $this->plusSubject('العُلُوم', 'regular');
        $this->plusSubject('العلوم', 'regular');
        $this->sync()->pull();
        $id = $this->plusSubject('العلوم', null, [12, 14]);

        $this->store('العلوم', ['1'])->assertSessionMissing('warning');

        $this->assertDatabaseHas('subjects', ['name' => 'العلوم', 'external_id' => $id, 'sync_status' => 'linked']);
        $this->assertDatabaseCount('subjects', 4, 'awwal_plus');
        $this->assertSame([11, 12, 14], $this->plus()->table('classroom_subject')
            ->where('subject_id', $id)->orderBy('classroom_id')->pluck('classroom_id')->all());
    }

    public function test_failed_push_keeps_the_local_subject_and_the_next_pull_retries_it(): void
    {
        $schema = $this->plus()->getSchemaBuilder();
        $schema->drop('classroom_subject');

        $this->store('العلوم', ['1'])->assertSessionHas('success')->assertSessionHas('warning');
        $subject = Subject::where('name', 'العلوم')->firstOrFail();
        $this->assertSame('failed', $subject->sync_status);
        $this->assertStringContainsString('classroom_subject', $subject->sync_error);
        $this->assertNull($subject->external_id);
        $this->assertDatabaseCount('subjects', 0, 'awwal_plus');
        $this->get(route('admin.subjects.ready.index'))->assertOk()
            ->assertSeeText('فشل الإرسال')->assertSeeText($subject->sync_error);

        $this->createPlusClassroomSubjectTable();

        $this->assertSame(1, $this->sync()->pull()['pushed']);
        $this->assertSame('linked', $subject->refresh()->sync_status);
        $this->assertNull($subject->sync_error);
        $this->assertDatabaseHas('subjects', ['id' => $subject->external_id, 'name' => 'العلوم'], 'awwal_plus');
    }

    public function test_delete_keeps_a_plus_subject_used_by_questions_and_shows_the_counts(): void
    {
        $id = $this->plusSubject('العلوم', 'regular', [11]);
        $this->sync()->pull();
        $subject = Subject::where('external_id', $id)->firstOrFail();
        $this->plus()->table('questions')->insert([['subject_id' => $id], ['subject_id' => $id]]);

        $this->actingAs($this->createSuperAdmin())->delete(route('admin.subjects.ready.destroy', $subject))
            ->assertRedirect(route('admin.subjects.ready.index'))
            ->assertSessionHas('warning', 'بقيت المادة في الأول بلس لأنها مستخدمة هناك: questions (2)');

        $this->assertSoftDeleted($subject);
        $this->assertSame('kept_in_plus', $subject->refresh()->sync_status);
        $this->assertDatabaseHas('subjects', ['id' => $id], 'awwal_plus');
        $this->assertDatabaseHas('classroom_subject', ['subject_id' => $id], 'awwal_plus');
    }

    public function test_delete_keeps_a_plus_subject_used_only_by_teacher_assignments(): void
    {
        $this->plus()->getSchemaBuilder()->create('teacher_section_subject', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_id');
        });
        $id = $this->plusSubject('العلوم', 'regular', [11]);
        $this->sync()->pull();
        $subject = Subject::where('external_id', $id)->firstOrFail();
        $this->plus()->table('teacher_section_subject')->insert(['subject_id' => $id]);

        $this->actingAs($this->createSuperAdmin())->delete(route('admin.subjects.ready.destroy', $subject))
            ->assertRedirect(route('admin.subjects.ready.index'))
            ->assertSessionHas('warning', 'بقيت المادة في الأول بلس لأنها مستخدمة هناك: teacher_section_subject (1)');

        $this->assertSame('kept_in_plus', $subject->refresh()->sync_status);
        $this->assertDatabaseHas('subjects', ['id' => $id], 'awwal_plus');
    }

    public function test_delete_removes_an_unused_plus_subject_and_its_links(): void
    {
        $id = $this->plusSubject('العلوم', 'regular', [11]);
        $this->sync()->pull();
        $subject = Subject::where('external_id', $id)->firstOrFail();

        $this->actingAs($this->createSuperAdmin())->delete(route('admin.subjects.ready.destroy', $subject))
            ->assertRedirect(route('admin.subjects.ready.index'))
            ->assertSessionHas('success')->assertSessionMissing('warning');

        $this->assertSoftDeleted($subject);
        $this->assertDatabaseMissing('subjects', ['id' => $id], 'awwal_plus');
        $this->assertDatabaseMissing('classroom_subject', ['subject_id' => $id], 'awwal_plus');
    }

    public function test_delete_removes_an_unused_plus_subject_when_a_usage_table_is_missing(): void
    {
        $this->plus()->getSchemaBuilder()->drop('qiyas_exam_subjects');
        $id = $this->plusSubject('العلوم', 'regular', [11]);
        $this->sync()->pull();
        $subject = Subject::where('external_id', $id)->firstOrFail();

        $this->actingAs($this->createSuperAdmin())->delete(route('admin.subjects.ready.destroy', $subject))
            ->assertRedirect(route('admin.subjects.ready.index'))
            ->assertSessionHas('success')->assertSessionMissing('warning');

        $this->assertSoftDeleted($subject);
        $this->assertDatabaseMissing('subjects', ['id' => $id], 'awwal_plus');
        $this->assertDatabaseMissing('classroom_subject', ['subject_id' => $id], 'awwal_plus');
    }

    public function test_pull_retries_a_pending_plus_delete(): void
    {
        $id = $this->plusSubject('العلوم', 'regular', [11]);
        $this->sync()->pull();
        $subject = Subject::where('external_id', $id)->firstOrFail();
        $schema = $this->plus()->getSchemaBuilder();
        $schema->rename('classroom_subject', 'unavailable_classroom_subject');

        $this->actingAs($this->createSuperAdmin())->delete(route('admin.subjects.ready.destroy', $subject))
            ->assertSessionHas('warning');
        $this->assertSame('pending_delete', $subject->refresh()->sync_status);
        $this->assertDatabaseHas('subjects', ['id' => $id], 'awwal_plus');

        $schema->rename('unavailable_classroom_subject', 'classroom_subject');
        $this->sync()->pull();
        $this->assertSoftDeleted($subject);
        $this->assertNull($subject->refresh()->sync_error);
        $this->assertDatabaseMissing('subjects', ['id' => $id], 'awwal_plus');
    }

    public function test_sync_button_requires_a_super_admin(): void
    {
        $this->actingAs($this->createSchoolAdmin())->post(route('admin.subjects.ready.sync'))->assertForbidden();
    }

    public function test_pull_returns_busy_when_another_sync_owns_the_lock(): void
    {
        $lock = Cache::lock('awwal-plus-sync', 300);
        $this->assertTrue($lock->get());

        try {
            $this->assertSame(['busy' => true], $this->sync()->pull());
            $this->assertNull(Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY));
        } finally {
            $lock->release();
        }
    }

    public function test_flag_off_keeps_the_ready_page_and_writes_local_only(): void
    {
        config(['awwal_plus.sync' => false]);
        $migration = require database_path('migrations/2026_12_09_200000_add_awwal_plus_link_to_subjects.php');
        $this->assertFalse($migration->shouldRun());
        $migration->down();

        DB::purge('awwal_plus');
        $attempts = 0;
        DB::extend('awwal_plus', function () use (&$attempts) {
            $attempts++;

            throw new RuntimeException('Plus connection opened with the sync flag off.');
        });

        $this->store('العلوم')->assertSessionHas('success')->assertSessionMissing('warning');
        $subject = Subject::where('name', 'العلوم')->firstOrFail();
        $this->get(route('admin.subjects.ready.index'))->assertOk()
            ->assertDontSee('<th scope="col">الأول بلس</th>', false)
            ->assertDontSeeText('مزامنة الآن');
        $this->delete(route('admin.subjects.ready.destroy', $subject))->assertSessionHas('success');
        $this->artisan('awwal-plus:sync')->assertSuccessful();
        $this->assertSame(0, $attempts);
    }

    private function keyedBank(Subject $subject): int
    {
        return DB::table('question_banks')->insertGetId([
            'name_ar' => $subject->name, 'subject_id' => $subject->id,
            'external_platform' => 'awwal_plus', 'external_id' => "s{$subject->external_id}-g1-t1",
        ]);
    }

    private function plus(): Connection
    {
        return DB::connection('awwal_plus');
    }

    private function sync(): AwwalPlusSubjectSync
    {
        return app(AwwalPlusSubjectSync::class);
    }

    private function createPlusClassroomSubjectTable(): void
    {
        $this->plus()->getSchemaBuilder()->create('classroom_subject', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('classroom_id')->constrained();
            $table->timestamps();
            $table->unique(['subject_id', 'classroom_id']);
        });
    }

    private function plusSubject(string $name, ?string $type = null, array $classrooms = []): int
    {
        $id = $this->plus()->table('subjects')->insertGetId(['name' => $name, 'type' => $type]);
        foreach ($classrooms as $classroomId) {
            $this->plus()->table('classroom_subject')->insert(['subject_id' => $id, 'classroom_id' => $classroomId]);
        }

        return $id;
    }

    private function store(string $name, array $grades = []): TestResponse
    {
        return $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar'])
            ->post(route('admin.subjects.ready.store'), ['name' => $name, 'grade_levels' => $grades])
            ->assertRedirect(route('admin.subjects.ready.index'));
    }
}
