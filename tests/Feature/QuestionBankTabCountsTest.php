<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\Subject;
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

    public function test_subject_filter_counts_school_banks_and_owner_banks_on_the_ready_subject(): void
    {
        $school = School::factory()->create();
        $ready = Subject::factory()->create(['school_id' => null, 'name' => 'الرياضيات']);
        $subject = Subject::factory()->for($school)->create(['name' => 'رياضيات المدرسة', 'template_subject_id' => $ready->id]);
        $deleted = Subject::factory()->for($school)->create();
        $deleted->delete();
        $public = $this->bank($school, ['visibility' => 'public']);
        $public->subjects()->attach($subject);
        $owner = $this->bank(null, ['visibility' => 'public', 'is_owner_bank' => true]);
        $owner->subjects()->attach($ready);
        $this->bank($school, ['visibility' => 'private', 'status' => 'under_review']);
        $this->bank(null, ['visibility' => 'public', 'is_owner_bank' => true]);
        $this->actingAs($this->createSchoolAdmin($school));

        $this->get(route('admin.question-banks.index', ['subject_id' => $subject->id]))
            ->assertOk()->assertSee('name="subject_id"', false)->assertDontSee('name="q"', false)
            ->assertViewHas('subjects', fn ($subjects) => $subjects->modelKeys() === [$subject->id])
            ->assertViewHas('banks', fn ($banks) => $banks->getCollection()->modelKeys() === [$public->id])
            ->assertViewHas('stats', fn ($stats) => [$stats['total'], $stats['public'], $stats['private'], $stats['owner'], $stats['under_review']] === [1, 1, 0, 1, 0]);

        $this->get(route('admin.question-banks.index', ['tab' => 'owner', 'subject_id' => $subject->id]))
            ->assertOk()->assertViewHas('banks', fn ($banks) => $banks->getCollection()->modelKeys() === [$owner->id]);
    }

    public function test_owner_tab_and_count_follow_the_active_school_stage(): void
    {
        $school = School::factory()->create(['stage' => 'primary']);
        $owner = ['is_owner_bank' => true, 'visibility' => 'public'];
        $primary = $this->bank(null, $owner + ['grade_level' => 6]);
        $intermediate = $this->bank(null, $owner + ['grade_level' => 7]);
        $secondary = $this->bank(null, $owner + ['grade_level' => 12]);
        $ungraded = $this->bank(null, $owner);
        $this->bank($school, ['visibility' => 'public', 'grade_level' => 7]);
        $this->actingAs($this->createSchoolAdmin($school));

        $url = route('admin.question-banks.index', ['tab' => 'owner']);
        $this->get($url)->assertOk()
            ->assertViewHas('banks', fn ($banks) => $banks->getCollection()->modelKeys() === [$ungraded->id, $primary->id])
            ->assertViewHas('stats', fn ($stats) => $stats['owner'] === 2 && $stats['public'] === 1);
        $this->assertContains($intermediate->id, app(QuestionBankRepository::class)->visibleBankIds($school->id));

        $school->update(['stage' => null]);
        $this->get($url)->assertOk()
            ->assertViewHas('banks', fn ($banks) => $banks->getCollection()->modelKeys() === [$ungraded->id, $secondary->id, $intermediate->id, $primary->id])
            ->assertViewHas('stats', fn ($stats) => $stats['owner'] === 4);
    }

    public function test_super_admin_without_an_active_school_sees_all_owner_grades_and_ready_subjects(): void
    {
        $subject = Subject::factory()->create(['school_id' => null]);
        $owner = ['is_owner_bank' => true, 'visibility' => 'public'];
        $primary = $this->bank(null, $owner + ['grade_level' => 1]);
        $secondary = $this->bank(null, $owner + ['grade_level' => 12]);
        $ungraded = $this->bank(null, $owner);
        $this->actingAs($this->createSuperAdmin());

        $this->get(route('admin.question-banks.index', ['tab' => 'owner']))->assertOk()
            ->assertViewHas('subjects', fn ($subjects) => $subjects->modelKeys() === [$subject->id])
            ->assertViewHas('banks', fn ($banks) => $banks->getCollection()->modelKeys() === [$ungraded->id, $secondary->id, $primary->id])
            ->assertViewHas('stats', fn ($stats) => $stats['owner'] === 3);
    }
}
