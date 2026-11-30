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

        $base = ['visibility' => 'private', 'status' => 'active', 'subject_id' => $subject->id];
        $this->post(route('admin.question-banks.store'), $base + ['semester_id' => $foreign->id])->assertSessionHasErrors('semester_id');
        $this->post(route('admin.question-banks.store'), $base + ['semester_id' => $mine->id])->assertSessionHasNoErrors();
        $bank = QuestionBank::latest('id')->firstOrFail();
        $this->assertSame($mine->id, $bank->semester_id);

        $this->get(route('admin.question-banks.edit', $bank))->assertOk()->assertSee('selected', false);
        $this->put(route('admin.question-banks.update', $bank), $base + ['name_ar' => 'x', 'semester_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($bank->fresh()->semester_id);

        $this->post(route('admin.question-banks.batch.store'), ['visibility' => 'private', 'status' => 'active', 'subject_ids' => [$subject->id], 'semester_id' => $mine->id])->assertSessionHasNoErrors();
        $this->assertSame($mine->id, QuestionBank::latest('id')->first()->semester_id);
        $this->get(route('admin.question-banks.index'))->assertOk()->assertSee('الفصل الأول');
    }
}
