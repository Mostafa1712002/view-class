<?php

namespace Tests\Feature;

use App\Models\BankQuestion;
use App\Models\QuestionBank;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsAwwalPlusQuestionSyncFixtures;
use Tests\TestCase;

final class AwwalPlusQuestionPushTest extends TestCase
{
    use BuildsAwwalPlusQuestionSyncFixtures;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->root = '/tmp/claude-1000/cx/awwal-plus-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->root);
        config(['awwal_plus.questions_path' => $this->root]);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            File::deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    public function test_approved_mcq_writes_plus_columns_classrooms_image_and_baseline_after_commit(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(13, 0));
        $subject = $this->readySubject();
        $skillId = $this->plus()->table('skills')->insertGetId(['name' => 'مهارة', 'term' => 'second', 'subject_id' => $subject->external_id]);
        $skill = Skill::create(['name' => 'مهارة', 'external_platform' => 'awwal_plus', 'external_id' => $skillId]);
        $bank = $this->bank($subject, term: 2);
        Storage::disk('public')->put('source.jpg', 'image bytes');

        $copy = DB::transaction(function () use ($bank, $skill) {
            $copy = $this->local($bank, [
                'difficulty' => 3, 'week_number' => 8, 'skill_id' => $skill->id, 'attachment_path' => 'source.jpg',
                'points' => 4, 'explanation' => 'شرح', 'question_code' => 'MCQ-1',
            ]);
            $this->assertDatabaseEmpty('questions', 'awwal_plus');

            return $copy;
        })->refresh();

        $remote = $this->plus()->table('questions')->sole();
        $this->assertSame('["سؤال محلي"]', $remote->question_text);
        $this->assertSame([['text' => 'أ', 'is_correct' => false], ['text' => 'ب', 'is_correct' => true]], json_decode($remote->options, true));
        $this->assertSame(['regular', 'multiple_choice', 'independent', 'second', 'hard', 8, $skillId, null], [
            $remote->exam_type, $remote->type, $remote->is_independent, $remote->term, $remote->difficulty,
            $remote->week, $remote->skill_id, $remote->correct_answer,
        ]);
        $this->assertEquals($subject->external_id, $remote->subject_id);
        $this->assertSame(md5(json_encode([
            'question_text' => ['سؤال محلي'], 'term' => 'second', 'subject_id' => (int) $subject->external_id,
            'week' => 8, 'skill_id' => $skillId,
        ])), $remote->fingerprint);
        $this->assertSame('2026-12-09 10:00:00', $remote->created_at);
        $this->assertSame($remote->created_at, $remote->updated_at);
        $this->assertSame([11, 13], $this->classroomIds($remote->id));
        $this->assertMatchesRegularExpression('~^uploads/questions/question_\d+_\w+\.jpg$~', $remote->question_image);
        $this->assertSame('image bytes', File::get($this->root.'/'.$remote->question_image));
        $this->assertSame($copy->attachment_path, $copy->metadata['plus_attachment']);
        $this->assertSame('image bytes', Storage::disk('public')->get($copy->attachment_path));
        $this->assertSame(['awwal_plus', (string) $remote->id, 'linked', null, '4.00', 'شرح', 'MCQ-1'], [
            $copy->external_platform, $copy->external_id, $copy->sync_status, $copy->sync_error,
            $copy->points, $copy->explanation, $copy->question_code,
        ]);
        $this->assertNotNull($copy->last_synced_at);
        $this->assertDatabaseCount('bank_questions', 1);
        $this->assertSame('linked', $this->link($remote->id)->status);

