<?php

namespace Tests\Feature;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\QuestionBank;
use App\Models\School;
use App\Models\Subject;

class QuestionBankTermTest extends AwwalPlusPermissionsTest
{
    private function term(School $school, string $name): AcademicTerm
    {
        $year = AcademicYear::create(['school_id' => $school->id, 'name' => '1447', 'start_date' => '2025-09-01', 'end_date' => '2026-06-30']);

        return AcademicTerm::create(['academic_year_id' => $year->id, 'name' => $name]);
    }

    public function test_term_select_replaces_category_and_future_settings_and_is_saved(): void
    {
        $school = School::factory()->create();
        $admin = $this->createSchoolAdmin($school);
        $mine = $this->term($school, 'الفصل الأول');
        $foreign = $this->term(School::factory()->create(), 'فصل غريب');
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $this->actingAs($admin);

        $this->get(route('admin.question-banks.create'))->assertOk()
            ->assertSee('name="semester_id"', false)->assertSee('الفصل الأول')->assertDontSee('فصل غريب')
            ->assertDontSee('name="category_type"', false)->assertDontSee('إعدادات الربط المستقبلي');
        $this->get(route('admin.question-banks.batch.create'))->assertOk()->assertSee('name="semester_id"', false);

        $base = ['visibility' => 'private', 'status' => 'active', 'subject_id' => $subject->id, 'grade_level' => 3];
        $this->post(route('admin.question-banks.store'), $base + ['semester_id' => $foreign->id])->assertSessionHasErrors('semester_id');
        $this->post(route('admin.question-banks.store'), $base + ['semester_id' => $mine->id])->assertSessionHasNoErrors();
        $bank = QuestionBank::latest('id')->firstOrFail();
        $this->assertSame($mine->id, $bank->semester_id);

        $this->get(route('admin.question-banks.edit', $bank))->assertOk()->assertSee('selected', false);
        $this->put(route('admin.question-banks.update', $bank), $base + ['name_ar' => 'x', 'semester_id' => ''])->assertSessionHasErrors('semester_id');

        $this->post(route('admin.question-banks.batch.store'), ['visibility' => 'private', 'status' => 'active', 'subject_ids' => [$subject->id], 'grade_level' => 3, 'semester_id' => $mine->id])->assertSessionHasNoErrors();
        $this->assertSame($mine->id, QuestionBank::latest('id')->first()->semester_id);
        $this->get(route('admin.question-banks.index'))->assertOk()->assertSee('الفصل الأول');
    }

    public function test_subject_grade_and_term_are_required_on_create_edit_and_batch(): void
    {
        $school = School::factory()->create();
        $this->actingAs($this->createSchoolAdmin($school));
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $term = $this->term($school, 'الفصل الأول');
        $full = ['visibility' => 'private', 'status' => 'active', 'subject_id' => $subject->id, 'grade_level' => 3, 'semester_id' => $term->id];

        foreach (['subject_id', 'grade_level', 'semester_id'] as $field) {
            $this->post(route('admin.question-banks.store'), array_diff_key($full, [$field => 1]))->assertSessionHasErrors($field);
        }
        app()->setLocale('ar');
        $this->post(route('admin.question-banks.store'), array_diff_key($full, ['grade_level' => 1]))->assertSessionHasErrors(['grade_level' => 'اختر الصف الدراسي.']);
        $batch = ['visibility' => 'private', 'status' => 'active', 'subject_ids' => [$subject->id], 'grade_level' => 3, 'semester_id' => $term->id];
        foreach (['subject_ids', 'grade_level', 'semester_id'] as $field) {
            $this->post(route('admin.question-banks.batch.store'), array_diff_key($batch, [$field => 1]))->assertSessionHasErrors($field);
        }
        $this->get(route('admin.question-banks.create'))->assertOk()->assertSee('name="grade_level"', false);
        $this->assertSame(0, QuestionBank::count());
    }

