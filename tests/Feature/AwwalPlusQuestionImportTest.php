<?php

namespace Tests\Feature;

use App\Models\BankQuestion;
use App\Models\QuestionBank;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\BuildsAwwalPlusQuestionSyncFixtures;
use Tests\TestCase;

final class AwwalPlusQuestionImportTest extends TestCase
{
    use BuildsAwwalPlusQuestionSyncFixtures;

    public function test_import_maps_questions_into_keyed_owner_banks(): void
    {
        $subject = $this->readySubject();
        $skillId = $this->plus()->table('skills')->insertGetId([
            'name' => 'مهارة', 'subject_id' => $subject->external_id, 'term' => 'first',
        ]);
        $this->plus()->table('skill_weeks')->insert(['skill_id' => $skillId, 'week' => 4]);
        $skill = Skill::create([
            'name' => 'مهارة', 'subject_id' => $subject->id, 'external_platform' => 'awwal_plus', 'external_id' => $skillId,
        ]);
        $mcq = $this->question($subject->external_id, [
            'question_text' => '["  السؤال<br />التكملة  ","مهمل"]',
            'term' => 'both', 'difficulty' => 'hard', 'week' => 4, 'skill_id' => $skillId,
            'updated_at' => '2026-12-09 10:00:01',
        ], [13, 12, 11]);
        $tfFalse = $this->question($subject->external_id, [
            'question_text' => '"[\\"عبارة\\"]"', 'type' => 'true_false', 'correct_answer' => 0,
            'options' => null, 'term' => null, 'difficulty' => 'easy',
        ], [14]);
        $tfTrue = $this->question($subject->external_id, [
            'question_text' => '"عبارة أخرى"', 'type' => 'true_false', 'correct_answer' => 1, 'term' => 'third',
        ]);
        $this->question($subject->external_id, ['exam_type' => 'diagnostic']);

        $counts = $this->import();
        $this->assertSame([3, 3, 6, 6], [$counts['plus_total'], $counts['imported'], $counts['copies_added'], $counts['banks_added']]);
        $this->assertSame([], $counts['issues']);
        $banks = QuestionBank::all()->keyBy('external_id');
        foreach ([1, 7] as $grade) {
            foreach ([1, 2] as $term) {
                $bank = $banks["s{$subject->external_id}-g$grade-t$term"];
                $this->assertSame([$grade, $term, $subject->id], [$bank->grade_level, $bank->term_number, $bank->subject_id]);
                $this->assertSame($subject->name, $bank->name_ar);
                $this->assertTrue($bank->is_owner_bank);
                $this->assertFalse($bank->is_library);
                $this->assertNull($bank->school_id);
                $this->assertNull($bank->category_type);
                $this->assertSame(['public', 'public', 'active', 'awwal_plus', 'awwal_plus'], [
                    $bank->visibility, $bank->bank_type, $bank->status, $bank->source, $bank->external_platform,
                ]);
                $this->assertDatabaseHas('question_bank_subjects', ['question_bank_id' => $bank->id, 'subject_id' => $subject->id]);
                $copy = $bank->questions()->sole();
                $this->assertSame([(string) $mcq, 'mcq', "السؤال\nالتكملة", 3, 4, $skill->id, $term], [
                    $copy->external_id, $copy->type, $copy->body_ar, $copy->difficulty, $copy->week_number, $copy->skill_id, $copy->term_number,
                ]);
                $this->assertSame(['options' => ['أ', 'ب'], 'correct' => 1], $copy->answer_data);
                $this->assertSame(['approved', 'awwal_plus', 'awwal_plus', 'linked', '1.00'], [
                    $copy->status, $copy->source, $copy->external_platform, $copy->sync_status, $copy->points,
                ]);
                $this->assertNotNull($copy->last_synced_at);
                $this->assertNull($copy->metadata);
            }
        }

        $bank = $banks["s{$subject->external_id}-gx-tx"];
        $this->assertSame($subject->name, $bank->name_ar);
        $this->assertNull($bank->grade_level);
        $this->assertNull($bank->term_number);
        $copy = $bank->questions()->sole();
        $this->assertSame([(string) $tfFalse, 'true_false', 'عبارة', ['correct' => 'false'], 1], [
            $copy->external_id, $copy->type, $copy->body_ar, $copy->answer_data, $copy->difficulty,
        ]);
        $this->assertDatabaseHas('bank_questions', ['external_id' => (string) $tfTrue, 'term_number' => 3]);
        $this->assertSame(['correct' => 'true'], BankQuestion::where('external_id', $tfTrue)->sole()->answer_data);

        $link = $this->link($mcq);
        $this->assertSame('2026-12-09 10:00:01', $link->plus_updated_at);
        $this->assertSame('3:36:'.(crc32('11') ^ crc32('12') ^ crc32('13')), $link->classroom_crc);
        $this->assertSame([
            'body_ar' => "السؤال\nالتكملة", 'type' => 'mcq', 'answer_data' => ['options' => ['أ', 'ب'], 'correct' => 1],
            'difficulty' => 3, 'week_number' => 4, 'skill_id' => $skill->id, 'question_image' => null, 'terms' => [1, 2], 'grades' => [1, 7],
        ], json_decode($link->baseline, true));
    }

