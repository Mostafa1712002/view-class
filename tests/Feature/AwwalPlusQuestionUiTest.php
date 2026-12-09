<?php

namespace Tests\Feature;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\BankQuestion;
use App\Models\QuestionBank;
use App\Models\School;
use App\Models\User;
use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsAwwalPlusQuestionSyncFixtures;
use Tests\TestCase;

class AwwalPlusQuestionUiTest extends TestCase
{
    use BuildsAwwalPlusQuestionSyncFixtures;

    private const BANKS = 'admin.question-banks.';
    private const LABELS = 'question_banks.awwal_plus_sync.';

    protected function setUp(): void
    {
        parent::setUp();

        (require database_path('migrations/2026_06_15_500001_qbcore_create_compounds_tables.php'))->up();
        (require database_path('migrations/2026_08_05_120100_create_question_bank_access_requests_table.php'))->up();
        (require database_path('migrations/2026_11_30_200000_add_awwal_plus_permissions.php'))->up();
    }

    public function test_keyed_questions_show_sync_badges_and_owner_forms_explain_eligibility(): void
    {
        $this->signIn();
        $keyed = $this->bank();
        $manual = $this->bank(false);
        $school = $this->bank(false, ['is_owner_bank' => false]);
        $questions = AwwalPlusQuestionSync::muted(fn () => collect([
            ['sync_status' => 'linked'],
            ['sync_status' => 'failed', 'sync_error' => 'Plus error example'],
            ['type' => 'essay'],
            ['status' => 'draft'],
            ['status' => 'archived', 'sync_status' => 'deleted_in_plus'],
            ['status' => 'archived', 'sync_status' => 'moved'],
            ['status' => 'archived', 'sync_status' => 'deleted_here'],
        ])->map(fn ($attributes) => $keyed->questions()->create($attributes + [
            'type' => 'mcq', 'status' => 'approved', 'body_ar' => 'Question',
        ])));
        $column = '<th scope="col">الأول بلس</th>';
        $response = $this->get(route(self::BANKS.'questions.index', $keyed))->assertOk()->assertSee($column, false)
            ->assertSee('title="Plus error example"', false);
        foreach (['linked', 'failed', 'unsupported_type', 'not_approved', 'deleted_in_plus', 'moved', 'deleted_here'] as $badge) {
            $response->assertSee(__(self::LABELS.'badges.'.$badge, [], 'ar'));
        }

        $this->get(route(self::BANKS.'questions.index', $manual))->assertOk()->assertDontSee($column, false);
        $this->get(route(self::BANKS.'questions.index', $school))->assertOk()->assertDontSee($column, false);
        $this->get(route(self::BANKS.'questions.create', $keyed))->assertOk()->assertSee(__(self::LABELS.'keyed_note', [], 'ar'));
        $this->get(route(self::BANKS.'questions.edit', [$keyed, $questions->first()]))->assertOk()->assertSee(__(self::LABELS.'keyed_note', [], 'ar'));
        $this->get(route(self::BANKS.'questions.create', $manual))->assertOk()->assertSee(__(self::LABELS.'unlinked_note', [], 'ar'));
        $this->get(route(self::BANKS.'questions.create', $school))->assertOk()->assertDontSee(__(self::LABELS.'unlinked_note', [], 'ar'));
    }

    public function test_failed_push_warns_without_changing_the_success_redirect(): void
    {
        $this->signIn();
        $bank = $this->bank();
        $index = route(self::BANKS.'questions.index', $bank);
        $payload = ['type' => 'true_false', 'body_ar' => 'A local question', 'correct' => 'true'];

        $this->post(route(self::BANKS.'questions.store', $bank), $payload)
            ->assertRedirect($index)->assertSessionHas('success')->assertSessionHas('warning');
        $question = $bank->questions()->sole();
        $this->assertSame('failed', $question->sync_status);
        $this->get($index)->assertOk()->assertSee($question->sync_error);

        $this->put(route(self::BANKS.'questions.update', [$bank, $question]), ['body_ar' => 'Edited locally'] + $payload)
            ->assertRedirect($index)->assertSessionHas('success')->assertSessionHas('warning');
        $this->assertSame('Edited locally', $question->fresh()->body_ar);
    }

    public function test_delete_warns_when_the_last_copy_is_kept_in_plus(): void
    {
        $this->signIn();
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id);
        $this->import();
        $copy = BankQuestion::sole();
        $this->plus()->table('answers')->insert(['question_id' => $id]);

