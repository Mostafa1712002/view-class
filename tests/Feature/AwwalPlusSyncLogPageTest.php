<?php

namespace Tests\Feature;

use App\Models\AwwalPlusSyncRun;
use App\Models\BankQuestion;
use App\Models\School;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Support\AwwalPlus\AwwalPlusHealth;
use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsAwwalPlusQuestionSyncFixtures;
use Tests\TestCase;

final class AwwalPlusSyncLogPageTest extends TestCase
{
    use BuildsAwwalPlusQuestionSyncFixtures {
        refreshDatabase as private refreshQuestionFixture;
    }

    private const LOG = 'admin.awwal-plus.sync-log';

    private const REPORT = 'admin.question-banks.awwal-plus-sync';

    public function refreshDatabase(): void
    {
        $this->refreshQuestionFixture();
        (require database_path('migrations/2026_11_30_210000_add_grade_level_to_skills.php'))->up();
        (require database_path('migrations/2026_12_10_200000_create_awwal_plus_sync_runs.php'))->up();
        config(['awwal_plus.skill_usage_tables' => ['questions']]);
    }

    public function test_super_admin_sees_live_health_current_counts_issues_and_run_details(): void
    {
        $this->signIn();
        $this->freezeTime();
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id);
        $this->import();
        BankQuestion::query()->update(['sync_status' => 'failed']);
        DB::table('awwal_plus_questions')->where('plus_id', $id)->update([
            'status' => 'kept_in_plus',
            'issues' => '["unknown_difficulty","image_missing"]',
        ]);

        $subject->forceFill(['sync_status' => 'pending_delete'])->save();
        $subject->delete();
        Subject::factory()->create(['school_id' => School::factory(), 'sync_status' => 'failed']);
        $skill = Skill::create(['name' => 'Platform skill', 'school_id' => null, 'subject_id' => $subject->id]);
        $skill->forceFill(['sync_status' => 'kept_in_plus'])->save();
        $skill->delete();
        $error = str_repeat('Run error ', 12).'full ending';
        $this->seedRun([
            'entity' => 'skills', 'status' => 'failed', 'error' => $error, 'conflicts' => 1,
            'counts' => ['issues' => ['weeks_out_of_range' => 3]],
            'details' => ['conflicts' => [['plus_id' => 42, 'winner' => 'local', 'losing_values' => ['name' => '<old skill>']]]],
        ]);
        $this->seedRun(['started_at' => now()->subMinute()]);

        $this->get(route(self::LOG))->assertOk()
            ->assertSeeInOrder(['حالة الربط', 'الحالة الحالية', 'مشكلات بيانات الأول بلس', 'سجل التشغيل'])
            ->assertSee(now()->toDateTimeString())
            ->assertSee(now()->subMinute()->toDateTimeString())
            ->assertSee('الصلاحيات المطلوبة متاحة.')
            ->assertSee('qiyas_exam_subjects')
            ->assertSee(route('admin.subjects.ready.index'))
            ->assertSee(route('admin.qb.skills.index', ['plus_deletions' => 1]))
            ->assertSee(route(self::REPORT, ['status' => 'kept_in_plus']))
            ->assertSee(route(self::REPORT, ['issue' => 'image_missing']))
            ->assertSeeInOrder(['الصور المفقودة', 'مستوى الصعوبة غير معروف'])
            ->assertSee('أسابيع خارج النطاق')
            ->assertSee('<details>', false)
            ->assertSee('التعديل المعتمد')
            ->assertSee('<old skill>')
            ->assertSee('title="'.$error.'"', false)
            ->assertViewHas('currentCounts', fn ($counts) => $counts['subjects'] === ['pending_delete' => 1]
                && $counts['skills'] === ['kept_in_plus' => 1] && $counts['questions']['kept_in_plus'] === 1)
            ->assertViewHas('failedQuestionCopies', 1);
        $this->assertSame(now()->toDateTimeString(), Cache::get(AwwalPlusHealth::CACHE_KEY)['checked_at']);

        $this->plus()->getSchemaBuilder()->drop('exam_questions');
        $this->travel(1)->minute();
        $this->get(route(self::LOG))->assertOk()
            ->assertSee('الصلاحيات الناقصة لكل جدول')
            ->assertSee('exam_questions: SELECT');
        $this->assertSame(now()->toDateTimeString(), Cache::get(AwwalPlusHealth::CACHE_KEY)['checked_at']);

