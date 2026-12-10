<?php

namespace Tests\Feature;

use App\Models\QuestionBank;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class BankCopyDestinationTest extends TestCase
{
    use BuildsAwwalPlusFixtures {
        refreshDatabase as private refreshFixtureDatabase;
    }

    private School $school;

    private User $super;

    private Subject $ready;

    private Subject $subject;

    public function refreshDatabase(): void
    {
        config(['academic_calendar.fixed_terms_weeks' => true]);
        $this->refreshFixtureDatabase();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = School::factory()->create(['name' => 'مدرسة النور']);
        $this->super = $this->createSuperAdmin();
        $this->ready = Subject::factory()->create(['school_id' => null, 'name' => 'لغتي']);
        $this->subject = Subject::factory()->for($this->school)->create(['name' => 'لغتي الجميلة', 'template_subject_id' => $this->ready->id]);
    }

    public function test_bank_page_lists_and_accepts_only_banks_of_the_same_subject_grade_and_term(): void
    {
        $otherSchool = School::factory()->create(['name' => 'مدرسة الأمل']);
        $source = $this->classified($this->subject, 1, 1, ['school_id' => $this->school->id, 'visibility' => 'private']);
        $question = $this->question($source, $this->super, ['term_number' => 1]);
        $plus = $this->classified($this->ready, 1, 1, ['is_owner_bank' => true]);
        $general = $this->classified(Subject::factory()->for($otherSchool)->create(['name' => 'لُغتي']), 1, 1, ['school_id' => $otherSchool->id]);
        $mismatches = [
            $this->classified($this->ready, 1, 2),
            $this->classified($this->ready, 2, 1),
            $this->classified($this->ready, 1, null),
            $this->classified(Subject::factory()->create(['school_id' => null, 'name' => 'العلوم']), 1, 1),
        ];
        $private = $this->classified($this->subject, 1, 1, ['visibility' => 'private']);

        $page = $this->actingAs($this->super)->withSession(['locale' => 'ar', 'scope.school_id' => $this->school->id])
            ->get(route('admin.question-banks.questions.index', $source))->assertOk()
            ->assertSee('>لغتي - الأول بلس</option>', false)
            ->assertSee('>لغتي - عام - مدرسة الأمل</option>', false);
        $this->assertEqualsCanonicalizing([$plus->id, $general->id], $page->viewData('promotionTargets')->modelKeys());

        $copy = fn (QuestionBank $bank) => $this->post(route('admin.question-banks.questions.copy', $source), [
            'question_ids' => [$question->id], 'destination_bank_id' => $bank->id,
        ]);
        foreach ($mismatches as $bank) {
            $copy($bank)->assertSessionHasErrors('destination_bank_id');
            $this->assertSame(0, $bank->questions()->count());
        }
        $copy($private)->assertUnprocessable();
        $copy($general)->assertSessionHasNoErrors();
        $this->assertSame(1, $general->questions()->count());
    }

    public function test_review_page_matches_target_banks_to_each_question_and_the_server_enforces_it(): void
    {
        $bank = $this->classified($this->subject, 1, 1, ['school_id' => $this->school->id]);
        $first = $this->question($bank, $this->super, ['term_number' => 1]);
        $second = $this->question($bank, $this->super, ['term_number' => 2]);
        $termOne = $this->classified($this->ready, 1, 1, ['is_owner_bank' => true]);
        $termTwo = $this->classified($this->ready, 1, 2, ['is_owner_bank' => true]);
        $this->classified($this->ready, 2, 1, ['is_owner_bank' => true]);
        $unclassified = $this->question($this->bank($this->school, ['grade_level' => 2]), $this->super);

        $page = $this->actingAs($this->super)->withSession(['locale' => 'ar'])->get(route('admin.question-banks.owner-review'))->assertOk()
            ->assertDontSee('<th>المادة</th>', false);
        $ids = $page->viewData('destinationIds');
        $this->assertSame([$termOne->id], $ids[$first->id]);
        $this->assertSame([$termTwo->id], $ids[$second->id]);
        $this->assertCount(1, $ids[$unclassified->id], 'a question without subject and term is matched by its grade only');

        $copy = fn (array $questions, QuestionBank $target) => $this->post(route('admin.question-banks.owner-review.copy'), [
            'question_ids' => $questions, 'destination_bank_id' => $target->id,
        ]);
        $copy([$first->id, $second->id], $termOne)->assertSessionHasErrors('question_ids');
        $copy([$first->id], $termTwo)->assertSessionHasErrors('destination_bank_id');
        $this->assertSame(0, $termOne->questions()->count() + $termTwo->questions()->count());
        $copy([$first->id], $termOne)->assertSessionHasNoErrors();
        $this->assertSame(1, $termOne->questions()->count());
    }

    public function test_new_banks_are_named_after_the_subject_and_only_automatic_names_lose_the_prefix(): void
    {
        $this->actingAs($this->super)->withSession(['scope.school_id' => $this->school->id]);
        $this->post(route('admin.question-banks.store'), [
            'subject_id' => $this->subject->id, 'visibility' => 'private', 'status' => 'active', 'grade_level' => 1, 'term_number' => 1,
        ])->assertSessionHasNoErrors();
        $this->post(route('admin.question-banks.batch.store'), [
            'subject_ids' => [$this->subject->id], 'visibility' => 'private', 'status' => 'active', 'grade_level' => 2, 'term_number' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame(['لغتي الجميلة', 'لغتي الجميلة'], QuestionBank::pluck('name_ar')->all());

        $names = [
            'بنك أسئلة لغتي' => 'لغتي',
            'بنك أسئلة لغتي — نسخة' => 'لغتي — نسخة',
            'بنك أسئلة لغتي للمراجعة النهائية' => 'بنك أسئلة لغتي للمراجعة النهائية',
        ];
        $banks = array_map(fn ($name) => $this->classified($this->ready, 1, 1, ['name_ar' => $name]), array_keys($names));
        (require database_path('migrations/2026_12_10_500000_strip_automatic_bank_name_prefix.php'))->up();
        $this->assertSame(array_values($names), array_map(fn ($bank) => $bank->fresh()->name_ar, $banks));
    }

    private function classified(Subject $subject, int $grade, ?int $term, array $attributes = []): QuestionBank
    {
        $bank = $this->bank(null, $attributes + ['name_ar' => 'لغتي', 'visibility' => 'public', 'grade_level' => $grade, 'term_number' => $term]);
        $bank->subjects()->attach($subject);

        return $bank;
    }
}
