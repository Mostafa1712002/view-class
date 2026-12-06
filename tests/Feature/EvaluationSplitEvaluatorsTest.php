<?php

namespace Tests\Feature;

use App\Models\Evaluation;
use App\Models\EvaluationForm;
use App\Models\EvaluationItemAssignment;
use App\Models\Notification;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Modules\Evaluation\Actions\AssignEvaluators;
use App\Modules\Evaluation\Actions\PublishEvaluationForm;
use App\Modules\Evaluation\Enums\EvaluationStatus;
use App\Modules\Evaluation\Services\ReportAggregator;
use App\Modules\Evaluation\Services\SplitAssignments;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EvaluationSplitEvaluatorsTest extends TestCase
{
    private EvaluationForm $form;
    private User $first;
    private User $second;
    private User $subject;
    private array $itemIds = [];
    private array $indicatorIds = [];
    private array $levelIds = [];

    public function refreshDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $paths = [];
        foreach ([
            '0001_01_01_000000_*', '2025_11_30_*', '2026_04_21_*', '2026_04_26_*', '2026_04_27_*',
            '2026_04_28_100001_*',
            '2026_05_17_100001_create_school_branches*', '2026_05_17_100002_add_card51*',
            '2026_06_08_*', '2026_06_12_000001_add_approval_fields*', '2026_06_12_193208_*',
            '2026_06_13_03000*', '2026_08_05_100000_*', '2026_12_06_210000_*',
        ] as $pattern) {
            $paths = array_merge($paths, glob(database_path('migrations/'.$pattern.'.php')));
        }
        sort($paths);
        foreach ($paths as $path) {
            (require $path)->up();
        }
    }

    private function buildForm(bool $split = true, string $type = 'rating_scale', array $settings = [], bool $evidenceRequired = false, bool $weighted = false): void
    {
        $school = School::factory()->create();
        $this->first = $this->createSchoolAdmin($school);
        $this->second = User::factory()->create(['school_id' => $school->id]);
        $this->second->roles()->attach(Role::where('slug', 'school-admin')->firstOrFail());
        $this->subject = $this->createTeacher($school);
        $this->form = EvaluationForm::create([
            'school_id' => $school->id,
            'title' => 'Classroom evaluation',
            'usage_domain' => 'teacher',
            'type' => $type,
            'status' => 'draft',
            'levels_count' => $type === 'rating_scale' ? 2 : 0,
            'settings' => $settings + ['split_evaluators' => $split, 'notify_on_publish' => false],
        ]);

        if ($type === 'rating_scale') {
            foreach (($weighted ? [50, 100] : [25, 80]) as $index => $percentage) {
                $this->levelIds[] = $this->form->levels()->create([
                    'label' => "Level {$percentage}",
                    'value' => $index + 1,
                    'sort_order' => $index + 1,
                    'percentage' => $percentage,
                ])->id;
            }
        }

        foreach (($weighted ? [20, 80] : [40, 60]) as $index => $weight) {
            $item = $this->form->items()->create([
                'name' => 'Criterion '.($index + 1),
                'weight' => $weight,
                'evidence_required' => $evidenceRequired && $index === 1,
            ]);
            $this->itemIds[] = $item->id;
            if ($type === 'rating_scale') {
                $indicatorWeights = $weighted ? [[15, 5], [80]][$index] : [0];
                foreach ($indicatorWeights as $indicatorWeight) {
                    $this->indicatorIds[] = $item->indicators()->create([
                        'form_id' => $this->form->id,
                        'text' => 'Indicator '.(count($this->indicatorIds) + 1),
                        'weight' => $indicatorWeight,
                        'is_required' => true,
                    ])->id;
                }
            }
        }

        $target = $this->form->targets()->create(['target_type' => 'user', 'target_id' => $this->subject->id]);
        foreach ([$this->first, $this->second] as $user) {
            $assignment = $this->form->assignments()->create(['evaluator_id' => $user->id]);
            $assignment->targets()->attach($target->id);
        }

        app(PublishEvaluationForm::class)->publish($this->form, $this->first->id);
    }

    private function storeUrl(): string
    {
        return route('admin.evaluations.evaluators.store', $this->form->id);
    }

    private function updateUrl(): string
    {
        $assignment = $this->form->assignments()->where('evaluator_id', $this->first->id)->sole();

        return route('admin.evaluations.evaluators.update', [$this->form->id, $assignment->id]);
    }

    private function targetIds(): array
    {
        return $this->form->targets()->pluck('id')->all();
    }

    private function splitInput(array $selections): array
    {
        return [
            'split_rows' => [$this->subject->id => array_fill_keys(array_keys($selections), 1)],
            'split_items' => [$this->subject->id => array_filter($selections)],
        ];
    }

    private function parts(): array
    {
        return $this->splitInput([
            $this->first->id => [$this->itemIds[0]],
            $this->second->id => [$this->itemIds[1]],
        ]);
    }

    private function assignParts(): void
    {
        $this->actingAs($this->first)->put($this->updateUrl(), ['target_ids' => $this->targetIds()] + $this->parts())
            ->assertRedirect(route('admin.evaluations.evaluators.index', $this->form->id))
            ->assertSessionHasNoErrors();
    }

    private function start(User $evaluator): Evaluation
    {
        $response = $this->actingAs($evaluator)->get(route('admin.evaluations.execute.start', [$this->form->id, $this->subject->id]));
        $evaluation = $this->form->evaluations()->where('subject_id', $this->subject->id)->latest('id')->firstOrFail();
        $response->assertRedirect(route('admin.evaluations.execute.show', $evaluation->id))->assertSessionHasNoErrors();

        return $evaluation;
    }

    private function assertProgress(int $submitted, int $total): void
    {
        $split = app(SplitAssignments::class);
        $evaluation = $this->form->evaluations()->first();
        $parts = collect($split->parts($split->forSubject($this->form, $this->subject->id)));
        $this->assertSame(
            ['submitted' => $submitted, 'total' => $total],
            $evaluation ? $split->progress($evaluation) : [
                'submitted' => $parts->where('submitted', true)->count(), 'total' => $parts->count(),
            ]
        );
    }

    public function test_part_assignments_require_each_active_item_and_an_evaluator_for_the_target(): void
    {
        $this->buildForm();
        $this->actingAs($this->first);
        $input = ['target_ids' => $this->targetIds()];
        $this->put($this->updateUrl(), $input + $this->splitInput([$this->first->id => [$this->itemIds[0]]]))
            ->assertSessionHasErrors('split_items');
        $this->put($this->updateUrl(), $input + $this->splitInput([
            $this->first->id => [$this->itemIds[0]],
            $this->second->id => [$this->itemIds[0]],
        ]))->assertSessionHasErrors('split_items');

        $outsider = User::factory()->create(['school_id' => $this->form->school_id]);
        $this->form->assignments()->create(['evaluator_id' => $outsider->id]);
        $this->put($this->updateUrl(), $input + $this->splitInput([
            $this->first->id => [$this->itemIds[0]],
            $outsider->id => [$this->itemIds[1]],
        ]))->assertSessionHasErrors(['split_rows' => __('evaluation.split.evaluator_out_of_scope')]);
        $this->assertDatabaseCount('evaluation_item_assignments', 0);

        $this->assignParts();
        $this->assertProgress(0, 2);
        $notifications = Notification::where('type', 'evaluation_part_assigned')->get();
        $this->assertEqualsCanonicalizing([$this->first->id, $this->second->id], $notifications->pluck('user_id')->all());
        $this->assertSame(route('admin.evaluations.subjects', $this->form->id), $notifications->first()->action_url);

        $this->put($this->updateUrl(), $input + $this->splitInput([$this->first->id => [$this->itemIds[0]]]))
            ->assertSessionHasNoErrors();
        $this->assertProgress(0, 2);
        $this->assertSame(2, Notification::where('type', 'evaluation_part_assigned')->count());

        $assignment = $this->form->assignments()->where('evaluator_id', $this->second->id)->firstOrFail();
        $this->delete(route('admin.evaluations.evaluators.destroy', [$this->form->id, $assignment->id]))
            ->assertSessionHasNoErrors();
        $this->assertProgress(0, 1);
        $lastAssignment = $this->form->assignments()->where('evaluator_id', $this->first->id)->sole();
        $this->delete(route('admin.evaluations.evaluators.destroy', [$this->form->id, $lastAssignment->id]))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('evaluation_item_assignments', 0);
    }

    public function test_store_enables_split_and_assigns_two_evaluators_in_one_save(): void
    {
        $this->buildForm(split: false);
        $this->form->assignments()->each(fn ($assignment) => $assignment->delete());

        $this->actingAs($this->first)->post($this->storeUrl(), [
            'evaluator_ids' => [$this->first->id, $this->second->id],
            'target_ids' => $this->targetIds(),
            'split_evaluators' => 1,
        ] + $this->parts())->assertRedirect(route('admin.evaluations.evaluators.index', $this->form->id))
            ->assertSessionHasNoErrors();

        $this->assertTrue(SplitAssignments::isSplit($this->form->refresh()));
        $this->assertSame(2, $this->form->assignments()->count());
        $this->assertSame([
            $this->itemIds[0] => $this->first->id,
            $this->itemIds[1] => $this->second->id,
        ], EvaluationItemAssignment::query()->orderBy('item_id')->pluck('evaluator_id', 'item_id')->all());
    }

    public function test_empty_criteria_assign_all_active_items(): void
    {
        $this->buildForm(split: false);
        $this->form->assignments()->where('evaluator_id', $this->second->id)->delete();
        $this->form->items()->create(['name' => 'Disabled criterion', 'weight' => 10, 'status' => 'disabled']);

        $this->actingAs($this->first)->put($this->updateUrl(), [
            'target_ids' => $this->targetIds(),
            'split_evaluators' => 1,
            'split_rows' => [$this->subject->id => [$this->first->id => 1]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(
            array_fill_keys($this->itemIds, $this->first->id),
            EvaluationItemAssignment::query()->orderBy('item_id')->pluck('evaluator_id', 'item_id')->all()
        );
    }

    public function test_overlap_rolls_back_the_setting_assignments_and_notifications(): void
    {
        $this->buildForm(split: false);
        $this->form->assignments()->each(fn ($assignment) => $assignment->delete());

        $this->actingAs($this->first)->post($this->storeUrl(), [
            'evaluator_ids' => [$this->first->id, $this->second->id],
            'target_ids' => $this->targetIds(),
            'split_evaluators' => 1,
        ] + $this->splitInput([
            $this->first->id => [],
            $this->second->id => [$this->itemIds[0]],
        ]))->assertSessionHasErrors(['split_items' => __('evaluation.split.overlap', [
            'item' => 'Criterion 1', 'target' => $this->subject->name,
            'evaluators' => $this->first->name.', '.$this->second->name,
        ])])->assertSessionHasInput('split_evaluators', 1);

        $this->assertFalse(SplitAssignments::isSplit($this->form->refresh()));
        $this->assertDatabaseCount('evaluation_assignments', 0);
        $this->assertDatabaseCount('evaluation_item_assignments', 0);
        $this->assertDatabaseMissing('notifications', ['type' => 'evaluation_assigned']);
        $this->assertDatabaseMissing('notifications', ['type' => 'evaluation_part_assigned']);
    }

    public function test_uncovered_criterion_rolls_back_an_update(): void
    {
        $this->buildForm(split: false);
        $assignment = $this->form->assignments()->where('evaluator_id', $this->first->id)->sole();
        $originalTargetIds = $this->targetIds();
        $otherSubject = User::factory()->create(['school_id' => $this->form->school_id]);
        $otherTarget = $this->form->targets()->create(['target_type' => 'user', 'target_id' => $otherSubject->id]);

        $this->actingAs($this->first)->put($this->updateUrl(), [
            'target_ids' => [$otherTarget->id],
            'split_evaluators' => 1,
            'split_rows' => [$otherSubject->id => [$this->first->id => 1]],
            'split_items' => [$otherSubject->id => [$this->first->id => [$this->itemIds[0]]]],
        ])->assertSessionHasErrors(['split_items' => __('evaluation.split.uncovered', [
            'item' => 'Criterion 2', 'target' => $otherSubject->name,
        ])]);

        $this->assertFalse(SplitAssignments::isSplit($this->form->refresh()));
        $this->assertSame($originalTargetIds, $assignment->targets()->pluck('evaluation_targets.id')->all());
        $this->assertDatabaseCount('evaluation_item_assignments', 0);
    }

    public function test_evaluators_page_only_shows_split_controls_inside_the_assignment_modal(): void
    {
        $this->buildForm();
        $response = $this->actingAs($this->first)->get(route('admin.evaluations.evaluators.index', $this->form->id))
            ->assertOk()->assertSee(__('evaluation.split.toggle'))->assertSee('Criterion 2')
            ->assertDontSee('/evaluators/split', false)->assertDontSee('/evaluators/parts/', false);

        $page = new \DOMDocument();
        @$page->loadHTML($response->getContent());
        $xpath = new \DOMXPath($page);
        $this->assertSame(1, $xpath->query('//*[@id="ev-evaluator-modal"]//input[@type="checkbox" and @name="split_evaluators"]')->length);
        $this->assertSame(1, $xpath->query('//input[@type="checkbox" and @name="split_evaluators"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="ev-evaluator-modal"]//table[@id="ev-split-table"]')->length);

        $this->start($this->first)->delete();
        $response = $this->get(route('admin.evaluations.evaluators.index', $this->form->id))
            ->assertOk()->assertSee(__('evaluation.split.toggle_locked'));
        $lockedPage = new \DOMDocument();
        @$lockedPage->loadHTML($response->getContent());
        $xpath = new \DOMXPath($lockedPage);
        $this->assertSame(1, $xpath->query('//*[@id="split-evaluators"][@checked and @disabled]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="ev-evaluator-modal"]//input[@type="hidden" and @name="split_evaluators" and @value="1"]')->length);
    }

    public function test_split_parts_share_an_evaluation_and_combine_scores_when_all_are_submitted(): void
    {
        $this->buildForm(settings: ['allow_subject_view_results' => true], weighted: true);
        $this->assignParts();
        $evaluation = $this->start($this->first);
        $this->assertNull($evaluation->evaluator_id);
        $this->assertSame($evaluation->id, $this->start($this->second)->id);
        $this->assertDatabaseCount('evaluations', 1);

        [$indicatorA, $secondIndicatorA, $indicatorB] = $this->indicatorIds;
        [$low, $high] = $this->levelIds;
        $show = route('admin.evaluations.execute.show', $evaluation->id);
        $draft = route('admin.evaluations.execute.draft', $evaluation->id);
        $submit = route('admin.evaluations.execute.submit', $evaluation->id);
        $this->actingAs($this->first)->get($show)->assertOk()->assertSee('name="indicators['.$indicatorA.']"', false)
            ->assertDontSee('name="indicators['.$indicatorB.']"', false)
            ->assertSee(__('evaluation.split.assignee', ['name' => $this->second->name]));
        $this->get($show)->assertSee(__('evaluation.split.progress', ['submitted' => 0, 'total' => 2]));
        $this->actingAs($this->subject)->get($show)->assertRedirect(route('admin.my-evaluations.index'));
        $this->actingAs($this->first)->post($draft, ['indicators' => [$indicatorA => $high, $secondIndicatorA => $low, $indicatorB => $high]])
            ->assertRedirect($show)->assertSessionHasNoErrors();
        $this->assertSame([$indicatorA, $secondIndicatorA], $evaluation->responses()->orderBy('indicator_id')->pluck('indicator_id')->all());

        $this->actingAs($this->first)->post($submit, ['indicators' => [$indicatorA => $high, $secondIndicatorA => $low, $indicatorB => $high]])
            ->assertRedirect($show)->assertSessionHasNoErrors();
        $evaluation->refresh();
        $this->assertSame(EvaluationStatus::Draft, $evaluation->status);
        $this->assertNull($evaluation->submitted_at);
        $this->assertSame(17.5, (float) $evaluation->total_score);
        $this->assertSame([$indicatorA, $secondIndicatorA], $evaluation->responses()->orderBy('indicator_id')->pluck('indicator_id')->all());
        $this->assertProgress(1, 2);
        $this->assertDatabaseMissing('notifications', ['type' => 'evaluation_result']);
        $this->assertSame(['completed'], $evaluation->responses()->distinct()->pluck('item_status')->all());

        $this->post($draft, ['indicators' => [$indicatorA => $high, $indicatorB => $high]])->assertSessionHasErrors('items');
        $this->post($submit, ['indicators' => [$indicatorA => $high]])->assertSessionHasErrors('items');
        $this->put($this->updateUrl(), ['target_ids' => $this->targetIds()] + $this->splitInput([
            $this->first->id => [$this->itemIds[1]],
            $this->second->id => [$this->itemIds[0]],
        ]))->assertSessionHasErrors(['split_items' => __('evaluation.split.assignment_locked')]);
        $assignment = $this->form->assignments()->where('evaluator_id', $this->first->id)->firstOrFail();
        $this->delete(route('admin.evaluations.evaluators.destroy', [$this->form->id, $assignment->id]))
            ->assertSessionHasErrors('parts');
        $this->get(route('admin.evaluations.subjects', $this->form->id))->assertOk()
            ->assertSee(__('evaluation.split.progress', ['submitted' => 1, 'total' => 2]))
            ->assertSee(__('evaluation.split.status.submitted'));

        $this->actingAs($this->second)->post($submit, ['indicators' => [$indicatorA => $high, $indicatorB => $high]])
            ->assertRedirect($show)->assertSessionHasNoErrors();
        $evaluation->refresh();
        $this->assertSame(EvaluationStatus::Completed, $evaluation->status);
        $this->assertNotNull($evaluation->submitted_at);
        $this->assertProgress(2, 2);
        $this->assertSame(97.5, (float) $evaluation->total_score);
        $this->assertSame(100.0, (float) $evaluation->max_score);
        $this->assertDatabaseHas('notifications', ['type' => 'evaluation_result', 'user_id' => $this->subject->id]);
        $this->actingAs($this->subject)->get($show)->assertOk()->assertDontSee('id="ex-form"', false);
    }

    public function test_split_defaults_go_to_the_first_assigned_evaluator(): void
    {
        $this->buildForm();
        $this->actingAs($this->second)->get(route('admin.evaluations.execute.start', [$this->form->id, $this->subject->id]))
            ->assertSessionHasErrors('subject');
        $this->assertDatabaseCount('evaluations', 0);

        $evaluation = $this->start($this->first);
        $this->assertProgress(0, 1);
        $this->assertSame([$this->first->id], EvaluationItemAssignment::query()->distinct()->pluck('evaluator_id')->all());
        $this->actingAs($this->second)->get(route('admin.evaluations.execute.show', $evaluation->id))
            ->assertRedirect(route('admin.my-evaluations.index'));
    }

    public function test_percentage_parts_wait_for_approval_and_review_and_reopen_reset_all_parts(): void
    {
        $this->buildForm(type: 'percentage', settings: ['require_approval' => true, 'notify_on_submit' => true], evidenceRequired: true);
        $this->assignParts();
        $evaluation = $this->start($this->first);
        $submit = route('admin.evaluations.execute.submit', $evaluation->id);
        $evidence = route('admin.evaluations.execute.evidence.store', $evaluation->id);
        $upload = ['type' => 'link', 'item_id' => $this->itemIds[1], 'url' => 'https://example.test/evidence'];
        $this->post($evidence, $upload)->assertSessionHasErrors('evidence');
        $this->post($submit, ['items' => [$this->itemIds[1] => 100]])->assertSessionHasErrors('submit');
        $this->post($submit, ['items' => [$this->itemIds[0] => 50]])->assertSessionHasNoErrors();
        $this->assertSame(EvaluationStatus::Draft, $evaluation->refresh()->status);
        $this->assertSame(['pending_review'], $evaluation->responses()->pluck('item_status')->all());
        $this->assertDatabaseMissing('notifications', ['type' => 'evaluation_submitted']);
        $this->actingAs($this->second)->post($submit, ['items' => [$this->itemIds[1] => 90]])->assertSessionHasErrors('submit');
        $this->post($evidence, $upload)->assertSessionHasNoErrors();
        $this->post($submit, ['items' => [$this->itemIds[1] => 90]])->assertSessionHasNoErrors();

        $this->assertSame(74.0, (float) $evaluation->refresh()->total_score);
        $this->assertSame(EvaluationStatus::PendingApproval, $evaluation->status);
        $this->assertDatabaseHas('notifications', ['type' => 'evaluation_submitted', 'user_id' => $this->first->id]);
        $progress = __('evaluation.split.progress', ['submitted' => 2, 'total' => 2]);
        $this->actingAs($this->first)->get(route('admin.evaluations.approvals.index'))
            ->assertOk()->assertSee($progress)->assertSee($this->second->name);
        $this->get(route('admin.evaluations.approvals.show', $evaluation->id))
            ->assertOk()->assertSee($progress)->assertSee($this->second->name);

        $this->post(route('admin.evaluations.approvals.review', $evaluation->id), ['review_notes' => 'Review the scoring.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EvaluationStatus::NeedsReview, $evaluation->refresh()->status);
        $this->assertProgress(0, 2);
        $this->assertSame(['draft'], $evaluation->responses()->distinct()->pluck('item_status')->all());
        $this->post(route('admin.evaluations.approvals.approve', $evaluation->id))->assertSessionHasErrors('approval');
        $this->actingAs($this->second)->get(route('admin.evaluations.execute.show', $evaluation->id))->assertOk()->assertSee('Review the scoring.');

        $this->actingAs($this->first)->post(route('admin.evaluations.approvals.cancel-review', $evaluation->id))
            ->assertSessionHasNoErrors();
        $this->assertProgress(2, 2);
        $this->post(route('admin.evaluations.approvals.approve', $evaluation->id))->assertSessionHasNoErrors();
        $this->assertSame(EvaluationStatus::Approved, $evaluation->refresh()->status);
        $this->assertSame(['approved'], $evaluation->responses()->distinct()->pluck('item_status')->all());
        $this->assertEqualsCanonicalizing([$this->first->id, $this->second->id],
            Notification::where('type', 'evaluation_approved')->pluck('user_id')->all());
        $this->get(route('admin.evaluations.approvals.index', ['has_pending_review' => 1]))
            ->assertOk()->assertViewHas('stats', fn ($stats) => $stats['items_pending_review'] === 0)
            ->assertViewHas('evaluations', fn ($evaluations) => $evaluations->total() === 0);

        $this->post(route('admin.evaluations.approvals.reopen', $evaluation->id))->assertSessionHasNoErrors();
        $this->assertSame(EvaluationStatus::Draft, $evaluation->refresh()->status);
        $this->assertProgress(0, 2);
        $this->assertSame(['draft'], $evaluation->responses()->distinct()->pluck('item_status')->all());
    }

    public function test_unsplit_evaluators_get_independent_evaluations_and_toggle_is_refused_after_start(): void
    {
        $this->buildForm(split: false);
        $toggle = $this->updateUrl();
        $input = ['target_ids' => $this->targetIds()];
        $this->actingAs($this->first)->put($toggle, $input + ['split_evaluators' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(SplitAssignments::isSplit($this->form->refresh()));
        $this->put($toggle, $input + ['split_evaluators' => 0])->assertSessionHasNoErrors();

        $firstEval = $this->start($this->first);
        $secondEval = $this->start($this->second);
        $this->assertNotSame($firstEval->id, $secondEval->id);
        $this->assertSame($this->first->id, $firstEval->evaluator_id);
        $this->assertSame($this->second->id, $secondEval->evaluator_id);
        $this->assertDatabaseCount('evaluations', 2);

        $this->put($toggle, $input + ['split_evaluators' => 1])->assertSessionHasErrors('split_evaluators');
        $this->assertFalse(SplitAssignments::isSplit($this->form->refresh()));
        $this->actingAs($this->first)->post(route('admin.evaluations.execute.submit', $firstEval->id), [
            'indicators' => array_fill_keys($this->indicatorIds, $this->levelIds[1]),
        ])->assertSessionHasNoErrors();

        $this->assertSame(EvaluationStatus::Completed, $firstEval->refresh()->status);
        $this->assertSame(80.0, (float) $firstEval->total_score);
        $this->assertSame(EvaluationStatus::Draft, $secondEval->refresh()->status);
        $this->assertDatabaseCount('evaluation_item_assignments', 0);
    }

    public function test_unsplit_legacy_snapshot_uses_level_values_and_equal_indicator_shares(): void
    {
        $this->buildForm(split: false, weighted: true);
        $evaluation = $this->start($this->first);
        $payload = $evaluation->snapshot->payload;
        unset($payload['form']['manual_level_percentages']);
        foreach ($payload['levels'] as &$level) {
            unset($level['percentage']);
        }
        unset($level);
        $evaluation->snapshot->update(['payload' => $payload]);

        [$full, $half, $other] = $this->indicatorIds;
        [$low, $high] = $this->levelIds;
        $this->post(route('admin.evaluations.execute.submit', $evaluation->id), [
            'indicators' => [$full => $high, $half => $low, $other => $high],
        ])->assertSessionHasNoErrors();

        $this->assertSame(EvaluationStatus::Completed, $evaluation->refresh()->status);
        $this->assertSame(95.0, (float) $evaluation->total_score);
        $this->assertSame(100.0, (float) $evaluation->max_score);
    }

    public function test_split_evidence_requires_ownership_of_the_snapshot_node_and_an_unsubmitted_part(): void
    {
        $this->buildForm();
        $this->assignParts();
        $evaluation = $this->start($this->first);
        [$itemA, $itemB] = $this->itemIds;
        [$indicatorA, $indicatorB] = $this->indicatorIds;
        $store = route('admin.evaluations.execute.evidence.store', $evaluation->id);
        $link = ['type' => 'link', 'url' => 'https://example.test/evidence'];

        foreach ([['item_id' => $itemB], ['indicator_id' => $indicatorB], ['item_id' => $itemA, 'indicator_id' => $indicatorB]] as $node) {
            $this->post($store, $link + $node)->assertSessionHasErrors('evidence');
        }
        $this->assertDatabaseCount('evaluation_evidences', 0);

        $this->actingAs($this->second)->post($store, $link + ['indicator_id' => $indicatorB])->assertSessionHasNoErrors();
        $otherEvidence = $evaluation->evidences()->sole();
        $this->assertSame($itemB, (int) $otherEvidence->item_id);
        $this->actingAs($this->first)->delete(route('admin.evaluations.execute.evidence.destroy', [$evaluation->id, $otherEvidence->id]))
            ->assertSessionHasErrors('evidence');

        $this->post($store, $link + ['indicator_id' => $indicatorA])->assertSessionHasNoErrors();
        $evidence = $evaluation->evidences()->where('item_id', $itemA)->sole();
        $destroy = route('admin.evaluations.execute.evidence.destroy', [$evaluation->id, $evidence->id]);
        $this->delete($destroy)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('evaluation_evidences', ['id' => $evidence->id]);

        Storage::fake('public');
        $this->post($store, ['type' => 'file', 'indicator_id' => $indicatorA, 'file' => UploadedFile::fake()->create('evidence.pdf')])
            ->assertSessionHasNoErrors();
        $evidence = $evaluation->evidences()->where('item_id', $itemA)->sole();
        $evidence->forceFill(['status' => 'pending_approval'])->save();
        $reviewUrl = route('admin.evidence.approve', $evidence->id);
        $this->get(route('admin.evaluations.execute.show', $evaluation->id))
            ->assertOk()->assertSee($reviewUrl);
        $this->post(route('admin.evaluations.execute.submit', $evaluation->id), [
            'indicators' => [$indicatorA => $this->levelIds[1]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(EvaluationStatus::Draft, $evaluation->refresh()->status);
        $this->post($store, $link + ['item_id' => $itemA])->assertSessionHasErrors('items');
        $this->delete(route('admin.evaluations.execute.evidence.destroy', [$evaluation->id, $evidence->id]))
            ->assertSessionHasErrors('items');
        $this->delete(route('admin.files.destroy', $evidence->file_id))->assertForbidden();
        Storage::disk('public')->assertExists($evidence->file->path);
        $this->actingAs($this->subject)->post($reviewUrl)->assertForbidden();
        $this->actingAs($this->createSuperAdmin())->post($reviewUrl)
            ->assertRedirect(route('admin.evaluations.execute.show', $evaluation->id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('evaluation_evidences', ['id' => $evidence->id, 'status' => 'approved']);
        $this->assertDatabaseCount('evaluation_evidences', 2);
    }

    public function test_split_assignment_removal_and_target_drop_redistribute_only_unsubmitted_parts(): void
    {
        $this->buildForm(type: 'percentage');
        $this->assignParts();
        $evaluation = $this->start($this->first);
        $assignments = $this->form->assignments()->get()->keyBy('evaluator_id');
        $first = $assignments[$this->first->id];
        $second = $assignments[$this->second->id];
        $firstMap = EvaluationItemAssignment::where('item_id', $this->itemIds[0])->sole();
        $secondMap = EvaluationItemAssignment::where('item_id', $this->itemIds[1])->sole();
        $actions = app(AssignEvaluators::class);

        $this->post(route('admin.evaluations.execute.submit', $evaluation->id), [
            'items' => [$this->itemIds[0] => 100],
        ])->assertSessionHasNoErrors();
        app()->setLocale('ar');
        try {
            $actions->assign($this->form, $this->first->id, [], $this->first->id);
            $this->fail('Removing a submitted target should fail.');
        } catch (ValidationException $exception) {
            $this->assertSame(['لا يمكن إلغاء تكليف المقيّم لهذا المستهدف لأن المقيّم سلّم جزءًا من التقييم.'], $exception->errors()['parts']);
        }
        $this->assertSame(1, $first->targets()->count());
        $this->delete(route('admin.evaluations.targets.destroy', [$this->form->id, $first->targets()->sole()->id]))
            ->assertSessionHasErrors('target');
        $this->delete(route('admin.evaluations.evaluators.destroy', [$this->form->id, $first->id]))
            ->assertSessionHasErrors('parts');
        $this->assertNotNull($firstMap->refresh()->submitted_at);

        $targetId = $second->targets()->firstOrFail()->id;
        $actions->assign($this->form, $this->second->id, [], $this->first->id);
        $this->assertSame($this->first->id, $secondMap->refresh()->evaluator_id);
        $actions->assign($this->form, $this->second->id, [$targetId], $this->first->id);
        $this->assignParts();
        $this->delete(route('admin.evaluations.evaluators.destroy', [$this->form->id, $second->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame($this->first->id, $secondMap->refresh()->evaluator_id);
        $this->assertNull($secondMap->submitted_at);
        $this->assertNotNull($firstMap->refresh()->submitted_at);
    }

    public function test_split_defaults_progress_and_reports_use_only_frozen_active_criteria(): void
    {
        $this->buildForm(type: 'percentage', settings: ['allow_subject_view_results' => true]);
        $this->assignParts();
        $evaluation = $this->start($this->first);
        $this->form->items()->whereKey($this->itemIds[0])->update(['status' => 'disabled']);
        EvaluationItemAssignment::where('item_id', $this->itemIds[1])->delete();
        $newItem = $this->form->items()->create(['name' => 'Added after publishing', 'weight' => 10]);
        EvaluationItemAssignment::create([
            'form_id' => $this->form->id,
            'subject_id' => $this->subject->id,
            'item_id' => $newItem->id,
            'evaluator_id' => $this->second->id,
        ]);

        $this->assertProgress(0, 1);
        $this->assertDatabaseHas('evaluation_item_assignments', [
            'item_id' => $this->itemIds[1], 'evaluator_id' => $this->first->id,
        ]);
        $this->actingAs($this->second)->get(route('admin.evaluations.execute.show', $evaluation->id))
            ->assertRedirect(route('admin.my-evaluations.index'));
        $this->actingAs($this->first)->post(route('admin.evaluations.execute.submit', $evaluation->id), [
            'items' => [$this->itemIds[0] => 100, $this->itemIds[1] => 100, $newItem->id => 100],
        ])->assertSessionHasNoErrors();
        $this->assertSame(EvaluationStatus::Completed, $evaluation->refresh()->status);
        $this->assertProgress(1, 1);
        $this->assertDatabaseMissing('evaluation_responses', ['item_id' => $newItem->id]);
        $reports = app(ReportAggregator::class);
        $this->assertSame(1, $reports->detailedQuery($this->form->school_id, ['supervisor' => $this->first->id])->count());
        $this->assertSame(0, $reports->detailedQuery($this->form->school_id, ['supervisor' => $this->second->id])->count());
    }

    public function test_split_reports_count_one_evaluation_and_include_both_part_evaluators(): void
    {
        $this->buildForm(type: 'percentage', settings: ['allow_subject_view_results' => true]);
        $this->form->update(['links_to_job_performance' => true]);
        $this->assignParts();
        $evaluation = $this->start($this->first);
        $submit = route('admin.evaluations.execute.submit', $evaluation->id);
        $this->post($submit, ['items' => [$this->itemIds[0] => 100]])->assertSessionHasNoErrors();
        $this->get(route('admin.my-evaluations.index'))
            ->assertOk()->assertViewHas('required', fn ($rows) => $rows[0]['done'] === 1);
        $this->actingAs($this->second)->post($submit, ['items' => [$this->itemIds[1] => 100]])->assertSessionHasNoErrors();

        $names = $this->first->name.'، '.$this->second->name;
        $schoolId = $this->form->school_id;
        $reports = app(ReportAggregator::class);
        $filters = ['supervisor' => $this->second->id];
        $summary = $reports->supervisorSummary($schoolId, $filters)->sole();
        $this->assertSame(1, $summary['evaluations']);
        $this->assertSame($names, $summary['supervisor_name']);
        $this->assertSame($names, $reports->detailedRows($reports->detailedQuery($schoolId, $filters)->get())->sole()['supervisor']);
        $teacher = $reports->teacherSummary($schoolId, ['evaluator' => $this->second->id])->sole();
        $this->assertSame(1, $teacher['evaluations']);
        $this->assertSame($names, $teacher['evaluator']);
        $this->assertEqualsCanonicalizing([$this->first->id, $this->second->id], $reports->evaluatorOptions($schoolId)->modelKeys());

        $this->get(route('admin.job-performance.show', $this->subject->id))->assertOk()
            ->assertViewHas('detail', fn ($rows) => count($rows) === 1 && $rows[0]['evaluator'] === $names);
        $this->actingAs($this->subject)->get(route('admin.my-evaluations.index'))->assertOk()->assertSee($names);
    }

    public function test_rejecting_a_split_evaluation_clears_the_pending_review_queue(): void
    {
        $this->buildForm(type: 'percentage', settings: ['require_approval' => true]);
        $this->assignParts();
        $evaluation = $this->start($this->first);
        $submit = route('admin.evaluations.execute.submit', $evaluation->id);
        $queue = route('admin.evaluations.approvals.index', ['has_pending_review' => 1]);
        $this->post($submit, ['items' => [$this->itemIds[0] => 100]])->assertSessionHasNoErrors();
        $this->get($queue)->assertOk()->assertViewHas('stats', fn ($stats) => $stats['items_pending_review'] === 0);
        $this->actingAs($this->second)->post($submit, ['items' => [$this->itemIds[1] => 100]])->assertSessionHasNoErrors();
        $this->get($queue)->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['items_pending_review'] === 2)
            ->assertViewHas('evaluations', fn ($evaluations) => $evaluations->total() === 1);

        $this->post(route('admin.evaluations.approvals.reject', $evaluation->id), ['rejection_reason' => 'Revise the evaluation.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EvaluationStatus::Rejected, $evaluation->refresh()->status);
        $this->assertSame(['rejected'], $evaluation->responses()->distinct()->pluck('item_status')->all());
        $this->get($queue)->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['items_pending_review'] === 0)
            ->assertViewHas('evaluations', fn ($evaluations) => $evaluations->total() === 0);
    }

    public function test_split_management_and_execution_are_scoped_to_the_active_school(): void
    {
        $this->buildForm();
        $this->assignParts();
        $evaluation = $this->start($this->first);
        $otherSchool = School::factory()->create();
        $otherAdmin = User::factory()->create(['school_id' => $otherSchool->id]);
        $otherAdmin->roles()->attach(Role::where('slug', 'school-admin')->firstOrFail());

        $this->actingAs($otherAdmin)->put($this->updateUrl(), ['target_ids' => $this->targetIds()] + $this->parts())
            ->assertRedirect(route('admin.evaluations.index'));
        $this->post($this->storeUrl(), [
            'evaluator_ids' => [$this->first->id],
            'target_ids' => $this->targetIds(),
            'split_evaluators' => 0,
        ])->assertRedirect(route('admin.evaluations.index'));
        $this->get(route('admin.evaluations.execute.show', $evaluation->id))->assertForbidden();
        $this->post(route('admin.evaluations.execute.draft', $evaluation->id))->assertForbidden();
    }

    public function test_role_based_shared_mode_keeps_its_existing_start_and_write_path(): void
    {
        $this->buildForm();
        $this->form->update(['shared_mode' => true]);
        $this->actingAs($this->first)->get(route('admin.evaluations.evaluators.index', $this->form->id))
            ->assertOk()->assertDontSee(__('evaluation.split.toggle'));
        $this->put($this->updateUrl(), ['target_ids' => $this->targetIds(), 'split_evaluators' => 0])
            ->assertSessionHasErrors(['split_evaluators' => __('evaluation.split.unavailable')]);
        $evaluation = $this->start($this->first);
        $this->assertSame($evaluation->id, $this->start($this->second)->id);
        $this->post(route('admin.evaluations.execute.draft', $evaluation->id), [
            'indicators' => [$this->indicatorIds[1] => $this->levelIds[1]],
        ])->assertSessionHasNoErrors();
        $this->assertSame($this->second->id, $evaluation->responses()->firstOrFail()->filled_by);
        $this->assertDatabaseCount('evaluation_item_assignments', 0);
    }
}