        $this->get(route(self::REPORT))->assertOk()->assertSee('فتح سجل المزامنة');
    }

    public function test_both_routes_require_super_admin_and_enabled_sync(): void
    {
        $this->actingAs($this->createSchoolAdmin());
        $this->get(route(self::LOG))->assertForbidden();
        $this->post(route(self::LOG.'.run'))->assertForbidden();

        $this->signIn();
        config(['awwal_plus.sync' => false]);
        $this->get(route(self::LOG))->assertNotFound();
        $this->post(route(self::LOG.'.run'))->assertNotFound();
    }

    public function test_filters_narrow_runs_and_are_kept_during_pagination(): void
    {
        $this->signIn();
        $filters = [
            'entity' => 'skills', 'status' => 'failed', 'trigger' => 'button',
            'date_from' => '2026-12-08', 'date_to' => '2026-12-09',
        ];
        $match = ['entity' => 'skills', 'status' => 'failed', 'trigger' => 'button', 'started_at' => '2026-12-08 00:00:00'];
        $first = $this->seedRun($match);
        foreach (range(1, 25) as $minute) {
            $newest = $this->seedRun(['started_at' => sprintf('2026-12-09 23:%02d:00', $minute)] + $match);
        }
        foreach ([
            ['entity' => 'questions'], ['status' => 'ok'], ['trigger' => 'schedule'],
            ['started_at' => '2026-12-07 23:59:59'], ['started_at' => '2026-12-10 00:00:00'],
        ] as $different) {
            $this->seedRun($different + $match);
        }

        $page = $this->get(route(self::LOG, $filters))->assertOk();
        $runs = $page->viewData('runs');
        $this->assertSame(26, $runs->total());
        $this->assertCount(25, $runs);
        $this->assertSame($newest->id, $runs->first()->id);
        $page->assertSee($runs->nextPageUrl());
        parse_str(parse_url($runs->nextPageUrl(), PHP_URL_QUERY), $query);
        $this->assertSame($filters + ['page' => '2'], $query);
        $this->get($runs->nextPageUrl())->assertOk()
            ->assertViewHas('runs', fn ($runs) => $runs->getCollection()->modelKeys() === [$first->id]);

        foreach ([
            ['entity' => 'other'], ['status' => 'warning'], ['trigger' => 'manual'],
            ['date_from' => ['2026-12-08'], 'date_to' => '2026-12-09'],
            ['date_from' => '2026-02-30'], ['date_from' => '2026-12-10', 'date_to' => '2026-12-09'],
        ] as $invalid) {
            $this->get(route(self::LOG, $invalid))->assertUnprocessable();
        }
        $this->get(route(self::LOG, ['date_from' => '2026-12-11']))->assertOk()
            ->assertSee('لا توجد عمليات مزامنة مطابقة.');
    }

    public function test_run_button_records_all_stages_and_flashes_counts(): void
    {
        $this->signIn();
        $subjectId = $this->plusSubject();
        $this->plus()->table('skills')->insert(['name' => 'Plus skill', 'subject_id' => $subjectId, 'term' => 'first']);
        $this->question($subjectId);
        Subject::factory()->create(['name' => 'Local subject', 'school_id' => null]);
        Cache::forever(AwwalPlusQuestionSync::IMPORTED_AT_KEY, now()->toDateTimeString());

        $summary = __('awwal_plus_ops.run_complete', [
            'subjects_pulled' => 1, 'subjects_pushed' => 1, 'skills_pulled' => 1,
            'skills_pushed' => 0, 'questions_pulled' => 1, 'questions_pushed' => 0,
        ], 'ar');
        $this->post(route(self::LOG.'.run'))->assertRedirect(route(self::LOG))->assertSessionHas('success', $summary);
        $runs = AwwalPlusSyncRun::orderBy('id')->get();
        $this->assertSame(['subjects', 'skills', 'questions'], $runs->pluck('entity')->all());
        $this->assertSame(['button', 'button', 'button'], $runs->pluck('trigger')->all());
        $page = $this->get(route(self::LOG))->assertOk();
        $this->assertSame(1, substr_count($page->getContent(), $summary));
    }

    public function test_held_lock_flashes_warning_without_recording_runs(): void
    {
        $this->signIn();
        $lock = Cache::lock('awwal-plus-sync', 300);
        $this->assertTrue($lock->get());
        try {
            $warning = __('sprint4.subjects.plus.busy', [], 'ar');
            $this->post(route(self::LOG.'.run'))->assertRedirect(route(self::LOG))->assertSessionHas('warning', $warning);
            $this->assertDatabaseEmpty('awwal_plus_sync_runs');
            $this->get(route(self::LOG))->assertOk()->assertSee($warning);
        } finally {
            $lock->release();
        }
    }

    public function test_throwing_stage_flashes_an_error_and_reports_it(): void
    {
        $this->signIn();
        Exceptions::fake();
        $this->plus()->getSchemaBuilder()->drop('skill_weeks');

        $message = __('awwal_plus_ops.run_failed', [], 'ar');
        $this->post(route(self::LOG.'.run'))->assertRedirect(route(self::LOG))->assertSessionHas('error', $message);
        $this->assertDatabaseHas('awwal_plus_sync_runs', ['entity' => 'skills', 'status' => 'failed', 'trigger' => 'button']);
        Exceptions::assertReported(QueryException::class);
        $page = $this->get(route(self::LOG))->assertOk();
        $this->assertSame(1, substr_count($page->getContent(), $message));
    }

    public function test_dashboard_and_sidebar_alerts_follow_the_latest_run_without_connecting_to_plus(): void
    {
        $this->freezeTime();
        $this->seedRun();
        $this->seedRun(['status' => 'failed', 'error' => 'Test failure']);
        DB::purge('awwal_plus');

        $admin = $this->createSuperAdmin();
        $this->actingAs($admin)->withSession(['locale' => 'ar']);
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('تنبيه مزامنة الأول بلس')
            ->assertSee('فشلت مزامنة المواد')
            ->assertSee('Test failure')
            ->assertSee('فتح سجل المزامنة')
            ->assertSee('class="badge badge-danger" aria-label="تنبيه مزامنة الأول بلس">1</span>', false);
        $this->assertArrayNotHasKey('awwal_plus', DB::getConnections());

        $this->actingAs($this->createSchoolAdmin());
        $this->get(route('dashboard'))->assertOk()->assertDontSee('تنبيه مزامنة الأول بلس')->assertDontSee(route(self::LOG));

        $this->seedRun();
        $this->actingAs($admin);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('تنبيه مزامنة الأول بلس')->assertSee(route(self::LOG));
    }

    public function test_flag_off_dashboard_skips_sync_runs_and_the_sidebar_item(): void
    {
        $this->signIn();
        Schema::drop('awwal_plus_sync_runs');
        config(['awwal_plus.sync' => false]);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'awwal_plus_sync_runs') || in_array('awwal_plus_sync_runs', $query->bindings, true)) {
                $queries[] = $query->sql;
            }
        });

        $this->get(route('dashboard'))->assertOk()->assertDontSee('تنبيه مزامنة الأول بلس')->assertDontSee(route(self::LOG));
        $this->assertSame([], $queries);
    }

    public function test_dashboard_explains_cached_health_alerts_and_staleness(): void
    {
        $this->signIn();
        $this->freezeTime();
        Cache::forever(AwwalPlusHealth::CACHE_KEY, ['items' => [
            ['key' => 'connection', 'level' => 'error', 'detail' => 'Connection error'],
            ['key' => 'grants', 'level' => 'error', 'detail' => ['subjects: INSERT', 'skills: DELETE']],
            ['key' => 'import', 'level' => 'error', 'detail' => 'Import marker missing'],
        ]]);
        DB::purge('awwal_plus');

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('يتعذّر الاتصال بالأول بلس.')
            ->assertSee('صلاحيات الأول بلس ناقصة في الجداول التالية: subjects, skills')
            ->assertSee('علامة استيراد الأسئلة مفقودة رغم وجود أسئلة مرتبطة.')
            ->assertSee('لم تُشغّل المزامنة بعد');

        $lastOk = $this->seedRun(['started_at' => now()->subMinutes(31)])->started_at->toDateTimeString();
        $this->get(route('dashboard'))->assertOk()->assertSee('لم تنجح المزامنة منذ '.$lastOk);
        $this->assertArrayNotHasKey('awwal_plus', DB::getConnections());
    }

    private function seedRun(array $attributes = []): AwwalPlusSyncRun
    {
        return AwwalPlusSyncRun::create($attributes + [
            'entity' => 'subjects', 'trigger' => 'command', 'status' => 'ok', 'started_at' => now(),
        ]);
    }

    private function signIn(): void
    {
        $this->actingAs($this->createSuperAdmin())->withSession(['locale' => 'ar']);
    }
}
