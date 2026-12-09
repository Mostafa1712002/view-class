<?php

namespace Tests\Feature;

use App\Models\School;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class QuestionBankTabCountsTest extends TestCase
{
    use BuildsAwwalPlusFixtures;

    public function test_tab_counts_follow_the_active_filters(): void
    {
        $school = School::factory()->create();
        $this->bank($school, ['visibility' => 'public', 'name_ar' => 'رياضيات أ', 'grade_level' => 1]);
        $this->bank($school, ['visibility' => 'private', 'name_ar' => 'رياضيات ب', 'grade_level' => 2]);
        $this->bank($school, ['visibility' => 'private', 'name_ar' => 'علوم', 'grade_level' => 2, 'status' => 'under_review']);

        $this->actingAs($this->createSchoolAdmin($school));
        $repo = app(QuestionBankRepository::class);

        $all = $repo->stats($school->id);
        $this->assertSame([3, 1, 2, 1], [$all['total'], $all['public'], $all['private'], $all['under_review']]);

        $grade = $repo->stats($school->id, ['grade_level' => 2]);
        $this->assertSame([2, 0, 2, 1], [$grade['total'], $grade['public'], $grade['private'], $grade['under_review']]);

        $search = $repo->stats($school->id, ['q' => 'رياضيات']);
        $this->assertSame([2, 1, 1, 0], [$search['total'], $search['public'], $search['private'], $search['under_review']]);

        $this->get(route('admin.question-banks.index', ['grade_level' => 2]))->assertOk();
    }
}
