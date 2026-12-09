<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\BankQuestion;
use App\Models\School;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Passage;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class BankQuestionCopyKeepsClassificationTest extends TestCase
{
    use BuildsAwwalPlusFixtures {
        refreshDatabase as private refreshFixtureDatabase;
    }

    public function refreshDatabase(): void
    {
        config(['academic_calendar.fixed_terms_weeks' => true]);
        $this->refreshFixtureDatabase();
    }

    public function test_copy_keeps_week_and_term_and_checks_the_destination_skill_and_subject(): void
    {
        $school = School::factory()->create();
        $creator = $this->createSuperAdmin();
        $readySubject = Subject::factory()->create(['school_id' => null, 'name' => 'الرياضيات']);
        $subject = Subject::factory()->for($school)->create(['template_subject_id' => $readySubject->id]);
        $otherSubject = Subject::factory()->for($school)->create(['name' => 'الحاسب']);
        $source = $this->bank($school, ['term_number' => 1]);
        $destination = $this->bank($school, ['term_number' => 1]);
        $destination->subjects()->attach($subject);
        $other = $this->bank($school, ['term_number' => 1]);
        $other->subjects()->attach($otherSubject);
        $skill = Skill::create(['name' => 'Skill', 'subject_id' => $subject->id, 'term_number' => 1, 'week_number' => 4]);
        $question = $this->question($source, $creator, [
            'term_number' => 1, 'week_number' => 4, 'skill_id' => $skill->id, 'subject_id' => $readySubject->id,
            'question_code' => 'Q1', 'external_id' => '123', 'external_platform' => 'awwal_plus',
            'metadata' => ['plus_attachment' => ['path' => 'remote.jpg'], 'origin' => 'import'],
        ]);
        $repo = app(QuestionBankRepository::class);

        $repo->copyQuestions([$question->id], $destination, $creator->id, $source->id);
        $copy = $destination->questions()->sole();
        $this->assertSame([1, 4, $skill->id, $readySubject->id], [$copy->term_number, $copy->week_number, $copy->skill_id, $copy->subject_id]);
        $this->assertSame('Q1', $copy->question_code);
        $this->assertNull($copy->external_id);
        $this->assertSame(['origin' => 'import'], $copy->metadata);

        $repo->copyQuestions([$question->id], $other, $creator->id, $source->id);
        $copy = $other->questions()->sole();
        $this->assertSame([1, 4, null, null], [$copy->term_number, $copy->week_number, $copy->skill_id, $copy->subject_id]);
    }

    public function test_copy_to_school_keeps_approved_passage_questions_with_classification_and_owned_media(): void
    {
        $disk = Storage::fake('public');
        $school = School::factory()->create();
        $creator = $this->createSuperAdmin();
        $admin = $this->createSchoolAdmin($school);
        $subject = Subject::factory()->create(['school_id' => null]);
        $source = $this->bank(null, ['term_number' => 2, 'visibility' => 'public']);
        $source->subjects()->attach($subject);
        $skill = Skill::create(['name' => 'Skill', 'subject_id' => $subject->id, 'term_number' => 2, 'week_number' => 3]);
        $passage = Passage::create(['question_bank_id' => $source->id, 'passage_text' => 'Passage', 'created_by' => $creator->id]);
        $directory = 'bank-questions/'.$source->id;
        $disk->put($directory.'/question.png', 'question image');
        $disk->put($directory.'/answers/answer.png', 'answer image');
        $disk->put($directory.'/answers/column.png', 'column image');
        $attributes = [
            'type' => 'mcq', 'answer_data' => ['options' => ['Answer'], 'correct' => 0],
            'term_number' => 2, 'week_number' => 3, 'skill_id' => $skill->id, 'points' => 2.5,
            'source' => 'imported', 'passage_id' => $passage->id, 'attachment_path' => $directory.'/question.png',
        ];
        $question = $this->question($source, $creator, $attributes);
        $question->answers()->create([
            'answer_text' => 'Answer', 'is_correct' => true,
            'answer_image' => 'https://example.test/storage/'.$directory.'/answers/answer.png?version=1',
            'column_a_image' => 'storage/'.$directory.'/answers/column.png',
            'column_b_image' => 'https://example.test/missing.png',
        ]);
        $this->question($source, $creator, ['status' => BankQuestion::STATUS_DRAFT]);

        $repo = app(QuestionBankRepository::class);
        $this->assertSame(1, $repo->copyQuestions([$question->id], $this->bank($school), $admin->id, $source->id)['passages']);
        $copiedBank = $repo->copyToSchool($source, $school->id, $admin->id);
        $copy = $copiedBank->questions()->sole();
        $answer = $copy->answers()->sole();
        $this->assertSame(2, $copiedBank->term_number);
        $this->assertSame([2, 3, $skill->id], [$copy->term_number, $copy->week_number, $copy->skill_id]);
        $this->assertSame($attributes['answer_data'], $copy->answer_data);
        $this->assertSame('2.50', $copy->points);
        $this->assertSame($question->id, $copy->copied_from_question_id);
        $this->assertSame($admin->id, $copy->created_by);
        $this->assertNull($copy->source);
        $this->assertNull($copy->passage_id);
        $this->assertSame('Answer', $answer->answer_text);
        $this->assertTrue($answer->is_correct);
        $this->assertSame('https://example.test/missing.png', $answer->column_b_image);

        $disk->deleteDirectory($directory);
        $this->assertStringStartsWith('bank-questions/'.$copiedBank->id.'/answers/', $answer->answer_image);
        $this->assertSame('answer image', $disk->get($answer->answer_image));
        $this->assertSame('column image', $disk->get($answer->column_a_image));
        $this->assertSame('question image', $disk->get($copy->attachment_path));
    }

    public function test_legacy_weeks_and_semesters_only_survive_in_a_bank_with_that_week(): void
    {
        config(['academic_calendar.fixed_terms_weeks' => false]);
        $school = School::factory()->create();
        $creator = $this->createSuperAdmin();
        $subject = Subject::factory()->for($school)->create();
        $year = AcademicYear::factory()->for($school)->create();
        $term = $year->terms()->create(['name' => 'Term', 'sort_order' => 1]);
        $week = $term->weeks()->create([
            'name' => 'Week', 'sort_order' => 1, 'start_date' => '2026-10-01', 'end_date' => '2026-10-07',
        ]);
        $skill = Skill::create(['name' => 'Skill', 'subject_id' => $subject->id, 'semester_id' => $term->id, 'week_id' => $week->id]);
        $source = $this->bank($school, ['semester_id' => $term->id]);
        $destination = $this->bank($school, ['semester_id' => $term->id]);
        $other = $this->bank($school);
        $destination->subjects()->attach($subject);
        $other->subjects()->attach($subject);
        $question = $this->question($source, $creator, ['semester_id' => $term->id, 'week_id' => $week->id, 'skill_id' => $skill->id]);
        $repo = app(QuestionBankRepository::class);

        $repo->copyQuestions([$question->id], $destination, $creator->id, $source->id);
        $copy = $destination->questions()->sole();
        $this->assertSame([$term->id, $week->id, $skill->id], [$copy->semester_id, $copy->week_id, $copy->skill_id]);

        $repo->copyQuestions([$question->id], $other, $creator->id, $source->id);
        $copy = $other->questions()->sole();
        $this->assertSame([null, null, null], [$copy->semester_id, $copy->week_id, $copy->skill_id]);

        $legacyCopy = $this->question($destination, $creator, ['copied_from_question_id' => $question->id]);
        $this->artisan('question-banks:backfill-copies', ['--apply' => true])->assertSuccessful();
        $legacyCopy->refresh();
        $this->assertSame([null, $week->id, $skill->id], [$legacyCopy->semester_id, $legacyCopy->week_id, $legacyCopy->skill_id]);
        $this->assertNull($copy->fresh()->week_id);
    }

    public function test_backfill_is_dry_by_default_and_repairs_only_null_fields_from_unambiguous_sources(): void
    {
        $creator = $this->createSuperAdmin();
        $subject = Subject::factory()->create(['school_id' => null]);
        $source = $this->bank(null, ['term_number' => 1]);
        $destination = $this->bank(null, ['term_number' => 1]);
        $destination->subjects()->attach($subject);
        $skill = Skill::create(['name' => 'Skill', 'subject_id' => $subject->id, 'term_number' => 1, 'week_number' => 4]);
        $classified = ['term_number' => 1, 'week_number' => 4, 'skill_id' => $skill->id];
        $original = $this->question($source, $creator, $classified + ['body_ar' => 'Linked']);
        $linked = $this->question($destination, $creator, ['copied_from_question_id' => $original->id, 'term_number' => 2]);
        $original->delete();

        $this->question($source, $creator, $classified + ['body_ar' => 'Exact', 'answer_data' => ['model_answer' => 'a']]);
        $this->question($source, $creator, $classified + ['body_ar' => 'Exact', 'answer_data' => ['model_answer' => 'b']]);
        $exact = $this->question($destination, $creator, ['body_ar' => 'Exact', 'answer_data' => ['model_answer' => 'a']]);
        $otherSchool = $this->bank(School::factory()->create());
        $this->question($otherSchool, $creator, $classified + ['body_ar' => 'Exact', 'answer_data' => $exact->answer_data]);
        $this->question($otherSchool, $creator, $classified + ['body_ar' => 'Outside school']);
        $outside = $this->question($destination, $creator, ['body_ar' => 'Outside school']);

        foreach ([$source, $this->bank(null)] as $bank) {
            $this->question($bank, $creator, $classified + ['body_ar' => 'Ambiguous']);
        }
        $ambiguous = $this->question($destination, $creator, ['body_ar' => 'Ambiguous']);
        $this->question($destination, $creator, ['copied_from_question_id' => $original->id])->delete();
        $before = BankQuestion::withTrashed()->get()->toArray();

        $this->artisan('question-banks:backfill-copies')->expectsOutput('Dry run')
            ->expectsOutput('Scanned: 4')->expectsOutput('Fixable by source ID: 1')
            ->expectsOutput('Fixable by content match: 1')->expectsOutput('Ambiguous: 1')
            ->expectsOutput('Updated: 0')->assertSuccessful();
        $this->assertSame($before, BankQuestion::withTrashed()->get()->toArray());

        $this->artisan('question-banks:backfill-copies', ['--apply' => true])->expectsOutput('Updated: 2')->assertSuccessful();
        $this->assertSame($classified, $exact->fresh()->only(array_keys($classified)));
        $this->assertNull($exact->fresh()->copied_from_question_id);
        $this->assertSame(['term_number' => 2] + $classified, $linked->fresh()->only(array_keys($classified)));
        $this->assertNull($ambiguous->fresh()->week_number);
        $this->assertNull($outside->fresh()->week_number);
        $this->artisan('question-banks:backfill-copies', ['--apply' => true])->expectsOutput('Updated: 0')->assertSuccessful();
    }
}
