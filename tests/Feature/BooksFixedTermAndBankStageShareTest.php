<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Book;
use App\Models\QuestionBank;
use App\Models\School;
use App\Models\Subject;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class BooksFixedTermAndBankStageShareTest extends TestCase
{
    use BuildsAwwalPlusFixtures;

    public function test_empty_public_shares_follow_school_stage(): void
    {
        $owner = School::factory()->create(['stage' => 'primary']);
        $primary = School::factory()->create(['stage' => 'primary']);
        $secondary = School::factory()->create(['stage' => 'secondary']);
        $noStage = School::factory()->create(['stage' => null]);

        $public = ['visibility' => QuestionBank::VISIBILITY_PUBLIC];
        $sameStage = $this->bank($owner, $public);
        $anyStage = $this->bank($noStage, $public);
        $noSchool = $this->bank(null, $public);
        $explicit = $this->bank($owner, $public);
        $explicit->sharedSchools()->attach($secondary);
        $owner->delete();

        $allStages = [$anyStage->id, $noSchool->id];
        foreach ([
            $owner->id => [...$allStages, $sameStage->id, $explicit->id],
            $primary->id => [...$allStages, $sameStage->id],
            $secondary->id => [...$allStages, $explicit->id],
            $noStage->id => [...$allStages, $sameStage->id],
        ] as $viewer => $expected) {
            $this->assertEqualsCanonicalizing($expected, QuestionBank::visibleToSchool($viewer)->pluck('id')->all());
        }
    }

    public function test_admin_can_save_and_filter_books_by_fixed_term(): void
    {
        $school = School::factory()->create();
        $this->actingAs($this->createSchoolAdmin($school));
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $term = AcademicYear::factory()->for($school)->create()->terms()->create(['name' => 'Second term', 'sort_order' => 1]);
        $payload = [
            'title' => 'Test book',
            'subject_id' => $subject->id,
            'source' => Book::SOURCE_EXTERNAL,
            'external_url' => 'https://example.com/book.pdf',
            'academic_term_id' => $term->id,
        ];

        $store = route('manage.books.store');
        $this->post($store, $payload + ['term_number' => 99])->assertSessionHasNoErrors();
        $legacy = Book::sole();
        $this->assertSame($term->id, $legacy->academic_term_id);

        config(['academic_calendar.fixed_terms_weeks' => true]);
        $migration = require database_path('migrations/2026_12_10_400000_add_term_number_to_books.php');
        $migration->up();
        $this->assertSame(2, $legacy->fresh()->term_number);

        $this->post($store, $payload + ['term_number' => 3])->assertSessionHasErrors('term_number');
        $this->post($store, $payload + ['term_number' => 2])->assertSessionHasNoErrors();
        $book = Book::latest('id')->firstOrFail();
        $this->assertSame(2, $book->term_number);
        $this->assertNull($book->academic_term_id);

        $this->put(route('manage.books.update', $legacy->id), ['academic_term_id' => null, 'term_number' => 1] + $payload)
            ->assertSessionHasNoErrors();
        $legacy->refresh();
        $this->assertSame(1, $legacy->term_number);
        $this->assertSame($term->id, $legacy->academic_term_id);

        $this->get(route('manage.books.index', ['term_number' => 2]))->assertOk()
            ->assertViewHas('books', fn ($books) => $books->getCollection()->modelKeys() === [$book->id]);
    }
}
