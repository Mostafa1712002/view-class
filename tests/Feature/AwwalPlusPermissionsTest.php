<?php

namespace Tests\Feature;

use App\Models\BankQuestion;
use App\Models\EducationalCompany;
use App\Models\Permission;
use App\Models\QuestionBank;
use App\Models\QuestionImportBatch;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Modules\QuestionBankCore\Models\Passage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AwwalPlusPermissionsTest extends TestCase
{
    public function refreshDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        foreach (glob(database_path('migrations/*.php')) as $path) {
            try {
                (require $path)->up();
            } catch (\Throwable $e) {
                if (! str_contains($e->getMessage(), 'MODIFY')) {
                    throw $e;
                }
            }
        }

        // Mirror the final status constraint from the MySQL-only widening migration.
        Schema::table('bank_questions', fn (Blueprint $table) => $table
            ->enum('status', BankQuestion::STATUSES)->default('approved')->change());
    }

    public function test_school_without_permission_cannot_write_to_or_manage_owner_bank(): void
    {
        $admin = $this->createSchoolAdmin();
        $this->grantQuestionPermissions($admin, ['create']);
        $bank = $this->bank(null, ['is_owner_bank' => true, 'visibility' => 'public']);
        $question = $this->question($bank, $admin);
        $before = $bank->fresh()->getAttributes();
        $payload = ['type' => 'essay', 'body_ar' => 'New question'];
        $bankRoutes = 'admin.question-banks.';
        $questionRoutes = $bankRoutes.'questions.';
        $this->actingAs($admin);

        $this->get(route($questionRoutes.'index', $bank))->assertOk()
            ->assertDontSee(route($questionRoutes.'create', $bank))
            ->assertDontSee(route($questionRoutes.'edit', [$bank, $question]));
        $this->get(route($questionRoutes.'create', $bank))->assertForbidden();
        $this->post(route($questionRoutes.'store', $bank), $payload)->assertForbidden();
        $this->post(route($questionRoutes.'duplicate', [$bank, $question]))->assertForbidden();
        $this->put(route($questionRoutes.'update', [$bank, $question]), $payload)->assertForbidden();
        $this->delete(route($questionRoutes.'destroy', [$bank, $question]))->assertForbidden();
        $this->get(route($questionRoutes.'import.form', $bank))->assertForbidden();
        $this->post(route('admin.qb.questions.store'), ['question_bank_id' => $bank->id] + $payload)->assertForbidden();

        $this->get(route($bankRoutes.'edit', $bank))->assertForbidden();
        $this->put(route($bankRoutes.'update', $bank), ['visibility' => 'private'])->assertForbidden();
        $this->delete(route($bankRoutes.'destroy', $bank))->assertForbidden();
        $this->post(route($bankRoutes.'approve', $bank))->assertForbidden();
        $this->post(route($bankRoutes.'copy-to-my-school', $bank))->assertForbidden();
        $this->assertSame($before, $bank->fresh()->getAttributes());
        $this->assertTrue($bank->fresh()->is_owner_bank);
        $this->assertSame(1, $bank->questions()->count());
    }

    public function test_allowed_school_can_add_owner_questions_and_edit_its_own(): void
    {
        $admin = $this->createSchoolAdmin(School::factory()->create(['can_add_awwal_plus' => true]));
        $this->grantQuestionPermissions($admin, ['create']);
        $super = $this->createSuperAdmin();
        $owner = $this->bank(null, ['is_owner_bank' => true, 'visibility' => 'public']);
        $program = $this->bank(null, ['is_owner_bank' => true, 'visibility' => 'public', 'category_type' => 'special_program']);
        $superQuestion = $this->question($owner, $super);
        $payload = ['type' => 'essay', 'body_ar' => 'School question'];
        $routes = 'admin.question-banks.questions.';

        $this->actingAs($admin)->post(route($routes.'store', $owner), $payload)
            ->assertRedirect(route($routes.'index', $owner));
        $ownQuestion = $owner->questions()->where('created_by', $admin->id)->sole();
        $this->assertSame('School question', $ownQuestion->body_ar);
        $this->put(route($routes.'update', [$owner, $superQuestion]), $payload)->assertForbidden();
        $this->put(route($routes.'update', [$owner, $ownQuestion]), ['body_ar' => 'Edited question'] + $payload)->assertRedirect();
        $this->assertSame('Edited question', $ownQuestion->fresh()->body_ar);
        $this->post(route($routes.'store', $program), $payload)->assertForbidden();
        $this->post(route('admin.qb.questions.store'), ['question_bank_id' => $owner->id] + $payload)->assertRedirect();
    }

    public function test_passage_child_writes_require_the_relevant_owner_bank_permissions(): void
    {
        $school = School::factory()->create();
        $admin = $this->createSchoolAdmin($school);
        $this->grantQuestionPermissions($admin, ['create', 'edit', 'delete']);
        $super = $this->createSuperAdmin();
        $owner = $this->bank(null, ['is_owner_bank' => true, 'visibility' => 'public']);
        $passage = Passage::create(['question_bank_id' => $owner->id, 'passage_text' => 'Passage', 'created_by' => $admin->id]);
        $child = $this->question($owner, $super, ['passage_id' => $passage->id]);
        $passage->questions()->attach($child);
        $routes = 'admin.qb.passages.';
        $this->actingAs($admin)->get(route($routes.'show', $passage))->assertOk()
            ->assertDontSee(route($routes.'edit', $passage))
            ->assertDontSee(route($routes.'questions.create', $passage));
        $this->get(route($routes.'index'))->assertOk()->assertDontSee('action="'.route($routes.'destroy', $passage).'"', false);
        $this->post(route($routes.'questions.store', $passage), ['type' => 'essay', 'body_ar' => 'Child question'])->assertForbidden();

        $school->update(['can_add_awwal_plus' => true]);
        $this->post(route($routes.'questions.store', $passage), ['type' => 'essay', 'body_ar' => 'Child question'])->assertRedirect();
        $this->delete(route($routes.'questions.detach', [$passage, $child]))->assertForbidden();
        $this->delete(route($routes.'destroy', $passage))->assertForbidden();
        $this->assertSame(2, $passage->questions()->count());
        $this->assertEquals($passage->id, $child->fresh()->passage_id);
    }

    public function test_import_confirmation_rechecks_the_school_flag(): void
    {
        $school = School::factory()->create(['can_add_awwal_plus' => true]);
        $admin = $this->createSchoolAdmin($school);
        $this->grantQuestionPermissions($admin, ['import']);
        $owner = $this->bank(null, ['is_owner_bank' => true, 'visibility' => 'public']);
        $batch = QuestionImportBatch::create([
            'question_bank_id' => $owner->id,
            'school_id' => $school->id,
            'import_type' => 'questions',
            'original_filename' => 'questions.xlsx',
            'status' => 'previewed',
            'created_by' => $admin->id,
            'preview_data' => [['status' => 'valid', 'type' => 'essay', 'body_ar' => 'Imported question']],
        ]);

        $school->update(['can_add_awwal_plus' => false]);
        $this->actingAs($admin)->post(route('admin.qb.import.confirm', $batch))->assertForbidden();
        $this->get(route('admin.qb.import.errors', $batch))->assertForbidden();
        $this->get(route('admin.question-banks.questions.import.template', $owner))->assertForbidden();
        $this->assertSame('previewed', $batch->fresh()->status);
        $this->assertSame(0, $owner->questions()->count());

        $school->update(['can_add_awwal_plus' => true]);
        $this->post(route('admin.qb.import.confirm', $batch))->assertOk();
        $this->assertEquals($admin->id, $owner->questions()->sole()->created_by);
    }

    public function test_public_banks_cross_company_boundaries_but_respect_explicit_shares(): void
    {
        $schoolA = School::factory()->create(['educational_company_id' => EducationalCompany::create(['name_ar' => 'Company A', 'name_en' => 'Company A'])->id]);
        $schoolB = School::factory()->create(['educational_company_id' => EducationalCompany::create(['name_ar' => 'Company B', 'name_en' => 'Company B'])->id]);
        $schoolC = School::factory()->create();
        $admin = $this->createSchoolAdmin($schoolB);
        $private = $this->bank($schoolA, ['name_ar' => 'Private bank outside scope']);
        $public = $this->bank($schoolA, ['name_ar' => 'Public bank across companies', 'visibility' => 'public']);
        $shared = $this->bank($schoolA, ['name_ar' => 'Public bank with restricted shares', 'visibility' => 'public']);
        $shared->sharedSchools()->attach($schoolC);
        $this->question($private, $admin, ['body_ar' => 'Private question outside scope']);
        $this->question($public, $admin, ['body_ar' => 'Visible public question']);
        $this->question($shared, $admin, ['body_ar' => 'Question with restricted shares']);

        $this->actingAs($admin)->get(route('admin.question-banks.index'))->assertOk()->assertSee($public->name_ar)
            ->assertDontSee($private->name_ar)->assertDontSee($shared->name_ar);
        $this->get(route('admin.question-banks.questions.index', $private))->assertNotFound();
        $this->get(route('admin.question-banks.questions.index', $public))->assertOk();
        $this->get(route('admin.question-banks.questions.index', $shared))->assertNotFound();
        $this->get(route('admin.qb.questions.index'))->assertOk()->assertSee('Visible public question')
            ->assertDontSee('Private question outside scope')->assertDontSee('Question with restricted shares');
    }

    public function test_only_super_admin_can_save_permissions_and_unselected_flags_are_cleared(): void
    {
        $school = School::factory()->create();
        $previous = School::factory()->create(['can_add_awwal_plus' => true]);
        $admin = $this->createSchoolAdmin($previous);
        $admin->update(['is_awwal_plus_reviewer' => true]);
        $teacher = $this->createTeacher($school);
        $super = $this->createSuperAdmin();
        $routes = 'admin.question-banks.awwal-plus-settings';

        $this->actingAs($admin)->get(route($routes))->assertForbidden();
        $this->put(route($routes.'.schools'), ['school_ids' => [$school->id]])->assertForbidden();
        $this->put(route($routes.'.reviewers'), ['reviewer_ids' => [$teacher->id]])->assertForbidden();

        $this->actingAs($super)->get(route($routes))->assertOk()->assertSee($school->name)->assertSee($teacher->name);
        $this->put(route($routes.'.schools'), ['school_ids' => [$school->id]])->assertRedirect(route($routes));
        $this->put(route($routes.'.reviewers'), ['reviewer_ids' => [$teacher->id]])->assertRedirect(route($routes));

        $this->assertTrue($school->fresh()->can_add_awwal_plus);
        $this->assertFalse($previous->fresh()->can_add_awwal_plus);
        $this->assertTrue($teacher->fresh()->is_awwal_plus_reviewer);
        $this->assertFalse($admin->fresh()->is_awwal_plus_reviewer);
    }

    public function test_reviewers_can_preview_and_copy_school_questions_across_schools(): void
    {
        $teacher = $this->createTeacher();
        $sourceSchool = School::factory()->create();
        $source = $this->bank($sourceSchool);
        $owner = $this->bank(null, ['is_owner_bank' => true, 'visibility' => 'public']);
        $public = $this->bank($sourceSchool, ['visibility' => 'public']);
        $program = $this->bank(null, ['is_owner_bank' => true, 'visibility' => 'public', 'category_type' => 'special_program']);
        $super = $this->createSuperAdmin();
        $subject = Subject::create(['name' => 'Review subject', 'school_id' => $sourceSchool->id, 'is_active' => true]);
        $source->subjects()->attach($subject);
        $question = $this->question($source, $super, ['question_code' => 'RQ-1', 'grade_id' => 5, 'reviewed_by' => $super->id, 'reviewed_at' => now()]);
        $question->answers()->create(['answer_text' => 'Example answer', 'is_correct' => true]);
        $passage = Passage::create(['question_bank_id' => $source->id, 'passage_text' => 'Source passage']);
        $child = $this->question($source, $super, ['passage_id' => $passage->id]);
        $copyData = ['question_ids' => [$question->id], 'destination_bank_id' => $owner->id];
        $routes = 'admin.question-banks.owner-review';

        $this->actingAs($teacher)->get(route($routes))->assertForbidden();
        $this->get(route($routes.'.preview', $question))->assertForbidden();
        $this->post(route($routes.'.copy'), $copyData)->assertForbidden();
        $teacher->update(['is_awwal_plus_reviewer' => true]);
        $this->get(route($routes, ['school_id' => $sourceSchool->id, 'subject_id' => $subject->id, 'grade' => 5, 'type' => 'essay', 'visibility' => 'private', 'q' => 'RQ-1']))
            ->assertOk()->assertSee('RQ-1');
        $this->get(route($routes.'.preview', $question))->assertOk()->assertSee($question->body_ar);
        $this->post(route($routes.'.copy'), $copyData)->assertRedirect();
        $copy = $owner->questions()->sole();
        $this->assertEquals($question->id, $copy->copied_from_question_id);
        $this->assertEquals($teacher->id, $copy->created_by);
        $this->assertEquals('promoted', $copy->source);
        $this->assertEquals('approved', $copy->status);
        $this->assertSame('RQ-1', $copy->question_code);
        $this->assertNull($copy->reviewed_by);
        $this->assertNull($copy->reviewed_at);
        $this->assertSame('Example answer', $copy->answers()->sole()->answer_text);
        $this->assertEquals($super->id, $question->fresh()->reviewed_by);

        $this->get(route($routes, ['q' => 'RQ-1']))->assertOk()->assertSee(__('question_banks.awwal_plus_review.copied_badge'));
        $this->get(route($routes, ['copied' => 'not_copied', 'q' => 'RQ-1']))->assertOk()->assertDontSee($question->body_ar);
        $this->post(route($routes.'.copy'), $copyData)->assertRedirect()
            ->assertSessionHas('success', fn ($message) => str_contains($message, __('question_banks.awwal_plus_review.skipped_duplicates', ['dup' => 1])));
        $this->post(route($routes.'.copy'), ['destination_bank_id' => $public->id] + $copyData)->assertUnprocessable();
        $this->post(route($routes.'.copy'), ['destination_bank_id' => $program->id] + $copyData)->assertUnprocessable();
        $this->post(route($routes.'.copy'), ['question_ids' => [$child->id]] + $copyData)->assertRedirect()
            ->assertSessionHas('success', fn ($message) => str_contains($message, __('question_banks.awwal_plus_review.skipped_passages', ['passage' => 1])));
        $this->assertSame(1, $owner->questions()->count());
        $this->assertFalse($super->fresh()->is_awwal_plus_reviewer);
        $this->actingAs($super)->get(route($routes))->assertOk();
        $this->get(route($routes.'.preview', $copy))->assertNotFound();
    }

    private function grantQuestionPermissions(User $user, array $actions): void
    {
        $role = $user->roles()->firstOrFail();
        foreach ($actions as $action) {
            $slug = 'question_banks.'.$action;
            $permission = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'question_banks']);
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
    }

    private function bank(?School $school, array $attributes = []): QuestionBank
    {
        return QuestionBank::create($attributes + ['school_id' => $school?->id, 'name_ar' => 'Test bank', 'visibility' => 'private']);
    }

    private function question(QuestionBank $bank, User $creator, array $attributes = []): BankQuestion
    {
        return $bank->questions()->create($attributes + ['type' => 'essay', 'body_ar' => 'Question from another school', 'created_by' => $creator->id]);
    }
}