    public function test_viewer_and_editor_lists_are_saved_and_one_account_cannot_be_in_both(): void
    {
        $school = School::factory()->create();
        $admin = $this->createSchoolAdmin($school);
        [$a, $b, $c] = [$this->colleague($school, 'a'), $this->colleague($school, 'b'), $this->colleague($school, 'c')];
        $foreign = $this->colleague(School::factory()->create(), 'f');
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $term = $this->term($school, 'الفصل الأول');
        $base = ['visibility' => 'private', 'status' => 'active', 'subject_id' => $subject->id, 'grade_level' => 3, 'semester_id' => $term->id];
        $this->actingAs($admin);

        $this->post(route('admin.question-banks.store'), $base + ['viewer_ids' => [$a->id, $b->id], 'editor_ids' => [$b->id]])->assertSessionHasErrors('editor_ids');
        $this->post(route('admin.question-banks.store'), $base + ['viewer_ids' => [$foreign->id]])->assertSessionHasErrors('viewer_ids.0');
        $this->assertSame(0, QuestionBank::count());

        $this->post(route('admin.question-banks.store'), $base + ['viewer_ids' => [$a->id], 'editor_ids' => [$b->id, $c->id]])->assertSessionHasNoErrors();
        $bank = QuestionBank::sole();
        $this->assertSame([$a->id], $bank->viewers()->pluck('users.id')->all());
        $this->assertEqualsCanonicalizing([$b->id, $c->id], $bank->editors()->pluck('users.id')->all());

        $this->get(route('admin.question-banks.edit', $bank))->assertOk()->assertSee('name="viewer_ids[]"', false)->assertSee('name="editor_ids[]"', false);
        $this->put(route('admin.question-banks.update', $bank), $base + ['name_ar' => 'x', 'editor_ids' => [$a->id]])->assertSessionHasNoErrors();
        $this->assertSame([], $bank->viewers()->pluck('users.id')->all());
        $this->assertSame([$a->id], $bank->editors()->pluck('users.id')->all());
    }

    public function test_view_only_account_cannot_add_or_edit_but_editor_can(): void
    {
        $school = School::factory()->create();
        $viewer = $this->colleague($school, 'v');
        $editor = $this->colleague($school, 'e');
        $outsider = $this->colleague($school, 'o', 'teacher');
        $bank = QuestionBank::create(['school_id' => $school->id, 'name_ar' => 'b', 'visibility' => 'private']);
        $bank->members()->attach([$viewer->id => ['role' => 'viewer'], $editor->id => ['role' => 'editor']]);
        $payload = ['type' => 'essay', 'body_ar' => 'Question text'];
        $routes = 'admin.question-banks.questions.';

        $this->actingAs($viewer);
        $this->get(route($routes.'index', $bank))->assertOk()->assertDontSee(route($routes.'create', $bank));
        $this->get(route($routes.'create', $bank))->assertForbidden();
        $this->post(route($routes.'store', $bank), $payload)->assertForbidden();
        $this->assertSame(0, $bank->questions()->count());

        $this->actingAs($editor);
        $this->post(route($routes.'store', $bank), $payload)->assertRedirect();
        $question = $bank->questions()->sole();
        $this->put(route($routes.'update', [$bank, $question]), ['body_ar' => 'Edited'] + $payload)->assertRedirect();
        $this->assertSame('Edited', $question->fresh()->body_ar);

        $this->actingAs($viewer)->put(route($routes.'update', [$bank, $question]), ['body_ar' => 'Hack'] + $payload)->assertForbidden();
        $this->assertSame('Edited', $question->fresh()->body_ar);

        // A private bank with a named list is hidden from accounts that are not on it.
        $this->actingAs($outsider)->get(route($routes.'index', $bank))->assertNotFound();
    }

    private function colleague(School $school, string $tag, string $role = 'school-admin'): \App\Models\User
    {
        $user = \App\Models\User::factory()->create(['email' => $tag.'@test.com', 'school_id' => $school->id, 'name' => 'User '.$tag]);
        $user->roles()->attach(\App\Models\Role::where('slug', $role)->first());

        return $user;
    }
}