    public function test_rename_migration_updates_only_keyed_plus_banks_and_is_idempotent(): void
    {
        $subject = $this->readySubject();
        $subject->delete();
        $identity = [
            'subject_id' => $subject->id, 'external_id' => "s{$subject->external_id}-g1-t1",
            'grade_level' => 1, 'term_number' => 1,
        ];
        $oldName = $subject->name.' - الأول الابتدائي - الفصل الدراسي الأول';
        $keyed = QuestionBank::forceCreate($identity + [
            'name_ar' => $oldName, 'external_platform' => 'awwal_plus', 'is_owner_bank' => true,
        ]);
        DB::table('question_banks')->where('id', $keyed->id)->update(['updated_at' => '2020-01-01 00:00:00']);
        $unkeyed = QuestionBank::forceCreate([
            'name_ar' => $oldName, 'subject_id' => $subject->id, 'external_platform' => 'awwal_plus',
        ]);
        $special = QuestionBank::forceCreate([
            'name_ar' => $oldName, 'subject_id' => $subject->id, 'external_platform' => 'special_program',
            'external_id' => '42', 'is_owner_bank' => true, 'category_type' => QuestionBank::CATEGORY_SPECIAL_PROGRAM,
        ]);

        config(['awwal_plus.sync' => false]);
        $migration = require database_path('migrations/2026_12_10_300000_rename_awwal_plus_banks_to_subject_name.php');
        $migration->up();

        $this->assertDatabaseHas('question_banks', $identity + ['id' => $keyed->id, 'name_ar' => $subject->name]);
        $this->assertNotSame('2020-01-01 00:00:00', $keyed->fresh()->getRawOriginal('updated_at'));
        $this->assertSame($oldName, $unkeyed->fresh()->name_ar);
        $this->assertSame($oldName, $special->fresh()->name_ar);
        $this->assertSame(0, AwwalPlusQuestionSync::renameBanksToSubject());
    }