        $this->delete(route(self::BANKS.'questions.destroy', [$copy->bank, $copy]))
            ->assertRedirect(route(self::BANKS.'questions.index', $copy->bank))
            ->assertSessionHas('success')
            ->assertSessionHas('warning', fn ($message) => str_contains($message, 'answers'));
        $this->assertSoftDeleted($copy);
        $this->assertSame('kept_in_plus', $this->link($id)->status);
    }

    public function test_keyed_bank_fields_are_disabled_and_cannot_be_changed_or_deleted(): void
    {
        $this->signIn();
        $subject = $this->readySubject();
        $bank = $this->bank(attributes: ['subject_id' => $subject->id, 'grade_level' => null, 'term_number' => 1]);
        $bank->subjects()->attach($subject);
        $other = $this->readySubject();
        $edit = $this->get(route(self::BANKS.'edit', $bank))->assertOk()->assertSee(__(self::LABELS.'bank_locked', [], 'ar'));
        foreach (['subject_id', 'grade_level', 'term_number', 'visibility'] as $field) {
            $this->assertMatchesRegularExpression('/<select name="'.$field.'"[^>]*disabled/s', $edit->getContent());
        }

        $payload = ['name_ar' => 'Renamed', 'status' => 'active'];
        $this->put(route(self::BANKS.'update', $bank), $payload + [
            'subject_id' => $other->id, 'grade_level' => 3, 'term_number' => 2,
            'visibility' => 'private', 'is_owner_bank' => false,
        ])->assertRedirect(route(self::BANKS.'index'))->assertSessionHasNoErrors();
        $this->put(route(self::BANKS.'update', $bank), $payload)->assertRedirect(route(self::BANKS.'index'))->assertSessionHasNoErrors();
        $bank->refresh();
        $this->assertSame('Renamed', $bank->name_ar);
        $this->assertEquals($subject->id, $bank->subject_id);
        $this->assertEquals($subject->id, $bank->subjects()->sole()->id);
        $this->assertNull($bank->grade_level);
        $this->assertSame(1, $bank->term_number);
        $this->assertSame('public', $bank->visibility);
        $this->assertTrue($bank->is_owner_bank);

        $this->delete(route(self::BANKS.'destroy', $bank))
            ->assertRedirect()->assertSessionHas('error', __(self::LABELS.'bank_delete_forbidden', [], 'ar'));
        $this->assertNotSoftDeleted($bank);
    }

    public function test_keyed_bank_keeps_the_legacy_semester(): void
    {
        config(['academic_calendar.fixed_terms_weeks' => false]);
        $this->signIn();
        $year = AcademicYear::factory()->create();
        $term = AcademicTerm::create(['academic_year_id' => $year->id, 'name' => 'الفصل الأول']);
        $bank = $this->bank(attributes: ['semester_id' => $term->id]);

        $edit = $this->get(route(self::BANKS.'edit', $bank))->assertOk();
        $this->assertMatchesRegularExpression('/<select name="semester_id"[^>]*disabled/s', $edit->getContent());
        $this->put(route(self::BANKS.'update', $bank), ['name_ar' => $bank->name_ar, 'status' => 'active'])
            ->assertRedirect(route(self::BANKS.'index'))->assertSessionHasNoErrors();
        $this->assertEquals($term->id, $bank->fresh()->semester_id);
    }

    public function test_review_only_accepts_keyed_destinations_and_warns_when_a_copy_fails_to_sync(): void
    {
        $super = $this->signIn();
        $keyed = $this->bank();
        $manual = $this->bank(false);
        $source = $this->bank(false, ['is_owner_bank' => false, 'visibility' => 'private', 'school_id' => School::factory()->create()->id]);
        $question = $source->questions()->create([
            'type' => 'true_false', 'body_ar' => 'Review question', 'created_by' => $super->id,
            'answer_data' => ['correct' => 'true'], 'status' => 'approved',
        ]);
        $review = route(self::BANKS.'owner-review');
        $copy = route(self::BANKS.'owner-review.copy');
        $this->get($review)->assertOk()->assertViewHas('destinations', fn ($banks) => $banks->modelKeys() === [$keyed->id]);
        $payload = ['question_ids' => [$question->id]];
        $this->post($copy, $payload + ['destination_bank_id' => $manual->id])->assertUnprocessable();
        $this->from($review)->post($copy, $payload + ['destination_bank_id' => $keyed->id])
            ->assertRedirect($review)->assertSessionHas('success')->assertSessionHas('warning');
        $this->assertSame('failed', $keyed->questions()->sole()->sync_status);
    }

    public function test_report_access_counts_filters_pagination_and_bank_links(): void
    {
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id, ['week' => 40]);
        $this->import();
        $bank = BankQuestion::sole()->bank;
        DB::table('awwal_plus_questions')->insert([
            ['plus_id' => 500, 'status' => 'excluded', 'reason' => 'passage', 'issues' => '["image_missing"]'],
            ['plus_id' => 501, 'status' => 'excluded', 'reason' => 'special_subject', 'issues' => null],
        ]);
        foreach (range(600, 649) as $plusId) {
            DB::table('awwal_plus_questions')->insert(['plus_id' => $plusId, 'status' => 'linked']);
        }

        $route = self::BANKS.'awwal-plus-sync';
        $url = route($route);
        $this->actingAs($this->createSchoolAdmin())->get($url)->assertForbidden();
        $this->post(route($route.'.run'))->assertForbidden();
        $this->get(route(self::BANKS.'index', ['tab' => 'owner']))->assertOk()->assertDontSee($url);

        $this->signIn();
        $this->get($url)->assertOk()->assertSee(route(self::BANKS.'questions.index', $bank))
            ->assertViewHas('counts', fn ($counts) => $counts['status']['linked'] === 51
                && $counts['reason']['passage'] === 1 && $counts['issue']['week_out_of_range'] === 1)
            ->assertViewHas('links', fn ($links) => $links->count() === 50 && $links->total() === 53);
        $this->get(route($route, ['page' => 2]))->assertOk()->assertViewHas('links', fn ($links) => $links->count() === 3);
        foreach ([
            [['status' => 'excluded'], [500, 501]],
            [['reason' => 'passage'], [500]],
            [['issue' => 'week_out_of_range'], [$id]],
            [['status' => 'linked', 'issue' => 'image_missing'], []],
        ] as [$filters, $expected]) {
            $this->get(route($route, $filters))->assertOk()
                ->assertViewHas('links', fn ($links) => $links->pluck('plus_id')->all() === $expected);
        }
        $this->get(route(self::BANKS.'awwal-plus-settings'))->assertOk()->assertSee($url);
        $this->get(route(self::BANKS.'index', ['tab' => 'owner']))->assertOk()->assertSee($url);
        $this->get(route(self::BANKS.'index'))->assertOk()->assertDontSee($url);
    }

    public function test_sync_button_handles_busy_and_missing_import_and_runs_the_pull_after_import(): void
    {
        $this->signIn();
        $route = self::BANKS.'awwal-plus-sync';
        $url = route($route.'.run');
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id);
        $lock = Cache::lock('awwal-plus-sync', 300);
        $this->assertTrue($lock->get());
        try {
            $this->post($url)->assertRedirect(route($route))->assertSessionHas('warning', __('sprint4.subjects.plus.busy', [], 'ar'));
        } finally {
            $lock->release();
        }
        $this->post($url)->assertRedirect(route($route))->assertSessionHas('warning', __(self::LABELS.'not_imported', [], 'ar'));
        $this->assertDatabaseCount('awwal_plus_questions', 0);

        $importTime = '2026-12-09 08:00:00';
        Cache::forever(AwwalPlusQuestionSync::IMPORTED_AT_KEY, $importTime);
        $this->post($url)->assertRedirect(route($route))->assertSessionHas('success');
        $this->assertSame('linked', $this->link($id)->status);
        $lastRun = Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY)['questions'];
        $this->assertSame(1, $lastRun['copies_added']);
        $this->get(route($route))->assertOk()->assertSee($importTime)->assertSee($lastRun['time'])
            ->assertSee(__('sprint4.questions.plus.summary', $lastRun, 'ar'));
    }

    public function test_disabling_sync_hides_the_ui_and_preserves_manual_review_destinations(): void
    {
        config(['awwal_plus.sync' => false]);
        $this->signIn();
        $keyed = $this->bank();
        $manual = $this->bank(false);
        $report = self::BANKS.'awwal-plus-sync';
        $this->get(route($report))->assertNotFound();
        $this->post(route($report.'.run'))->assertNotFound();
        $this->get(route(self::BANKS.'questions.index', $keyed))->assertOk()->assertDontSee('<th scope="col">الأول بلس</th>', false);
        $this->get(route(self::BANKS.'questions.create', $keyed))->assertOk()->assertDontSee(__(self::LABELS.'keyed_note', [], 'ar'));
        $this->get(route(self::BANKS.'questions.create', $manual))->assertOk()->assertDontSee(__(self::LABELS.'unlinked_note', [], 'ar'));
        $this->get(route(self::BANKS.'edit', $keyed))->assertOk()->assertDontSee(__(self::LABELS.'bank_locked', [], 'ar'));
        $this->get(route(self::BANKS.'awwal-plus-settings'))->assertOk()->assertDontSee(route($report));
        $this->get(route(self::BANKS.'index', ['tab' => 'owner']))->assertOk()->assertDontSee(route($report));
        $this->get(route(self::BANKS.'owner-review'))->assertOk()
            ->assertViewHas('destinations', fn ($banks) => $banks->contains($keyed) && $banks->contains($manual));
        $this->delete(route(self::BANKS.'destroy', $keyed))->assertRedirect()->assertSessionHas('success');
        $this->assertSoftDeleted($keyed);
    }

    private function bank(bool $keyed = true, array $attributes = []): QuestionBank
    {
        $id = DB::table('question_banks')->insertGetId($attributes + [
            'name_ar' => $keyed ? 'بنك مرتبط' : 'بنك محلي',
            'visibility' => 'public', 'is_owner_bank' => true, 'status' => 'active',
            'external_platform' => $keyed ? 'awwal_plus' : null,
            'external_id' => $keyed ? 's999-gx-t1' : null,
        ]);

        return QuestionBank::findOrFail($id);
    }

    private function signIn(): User
    {
        $super = $this->createSuperAdmin();
        $this->actingAs($super)->withSession(['locale' => 'ar']);

        return $super;
    }
}