        $copy->update(['attachment_path' => null]);
        $this->assertNull($this->plus()->table('questions')->sole()->question_image);
    }

    public function test_true_false_uses_correct_answer_and_unsupported_copies_stay_local(): void
    {
        $subject = $this->readySubject();
        $bank = $this->bank($subject, grade: null, term: null);
        foreach (['true' => 1, 'false' => 0] as $correct => $expected) {
            $copy = $this->local($bank, ['type' => 'true_false', 'answer_data' => ['correct' => $correct]])->refresh();
            $remote = $this->plus()->table('questions')->find($copy->external_id);
            $this->assertSame(['true_false', $expected, null, null, 'medium'], [
                $remote->type, $remote->correct_answer, $remote->options, $remote->term, $remote->difficulty,
            ]);
        }
        $this->assertDatabaseEmpty('classroom_question', 'awwal_plus');

        $this->local($bank, ['status' => 'draft']);
        $this->local($bank, ['type' => 'essay']);
        $this->local(QuestionBank::create(['name_ar' => 'بنك محلي']));
        DB::transaction(function () use ($bank) {
            $copy = $this->local($bank);
            $copy->answers()->create(['answer_image' => 'options/a.png', 'answer_content_type' => 'image']);
        });
        $this->assertDatabaseCount('questions', 2, 'awwal_plus');

        DB::beginTransaction();
        $this->local($bank);
        DB::rollBack();
        $this->assertDatabaseCount('questions', 2, 'awwal_plus');
    }

    public function test_body_edit_preserves_unmapped_plus_fields_and_refreshes_sibling(): void
    {
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id, [
            'question_image' => 'uploads/does-not-exist.jpg', 'skill_id' => 999, 'term' => 'both',
            'question_text' => '["السؤال","إضافة"]', 'fingerprint' => 'old', 'updated_at' => '2026-12-09 09:00:00',
        ], [11, 12]);
        $this->import();
        $copies = BankQuestion::orderBy('id')->get();
        $copy = $copies[0];
        $sibling = $copies[2];
        $this->assertSame(7, $sibling->bank->grade_level);
        $this->assertNull($copy->attachment_path);
        $this->assertNull($copy->skill_id);
        DB::table('bank_questions')->where('id', $sibling->id)->update(['points' => 5, 'explanation' => 'شرح محلي']);

        $before = (array) $this->plus()->table('questions')->find($id);
        $copy->update(['body_ar' => 'النص المعدل']);
        $after = (array) $this->plus()->table('questions')->find($id);
        $this->assertSame(['question_text', 'fingerprint', 'updated_at'], array_values(array_intersect(
            ['question_text', 'fingerprint', 'updated_at'], array_keys(array_diff_assoc($after, $before))
        )));
        $this->assertCount(3, array_diff_assoc($after, $before));
        $this->assertSame([11, 12], $this->classroomIds($id));
        $this->assertSame('["النص المعدل"]', $after['question_text']);
        $this->assertSame(['النص المعدل', '5.00', 'شرح محلي'], [
            $sibling->refresh()->body_ar, $sibling->points, $sibling->explanation,
        ]);
        $this->assertSame('النص المعدل', json_decode($this->link($id)->baseline, true)['body_ar']);
    }

    public function test_edit_can_select_the_first_option_when_plus_had_no_correct_answer(): void
    {
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id, [
            'options' => '[{"text":"أ","is_correct":false},{"text":"ب","is_correct":false}]',
        ], [11]);
        $this->import();
        $copy = BankQuestion::sole();
        $copy->update(['answer_data' => ['options' => ['أ', 'ب'], 'correct' => 0]]);

        $this->assertTrue(json_decode($this->plus()->table('questions')->find($id)->options, true)[0]['is_correct']);
        $this->assertSame(0, $copy->refresh()->answer_data['correct']);
    }

    public function test_missing_linked_subject_or_plus_question_records_the_expected_error(): void
    {
        $subject = $this->readySubject();
        $bank = $this->bank($subject);
        $copy = $this->local($bank)->refresh();
        $this->plus()->table('questions')->where('id', $copy->external_id)->delete();
        $copy->update(['body_ar' => 'تعديل محلي']);
        $this->assertSame('السؤال غير موجود في الأول بلس', $copy->refresh()->sync_error);
        $this->assertSame('تعديل محلي', $copy->body_ar);

        $subject->forceFill(['external_id' => null])->save();
        $this->assertSame('المادة غير مرتبطة بالأول بلس', $this->local($bank)->refresh()->sync_error);
    }

    public function test_failed_image_push_keeps_local_change_and_pull_retries_it(): void
    {
        $bank = $this->bank($this->readySubject());
        Storage::disk('public')->put('upload.png', 'image bytes');
        config(['awwal_plus.questions_path' => null]);

        $copy = $this->local($bank, ['attachment_path' => 'upload.png'])->refresh();
        $this->assertSame('failed', $copy->sync_status);
        $this->assertNotEmpty($copy->sync_error);
        $this->assertSame('upload.png', $copy->attachment_path);
        $this->assertNull($copy->external_id);
        $this->assertDatabaseEmpty('questions', 'awwal_plus');
        $this->assertSame(['skipped' => 'not_imported'], app(AwwalPlusQuestionSync::class)->pull());

        config(['awwal_plus.questions_path' => $this->root]);
        $counts = $this->pullQuestions();
        $this->assertSame([1, 0], [$counts['pushed'], $counts['failed']]);
        $this->assertSame('linked', $copy->refresh()->sync_status);
        $this->assertNull($copy->sync_error);
        $this->assertDatabaseCount('questions', 1, 'awwal_plus');
    }

    public function test_last_unused_copy_deletes_the_question_and_classroom_rows(): void
    {
        $copy = $this->local($this->bank($this->readySubject()))->refresh();
        $copy->delete();

        $this->assertSame('deleted_here', $copy->refresh()->sync_status);
        $this->assertSame('deleted_here', $this->link($copy->external_id)->status);
        $this->assertDatabaseEmpty('questions', 'awwal_plus');
        $this->assertDatabaseEmpty('classroom_question', 'awwal_plus');
    }

    public function test_usage_keeps_question_but_unreadable_table_blocks_retirement_until_retry(): void
    {
        $copy = $this->local($this->bank($this->readySubject()))->refresh();
        $id = (int) $copy->external_id;
        $this->plus()->table('answers')->insert(['question_id' => $id]);
        $schema = $this->plus()->getSchemaBuilder();
        $schema->rename('exam_questions', 'unavailable_exam_questions');

        $copy->delete();
        $this->assertSame('pending_delete', $this->link($id)->status);
        $this->assertStringStartsWith('تعذر التحقق:', $this->link($id)->reason);
        $this->assertSame($this->link($id)->reason, $copy->refresh()->sync_error);
        $this->assertDatabaseHas('questions', ['id' => $id], 'awwal_plus');

        $schema->rename('unavailable_exam_questions', 'exam_questions');
        $this->plus()->table('exam_questions')->insert([['question_id' => $id], ['question_id' => $id]]);
        $counts = $this->pullQuestions();
        $this->assertSame([1, 0], [$counts['kept_in_plus'], $counts['failed']]);
        $this->assertSame('kept_in_plus', $this->link($id)->status);
        $this->assertSame('answers (1)، exam_questions (2)', $this->link($id)->reason);
        $this->assertNull($copy->refresh()->sync_error);
        $this->assertSame([11, 13], $this->classroomIds($id));
    }

    public function test_deleting_one_copy_preserves_plus_and_unapproving_the_last_retires_it(): void
    {
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id, [], [11, 12]);
        $this->import();
        [$first, $second] = BankQuestion::orderBy('id')->get()->all();

        $first->delete();
        $this->assertSame('deleted_here', $first->refresh()->sync_status);
        $this->assertSame('linked', $this->link($id)->status);
        $this->assertSame([11, 12], $this->classroomIds($id));

        $second->update(['status' => 'draft']);
        $this->assertSame('deleted_here', $second->refresh()->sync_status);
        $this->assertSame('draft', $second->status);
        $this->assertDatabaseEmpty('questions', 'awwal_plus');
    }

    public function test_plus_text_edit_refreshes_both_grade_copies_without_archiving_them(): void
    {
        $subject = $this->readySubject();
        // Keep the copy IDs distinct from the target bank IDs.
        $ungraded = $this->bank($subject, grade: null);
        for ($i = 0; $i < 3; $i++) {
            $this->local($ungraded, ['type' => 'essay']);
        }
        $id = $this->question($subject->external_id, ['updated_at' => '2026-12-09 09:00:00'], [11, 12]);
        $this->import();
        $copies = BankQuestion::with('bank')->where('external_id', $id)->orderBy('id')->get();
        $this->assertSame([1, 7], $copies->pluck('bank.grade_level')->sort()->values()->all());

        $this->plus()->table('questions')->where('id', $id)->update([
            'question_text' => '["النص المحدّث"]',
            'updated_at' => '2026-12-09 10:00:00',
        ]);
        $this->pullQuestions();

        foreach ($copies as $copy) {
            $copy->refresh();
            $this->assertSame(['approved', 'linked', 'النص المحدّث'], [$copy->status, $copy->sync_status, $copy->body_ar]);
        }
    }

    public function test_pull_refreshes_creates_moves_restores_and_archives_copies_without_echoing(): void
    {
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id, ['updated_at' => '2026-12-09 09:00:00'], [11]);
        $this->import();
        $first = BankQuestion::sole();
        $plusWrites = [];
        $this->plus()->listen(function (QueryExecuted $query) use (&$plusWrites) {
            if ($query->connectionName === 'awwal_plus' && preg_match('/^(insert|update|delete)\b/i', $query->sql)) {
                $plusWrites[] = $query->sql;
            }
        });

        $this->plus()->table('questions')->where('id', $id)->update(['question_text' => '["نص بلس"]', 'updated_at' => '2026-12-09 10:00:00']);
        $plusWrites = [];
        $counts = $this->pullQuestions();
        $this->assertSame([1, 1, 1], [$counts['checked'], $counts['changed'], $counts['copies_updated']]);
        $this->assertSame('نص بلس', $first->refresh()->body_ar);
        $this->assertSame([], $plusWrites);

        $before = $first->getAttributes();
        $this->assertSame(0, $this->pullQuestions()['changed']);
        $this->assertSame($before, $first->refresh()->getAttributes());

        $this->plus()->table('classroom_question')->insert(['question_id' => $id, 'classroom_id' => 12]);
        $this->assertSame(1, $this->pullQuestions()['copies_added']);
        $second = BankQuestion::where('id', '!=', $first->id)->sole();
        $this->assertSame(7, $second->bank->grade_level);

        $this->plus()->table('classroom_question')->where('question_id', $id)->where('classroom_id', 11)->delete();
        $this->assertSame(1, $this->pullQuestions()['moved']);
        $this->assertSame(['archived', 'moved'], [$first->refresh()->status, $first->sync_status]);
        $this->assertNotNull($first->archived_at);
        $this->plus()->table('classroom_question')->insert(['question_id' => $id, 'classroom_id' => 11]);
        $this->assertSame(0, $this->pullQuestions()['copies_added']);
        $this->assertSame(['approved', null, 'linked'], [$first->refresh()->status, $first->archived_at, $first->sync_status]);

        $first->delete();
        $this->plus()->table('questions')->where('id', $id)->update(['question_text' => '["تحديث"]', 'updated_at' => '2026-12-09 10:01:00']);
        $this->assertSame(0, $this->pullQuestions()['copies_added']);
        $this->assertSoftDeleted($first);
        $this->assertSame('نص بلس', $first->refresh()->body_ar);

        $this->plus()->table('questions')->where('id', $id)->delete();
        $this->assertSame(1, $this->pullQuestions()['archived_deleted_in_plus']);
        $this->assertSame('deleted_in_plus', $this->link($id)->status);
        $this->assertSame(['archived', 'deleted_in_plus', false], [$second->refresh()->status, $second->sync_status, $second->trashed()]);
        $this->assertNotNull($second->archived_at);
    }

    #[DataProvider('conflictTimes')]
    public function test_pull_logs_losing_values_and_compares_times_across_timezones(string $localTime, string $winner): void
    {
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id, ['updated_at' => '2026-12-09 09:00:00'], [11]);
        $this->import();
        $copy = BankQuestion::sole();
        DB::table('bank_questions')->where('id', $copy->id)->update([
            'body_ar' => 'تحرير محلي', 'updated_at' => $localTime, 'sync_status' => 'failed', 'sync_error' => 'offline',
        ]);
        $this->plus()->table('questions')->where('id', $id)->update([
            'question_text' => '["تحرير بلس"]', 'updated_at' => '2026-12-09 10:00:00',
        ]);
        Log::spy();

        $counts = $this->pullQuestions();
        $localWins = $winner === 'local';
        $this->assertSame([1, (int) $localWins, 0], [$counts['conflicts'], $counts['pushed'], $counts['failed']]);
        $this->assertSame($localWins ? 'تحرير محلي' : 'تحرير بلس', $copy->refresh()->body_ar);
        $this->assertNull($copy->sync_error);
        $this->assertSame('linked', $copy->sync_status);
        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $context) use ($id, $winner, $localWins) {
            return $message === 'Awwal Plus question conflict' && $context['plus_id'] === $id && $context['winner'] === $winner
                && ($localWins ? $context['losing_values']['question_text'] === '["تحرير بلس"]' : $context['losing_values']['body_ar'] === 'تحرير محلي');
        });
    }

    public static function conflictTimes(): array
    {
        return [
            'local newer' => ['2026-12-09 13:01:00', 'local'],
            'Plus newer despite the larger local clock' => ['2026-12-09 12:59:00', 'plus'],
        ];
    }

    public function test_both_duplicate_routes_clear_the_link_and_preserve_other_metadata(): void
    {
        $copy = $this->local($this->bank($this->readySubject()))->refresh();
        DB::table('bank_questions')->where('id', $copy->id)->update([
            'sync_error' => 'old error', 'metadata' => json_encode(['plus_attachment' => 'plus.jpg', 'other' => 42]),
        ]);
        $this->actingAs($this->createSuperAdmin());

        $this->post(route('admin.question-banks.questions.duplicate', [$copy->question_bank_id, $copy->id]))->assertRedirect();
        $this->post(route('admin.qb.questions.duplicate', $copy->id))->assertRedirect();
        $duplicates = BankQuestion::where('id', '!=', $copy->id)->get();
        $this->assertCount(2, $duplicates);
        foreach ($duplicates as $duplicate) {
            $this->assertSame('draft', $duplicate->status);
            foreach (['external_platform', 'external_id', 'sync_status', 'sync_error', 'last_synced_at'] as $field) {
                $this->assertNull($duplicate->$field, $field);
            }
            $this->assertSame(['other' => 42], $duplicate->metadata);
        }
        $this->assertDatabaseCount('questions', 1, 'awwal_plus');
    }

    public function test_sync_command_stores_and_prints_question_counts_after_skills(): void
    {
        $subject = $this->readySubject();
        $this->question($subject->external_id);
        $this->markImported();

        $this->artisan('awwal-plus:sync')->assertSuccessful();
        $counts = Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY)['questions'];
        $this->assertSame([1, 1, 1], [$counts['checked'], $counts['changed'], $counts['copies_added']]);
        $this->app->setLocale('ar');
        $this->artisan('awwal-plus:sync')->expectsOutputToContain('مزامنة الأسئلة')->assertSuccessful();
        $this->assertSame(0, Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY)['questions']['changed']);
    }

    private function bank(Subject $subject, ?int $grade = 1, ?int $term = 1): QuestionBank
    {
        $id = DB::table('question_banks')->insertGetId([
            'name_ar' => 'بنك مرتبط', 'subject_id' => $subject->id, 'is_owner_bank' => true, 'visibility' => 'public',
            'external_platform' => 'awwal_plus', 'external_id' => 's'.$subject->external_id.'-g'.($grade ?? 'x').'-t'.($term ?? 'x'),
            'grade_level' => $grade, 'term_number' => $term,
        ]);

        return QuestionBank::findOrFail($id);
    }

    private function local(QuestionBank $bank, array $attributes = []): BankQuestion
    {
        return $bank->questions()->create($attributes + [
            'body_ar' => 'سؤال محلي', 'type' => 'mcq', 'status' => 'approved', 'difficulty' => 2,
            'answer_data' => ['options' => ['أ', 'ب'], 'correct' => 1],
        ]);
    }

    private function classroomIds(int $id): array
    {
        return $this->plus()->table('classroom_question')->where('question_id', $id)->orderBy('classroom_id')->pluck('classroom_id')->all();
    }

    private function markImported(): void
    {
        Cache::forever(AwwalPlusQuestionSync::IMPORTED_AT_KEY, now()->toDateTimeString());
    }

    private function pullQuestions(): array
    {
        $this->markImported();

        return app(AwwalPlusQuestionSync::class)->pull();
    }
}