    public function test_import_excludes_ineligible_questions_and_records_data_issues(): void
    {
        $subject = $this->readySubject();
        $special = $this->plusSubject('IslamicCourse');
        $unlinked = $this->plusSubject();
        $trashed = $this->readySubject();
        $trashed->delete();
        $excluded = [
            $this->question($subject->external_id, ['is_independent' => 'passage']) => 'passage',
            $this->question($special) => 'special_subject',
            $this->question(999) => 'missing_subject',
            $this->question($unlinked) => 'unlinked_subject',
            $this->question($trashed->external_id) => 'unlinked_subject',
        ];
        $skillId = $this->plus()->table('skills')->insertGetId(['name' => 'مهارة', 'term' => 'first']);
        $this->plus()->table('skill_weeks')->insert(['skill_id' => $skillId, 'week' => 6]);
        $multi = $this->question($subject->external_id, [
            'options' => '[{"text":"أ","is_correct":true},{"text":"ب","is_correct":1}]',
            'question_text' => '  سؤال بلا JSON<br />تكملة  ', 'fingerprint' => 'duplicate',
            'week' => 8, 'skill_id' => $skillId, 'question_image' => 'missing.png', 'difficulty' => 'unknown',
        ]);
        $none = $this->question($subject->external_id, [
            'options' => '{broken', 'fingerprint' => 'duplicate', 'week' => 20,
        ]);
        $invalidTf = $this->question($subject->external_id, ['type' => 'true_false', 'correct_answer' => 2]);

        $counts = $this->import();
        $this->assertSame(['missing_subject' => 1, 'passage' => 1, 'special_subject' => 1, 'unlinked_subject' => 2], $counts['excluded']);
        $this->assertSame([
            'duplicate_fingerprint' => 2, 'image_missing' => 1, 'invalid_options' => 1, 'invalid_text' => 1,
            'missing_skill' => 1, 'multiple_correct' => 1, 'no_correct' => 2, 'unknown_difficulty' => 1,
            'week_not_in_skill' => 1, 'week_out_of_range' => 1,
        ], $counts['issues']);
        foreach ($excluded as $id => $reason) {
            $this->assertDatabaseHas('awwal_plus_questions', ['plus_id' => $id, 'status' => 'excluded', 'reason' => $reason, 'baseline' => null]);
            $this->assertDatabaseMissing('bank_questions', ['external_id' => (string) $id]);
        }
        $copy = BankQuestion::where('external_id', $multi)->sole();
        $this->assertSame("سؤال بلا JSON\nتكملة", $copy->body_ar);
        $this->assertSame(2, $copy->difficulty);
        $this->assertSame(['options' => ['أ', 'ب'], 'correct' => 0], $copy->answer_data);
        $this->assertNull($copy->attachment_path);
        $this->assertNull($copy->skill_id);
        $this->assertSame([
            'duplicate_fingerprint', 'image_missing', 'invalid_text', 'missing_skill', 'multiple_correct',
            'unknown_difficulty', 'week_not_in_skill',
        ], json_decode($this->link($multi)->issues, true));
        $copy = BankQuestion::where('external_id', $none)->sole();
        $this->assertSame(['options' => [], 'correct' => null], $copy->answer_data);
        $this->assertNull($copy->week_number);
        $this->assertSame(['correct' => null], BankQuestion::where('external_id', $invalidTf)->sole()->answer_data);
        $this->assertDatabaseCount('bank_questions', 3);
        $this->assertSame(8, $this->import()['skipped_unchanged']);
    }

    public function test_import_copies_images_per_bank_and_rejects_paths_outside_the_plus_root(): void
    {
        Storage::fake('public');
        $parent = sys_get_temp_dir().'/awwal-plus-'.bin2hex(random_bytes(8));
        $root = $parent.'/plus';
        File::ensureDirectoryExists($root.'/uploads');
        try {
            File::put($root.'/uploads/question.png', 'image contents');
            File::put($parent.'/outside.png', 'outside');
            config(['awwal_plus.questions_path' => $root]);
            $subject = $this->readySubject();
            $mixed = $this->question($subject->external_id, ['question_image' => 'uploads/question.png', 'term' => 'both']);
            $image = $this->question($subject->external_id, ['question_image' => 'uploads/question.png', 'question_text' => '[]']);
            $outside = $this->question($subject->external_id, ['question_image' => '../outside.png']);

            $this->assertSame(['image_missing' => 1], $this->import()['issues']);
            $copies = BankQuestion::where('external_id', $mixed)->get();
            $this->assertCount(2, $copies);
            foreach ($copies as $copy) {
                $path = "bank-questions/{$copy->question_bank_id}/plus-$mixed-question.png";
                $this->assertSame($path, $copy->attachment_path);
                $this->assertSame($path, $copy->metadata['plus_attachment']);
                $this->assertSame('image contents', Storage::disk('public')->get($path));
                $this->assertSame('mixed', $copy->question_content_type);
            }
            $this->assertSame('image', BankQuestion::where('external_id', $image)->sole()->question_content_type);
            $this->assertSame('uploads/question.png', json_decode($this->link($image)->baseline, true)['question_image']);
            $this->assertNull(BankQuestion::where('external_id', $outside)->sole()->attachment_path);
        } finally {
            File::deleteDirectory($parent);
        }
    }

    public function test_reruns_update_changed_copies_and_preserve_local_tombstones(): void
    {
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id, ['term' => 'both'], [11]);
        $protected = $this->question($subject->external_id);
        $this->import();

        $counts = $this->import();
        $this->assertSame([2, 0, 0, 0], [$counts['skipped_unchanged'], $counts['copies_added'], $counts['copies_updated'], $counts['banks_added']]);

        $copies = BankQuestion::where('external_id', $id)->orderBy('id')->get();
        AwwalPlusQuestionSync::muted(fn () => $copies[0]->delete());
        DB::table('awwal_plus_questions')->where('plus_id', $protected)->update(['status' => 'deleted_here']);
        $this->plus()->table('questions')->whereIn('id', [$id, $protected])->update(['question_text' => '"نص محدّث"']);
        $counts = $this->import();
        $this->assertSame([1, 0, 1, 1], [$counts['imported'], $counts['copies_added'], $counts['copies_updated'], $counts['skipped']]);
        $this->assertSame('نص محدّث', $copies[1]->refresh()->body_ar);
        $this->assertSame('السؤال', $copies[0]->refresh()->body_ar);
        $this->assertSoftDeleted($copies[0]);
        $this->assertSame('deleted_here', $this->link($protected)->status);

