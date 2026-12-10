<?php

namespace Tests\Feature;

use App\Models\QuestionBank;
use App\Models\School;
use App\Models\Subject;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class QuestionBankSubjectLinksTest extends TestCase
{
    use BuildsAwwalPlusFixtures;

    private School $school;

    private Subject $extra;

    private Subject $main;

    private QuestionBank $bank;

    protected function setUp(): void
    {
        parent::setUp();
        config(['academic_calendar.fixed_terms_weeks' => true]);
        (require database_path('migrations/2026_12_09_100000_add_fixed_term_week_columns.php'))->up();

        $this->school = School::factory()->create();
        // The extra link has the lower id, so it comes first when the links are read unordered.
        $this->extra = Subject::factory()->create(['school_id' => School::factory()->create()->id, 'name' => 'قدرات']);
        $this->main = Subject::factory()->create(['school_id' => null, 'name' => 'نماذج القدرات الكمية']);
        $this->bank = $this->bank($this->school, ['visibility' => 'public', 'grade_level' => 12]);
        $this->bank->forceFill(['subject_id' => $this->main->id])->save();
        $this->bank->subjects()->sync([$this->extra->id, $this->main->id]);
        $this->actingAs($this->createSchoolAdmin($this->school));
    }

    private function save(int $subjectId): void
    {
        $this->put(route('admin.question-banks.update', $this->bank), [
            'name_ar' => 'نموذج 1', 'visibility' => 'public', 'status' => 'active', 'grade_level' => 12,
            'term_number' => 1, 'subject_id' => $subjectId,
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.question-banks.index'));
    }

    private function assertLinks(Subject $main, Subject ...$others): void
    {
        $bank = $this->bank->fresh();
        $this->assertSame($main->id, $bank->subject_id);
        $this->assertEqualsCanonicalizing(array_column([$main, ...$others], 'id'), $bank->subjects->modelKeys());
    }

    public function test_the_edit_page_selects_the_main_subject_even_when_it_is_not_one_of_the_schools(): void
    {
        $html = $this->get(route('admin.question-banks.edit', $this->bank))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<option value="'.$this->main->id.'"[^>]*\sselected/u', $html);
        $this->assertDoesNotMatchRegularExpression('/<option value="'.$this->extra->id.'"[^>]*\sselected/u', $html);
    }

    public function test_saving_without_changing_the_subject_keeps_every_link(): void
    {
        $this->save($this->main->id);

        $this->assertLinks($this->main, $this->extra);
    }

    public function test_changing_the_subject_replaces_the_main_one_and_keeps_the_rest(): void
    {
        $new = Subject::factory()->create(['school_id' => $this->school->id]);

        $this->save($new->id);

        $this->assertLinks($new, $this->extra);
    }

    public function test_a_bank_with_one_link_and_no_main_subject_still_switches_to_the_new_one(): void
    {
        $this->bank->forceFill(['subject_id' => null])->save();
        $this->bank->subjects()->sync([$this->extra->id]);

        $this->save($this->main->id);

        $this->assertLinks($this->main);
    }
}
