<?php

namespace Tests\Feature;

use App\Models\AwwalPlusSyncRun;
use App\Models\BankQuestion;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Support\AwwalPlus\AwwalPlusHealth;
use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use App\Support\AwwalPlus\AwwalPlusSyncAlerts;
use App\Support\AwwalPlus\AwwalPlusSyncLog;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsAwwalPlusQuestionSyncFixtures;
use Tests\TestCase;

final class AwwalPlusSyncOpsTest extends TestCase
{
    use BuildsAwwalPlusQuestionSyncFixtures {
        refreshDatabase as private refreshQuestionFixture;
    }

    public function refreshDatabase(): void
    {
        $this->refreshQuestionFixture();
        (require database_path('migrations/2026_11_30_210000_add_grade_level_to_skills.php'))->up();
        (require database_path('migrations/2026_12_10_200000_create_awwal_plus_sync_runs.php'))->up();

        config(['awwal_plus.skill_usage_tables' => ['questions', 'student_training_details']]);
        $schema = $this->plus()->getSchemaBuilder();
        foreach (array_unique([...AwwalPlusSubjectSync::SUBJECT_USAGE_TABLES, 'student_training_details']) as $table) {
            if (! $schema->hasTable($table)) {
                $schema->create($table, fn (Blueprint $table) => $table->id());
            }
        }
    }

    public function test_button_records_each_stage_with_its_full_counts(): void
    {
        $subjectId = $this->plusSubject();
        $this->plus()->table('skills')->insert(['name' => 'Plus skill', 'subject_id' => $subjectId, 'term' => 'first']);
        $this->question($subjectId);
        Subject::factory()->create(['name' => 'Local subject', 'school_id' => null]);
        Cache::forever(AwwalPlusQuestionSync::IMPORTED_AT_KEY, now()->toDateTimeString());

        $counts = $this->pull('button');
        $runs = AwwalPlusSyncRun::orderBy('id')->get()->keyBy('entity');

        $this->assertSame(['subjects', 'skills', 'questions'], $runs->keys()->all());
        $this->assertSame(['button', 'button', 'button'], $runs->pluck('trigger')->all());
        $this->assertSame(['ok', 'ok', 'ok'], $runs->pluck('status')->all());
        $this->assertSame([1, 1, 1], $runs->pluck('pulled')->all());
        $this->assertSame([1, 0, 0], $runs->pluck('pushed')->all());
        $this->assertSame($counts['skills'], $runs['skills']->counts);
        $this->assertEquals($counts['questions'], $runs['questions']->counts);
        $this->assertSame(['added' => 1, 'updated' => 0, 'deleted' => 0, 'pushed' => 1], $runs['subjects']->counts);
        $this->assertNotNull($runs['subjects']->finished_at);
        $this->assertGreaterThanOrEqual(0, $runs['subjects']->seconds);
    }

    public function test_unimported_questions_do_not_produce_a_run(): void
    {
        $this->pull();

        $this->assertSame(['subjects', 'skills'], AwwalPlusSyncRun::orderBy('id')->pluck('entity')->all());
    }

    public function test_failed_stage_records_the_error_and_rethrows_before_the_next_stage(): void
    {
        Cache::forever(AwwalPlusQuestionSync::IMPORTED_AT_KEY, now()->toDateTimeString());
        $this->plus()->getSchemaBuilder()->drop('skill_weeks');

        try {
            $this->pull();
            $this->fail('The skills stage should rethrow the query exception.');
        } catch (QueryException $exception) {
            $runs = AwwalPlusSyncRun::orderBy('id')->get();
            $this->assertSame(['subjects', 'skills'], $runs->pluck('entity')->all());
            $this->assertSame(['ok', 'failed'], $runs->pluck('status')->all());
            $this->assertSame(AwwalPlusSubjectSync::shortError($exception), $runs[1]->error);
            $this->assertStringContainsString('skill_weeks', $runs[1]->error);
        }
    }

    public function test_busy_lock_does_not_record_runs(): void
    {
        $lock = Cache::lock('awwal-plus-sync', 300);
        $this->assertTrue($lock->get());
        try {
            $this->assertSame(['busy' => true], $this->pull());
            $this->assertDatabaseEmpty('awwal_plus_sync_runs');
        } finally {
            $lock->release();
        }
    }

    public function test_question_conflict_records_the_losing_edit(): void
    {
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id, ['updated_at' => '2026-12-09 09:00:00']);
        $this->import();
        Cache::forever(AwwalPlusQuestionSync::IMPORTED_AT_KEY, now()->toDateTimeString());
        $copy = BankQuestion::sole();
        DB::table('bank_questions')->where('id', $copy->id)->update([
            'body_ar' => 'Local edit', 'sync_status' => 'failed', 'updated_at' => '2026-12-09 12:59:00',
        ]);
        $this->plus()->table('questions')->where('id', $id)->update([
            'question_text' => '["Plus edit"]', 'updated_at' => '2026-12-09 10:00:00',
        ]);