        AwwalPlusQuestionSync::muted(fn () => $copies[1]->update(['status' => BankQuestion::STATUS_DRAFT]));
        $this->plus()->table('questions')->where('id', $id)->update(['question_text' => '"تعديل جديد"']);
        $counts = $this->import();
        $this->assertSame([0, 0, 0, 2], [$counts['imported'], $counts['copies_added'], $counts['copies_updated'], $counts['skipped']]);
        $this->assertSame('نص محدّث', $copies[1]->refresh()->body_ar);
        $this->assertDatabaseCount('bank_questions', 3);
    }

    public function test_command_aborts_when_any_usage_table_is_unreadable(): void
    {
        $schema = $this->plus()->getSchemaBuilder();
        $schema->drop('exam_questions');
        $this->artisan('awwal-plus:import-questions')
            ->expectsOutput(__('sprint4.questions.plus.unreadable_tables', ['tables' => 'exam_questions']))
            ->assertFailed();

        $schema->drop('answers');
        $this->artisan('awwal-plus:import-questions')
            ->expectsOutput(__('sprint4.questions.plus.unreadable_tables', ['tables' => 'answers, exam_questions']))
            ->assertFailed();
        $this->assertNull(Cache::get('awwal-plus-questions:imported-at'));
        $this->assertDatabaseEmpty('awwal_plus_questions');
    }

    public function test_migration_checks_duplicate_keys_and_preserves_legacy_rows(): void
    {
        $migration = require database_path('migrations/2026_12_10_100000_awwal_plus_questions.php');
        $migration->down();
        $bank = QuestionBank::create(['name_ar' => 'بنك محلي']);
        $row = ['question_bank_id' => $bank->id, 'body_ar' => 'السؤال', 'external_id' => '1'];
        $copies = DB::table('bank_questions');
        $copies->insert([$row, $row]);
        $linked = $row + ['external_platform' => 'legacy'];
        $copies->insert($linked);
        $duplicate = $copies->insertGetId($linked);

        try {
            $migration->up();
            $this->fail('The migration accepted duplicate copy keys.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Duplicate bank question link: legacy/1', $exception->getMessage());
        }
        $this->assertFalse(Schema::hasTable('awwal_plus_questions'));
        $this->assertDatabaseCount('bank_questions', 4);

        $copies->where('id', $duplicate)->delete();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('bank_questions', ['external_platform', 'external_id', 'question_bank_id'], 'unique'));
        $this->assertDatabaseCount('bank_questions', 3);
    }

    public function test_command_shares_the_sync_lock_and_preserves_cached_counts(): void
    {
        config(['awwal_plus.sync' => false]);
        $this->artisan('awwal-plus:import-questions')->expectsOutput(__('sprint4.questions.plus.disabled'))->assertFailed();
        config(['awwal_plus.sync' => true]);
        $subject = $this->readySubject();
        $this->question($subject->external_id);

        $lock = Cache::lock('awwal-plus-sync', 300);
        $this->assertTrue($lock->get());
        try {
            $this->artisan('awwal-plus:import-questions')->expectsOutput(__('sprint4.questions.plus.busy'))->assertFailed();
            $this->assertNull(Cache::get('awwal-plus-questions:imported-at'));
        } finally {
            $lock->release();
        }

        Cache::forever(AwwalPlusSubjectSync::LAST_RUN_KEY, ['added' => 42, 'skills' => ['added' => 7]]);
        $this->freezeTime();
        $this->artisan('awwal-plus:import-questions', ['--chunk' => 1])
            ->expectsOutput(__('sprint4.questions.plus.unreadable_path'))->assertSuccessful();
        $this->assertSame(now()->toDateTimeString(), Cache::get('awwal-plus-questions:imported-at'));
        $summary = Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY);
        $this->assertSame(42, $summary['added']);
        $this->assertSame(['added' => 7], $summary['skills']);
        $this->assertSame(1, $summary['questions']['imported']);

        app(AwwalPlusSubjectSync::class)->pull();
        $this->assertSame($summary['questions'], Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY)['questions']);
    }
}