        $this->pull();

        $run = AwwalPlusSyncRun::where('entity', 'questions')->sole();
        $this->assertSame(1, $run->conflicts);
        $this->assertCount(1, $run->details['conflicts']);
        $entry = $run->details['conflicts'][0];
        $this->assertSame($id, $entry['plus_id']);
        $this->assertSame($copy->id, $entry['copy_id']);
        $this->assertSame('plus', $entry['winner']);
        $this->assertSame('Local edit', $entry['losing_values']['body_ar']);
    }

    public function test_skill_retries_only_count_differing_values_as_conflicts(): void
    {
        $subject = $this->readySubject();
        $this->plus()->table('skills')->insert([
            ['id' => 1, 'name' => 'Changing skill', 'subject_id' => $subject->external_id, 'term' => 'first'],
            ['id' => 2, 'name' => 'Matching skill', 'subject_id' => $subject->external_id, 'term' => 'first'],
        ]);
        $this->pull();
        Skill::query()->update(['sync_status' => 'failed']);
        $edited = Skill::where('external_id', 1)->sole();
        Skill::whereKey($edited->id)->update(['name' => 'Local skill edit']);

        $this->pull();

        $run = AwwalPlusSyncRun::where('entity', 'skills')->latest('id')->firstOrFail();
        $this->assertSame(2, $run->pushed);
        $this->assertSame(1, $run->conflicts);
        $this->assertSame([[
            'plus_id' => 1, 'skill_id' => $edited->id, 'winner' => 'local',
            'losing_values' => [
                'id' => 1, 'name' => 'Changing skill', 'subject_id' => $subject->external_id,
                'term' => 'first', 'weeks' => [], 'grades' => [],
            ],
        ]], $run->details['conflicts']);
    }

    public function test_run_prunes_rows_older_than_thirty_days(): void
    {
        $old = $this->seedRun(startedAt: now()->subDays(31)->toDateTimeString());
        $recent = $this->seedRun(startedAt: now()->subDays(29)->toDateTimeString());

        $this->pull();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }

    public function test_run_log_caps_conflict_details_and_preserves_the_total(): void
    {
        (new AwwalPlusSyncLog)->run('questions', 'command', function () {
            for ($id = 1; $id <= 51; $id++) {
                AwwalPlusSyncLog::conflict('questions', ['plus_id' => $id]);
            }

            return ['conflicts' => 51];
        });

        $run = AwwalPlusSyncRun::sole();
        $this->assertSame(51, $run->conflicts);
        $this->assertCount(50, $run->details['conflicts']);
    }

    public function test_run_log_insert_failures_are_reported_without_interrupting_the_pull(): void
    {
        Exceptions::fake();
        Schema::table('awwal_plus_sync_runs', fn (Blueprint $table) => $table->dropColumn('trigger'));
        $this->plusSubject();

        $counts = $this->pull();

        $this->assertSame(1, $counts['added']);
        $this->assertArrayHasKey('skills', $counts);
        $this->assertDatabaseEmpty('awwal_plus_sync_runs');
        Exceptions::assertReported(QueryException::class);
    }

    public function test_health_probes_a_full_fixture_and_caches_the_result(): void
    {
        $this->seedRun();
        $health = app(AwwalPlusHealth::class);

        $result = $health->check();
        $items = array_column($result['items'], null, 'key');

        $this->assertSame('warning', $result['status']);
        $this->assertSame('ok', $items['connection']['level']);
        $this->assertSame('ok', $items['grants']['level']);
        $this->assertSame('ok', $items['subject_usage']['level']);
        $this->assertSame('ok', $items['last_runs']['level']);
        $this->assertSame('warning', $items['import']['level']);
        $this->assertSame('warning', $items['images_path']['level']);
        $this->assertSame(0, $this->plus()->transactionLevel());
        $this->assertSame($result, $health->cached());
    }

    public function test_health_reports_missing_required_usage_grants(): void
    {
        $this->seedRun();
        $this->plus()->getSchemaBuilder()->drop('exam_questions');

        $result = app(AwwalPlusHealth::class)->check();
        $items = array_column($result['items'], null, 'key');

        $this->assertSame('error', $result['status']);
        $this->assertSame('error', $items['grants']['level']);
        $this->assertSame(['exam_questions: SELECT'], $items['grants']['detail']);
    }

    public function test_health_treats_missing_subject_usage_as_a_warning(): void
    {
        $this->seedRun();
        $this->plus()->getSchemaBuilder()->drop('qiyas_exam_subjects');

        $result = app(AwwalPlusHealth::class)->check();
        $items = array_column($result['items'], null, 'key');

        $this->assertSame('warning', $result['status']);
        $this->assertSame('ok', $items['grants']['level']);
        $this->assertSame('warning', $items['subject_usage']['level']);
        $this->assertSame(['qiyas_exam_subjects'], $items['subject_usage']['detail']);
    }

    public function test_health_handles_an_unreachable_plus_connection_and_skips_its_table_probes(): void
    {
        $this->breakPlusConnection();

        $result = app(AwwalPlusHealth::class)->check();
        $items = array_column($result['items'], null, 'key');

        $this->assertSame('error', $result['status']);
        $this->assertSame('error', $items['connection']['level']);
        $this->assertArrayNotHasKey('grants', $items);
        $this->assertArrayNotHasKey('subject_usage', $items);
    }

    public function test_alerts_skip_the_local_database_with_the_flag_off_and_handle_a_pending_migration(): void
    {
        Schema::drop('awwal_plus_sync_runs');
        config(['awwal_plus.sync' => false]);
        $alerts = app(AwwalPlusSyncAlerts::class);
        $local = DB::connection();
        $local->enableQueryLog();

        $this->assertSame([], $alerts->current());
        $this->assertSame([], $local->getQueryLog());

        config(['awwal_plus.sync' => true]);
        $this->assertSame([], $alerts->current());
    }

    public function test_a_latest_failed_run_alert_clears_after_a_successful_run(): void
    {
        $this->freezeTime();
        $this->seedRun();
        $failed = $this->seedRun('failed');
        $alerts = app(AwwalPlusSyncAlerts::class);

        $this->assertSame([['key' => 'run_failed', 'params' => [
            'entity' => 'subjects', 'time' => $failed->started_at->toDateTimeString(), 'error' => 'Test failure',
        ]]], $alerts->current());

        $this->seedRun();
        $this->assertSame([], $alerts->current());
    }

    public function test_alerts_read_cached_connection_errors_without_resolving_the_plus_connection(): void
    {
        $this->seedRun();
        $this->breakPlusConnection();
        app(AwwalPlusHealth::class)->check();
        DB::purge('awwal_plus');

        $this->assertSame([['key' => 'plus_unreachable', 'params' => []]], app(AwwalPlusSyncAlerts::class)->current());
        $this->assertArrayNotHasKey('awwal_plus', DB::getConnections());
    }

    public function test_alerts_report_staleness_and_a_lost_import_marker(): void
    {
        $alerts = app(AwwalPlusSyncAlerts::class);
        $this->assertSame([['key' => 'sync_stale', 'params' => ['last_ok_at' => 'never']]], $alerts->current());

        $lastOk = $this->seedRun(startedAt: now()->subMinutes(31)->toDateTimeString());
        DB::table('awwal_plus_questions')->insert(['plus_id' => 1, 'status' => 'linked']);
        app(AwwalPlusHealth::class)->check();

        $this->assertSame([
            ['key' => 'import_marker_lost', 'params' => []],
            ['key' => 'sync_stale', 'params' => ['last_ok_at' => $lastOk->started_at->toDateTimeString()]],
        ], $alerts->current());
    }

    public function test_health_command_exit_codes(): void
    {
        $this->artisan('awwal-plus:health')->expectsOutputToContain('ERROR last_runs')->assertFailed();
        $this->seedRun();
        $this->artisan('awwal-plus:health')->expectsOutputToContain('WARNING import')->assertSuccessful();
        $this->breakPlusConnection();
        $this->artisan('awwal-plus:health')->expectsOutputToContain('ERROR connection')->assertFailed();

        config(['awwal_plus.sync' => false]);
        $this->artisan('awwal-plus:health')->expectsOutput(__('sprint4.subjects.plus.disabled'))->assertSuccessful();
    }

    public function test_sync_command_validates_and_records_the_trigger(): void
    {
        $this->artisan('awwal-plus:sync', ['--trigger' => 'invalid'])->assertFailed();
        $this->assertDatabaseEmpty('awwal_plus_sync_runs');

        $this->artisan('awwal-plus:sync', ['--trigger' => 'schedule'])->assertSuccessful();
        $this->assertSame(['schedule', 'schedule'], AwwalPlusSyncRun::orderBy('id')->pluck('trigger')->all());
    }

    private function pull(string $trigger = 'command'): array
    {
        return app(AwwalPlusSubjectSync::class)->pull(withSkills: true, trigger: $trigger);
    }

    private function seedRun(string $status = 'ok', ?string $startedAt = null): AwwalPlusSyncRun
    {
        return AwwalPlusSyncRun::create([
            'entity' => 'subjects', 'trigger' => 'command', 'status' => $status,
            'started_at' => $startedAt ?? now(), 'error' => $status === 'failed' ? 'Test failure' : null,
        ]);
    }

    private function breakPlusConnection(): void
    {
        DB::purge('awwal_plus');
        config(['database.connections.awwal_plus.database' => '/tmp/claude-1000/cx/missing-plus/plus.sqlite']);
    }
}
