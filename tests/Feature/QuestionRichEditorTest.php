<?php

namespace Tests\Feature;

use App\Models\BankQuestion;
use App\Models\ClassRoom;
use App\Models\Exam;
use App\Models\QuestionBank;
use App\Models\School;
use App\Models\StudentAnswer;
use App\Models\StudentExam;
use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use App\Support\RichText;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsAwwalPlusQuestionSyncFixtures;
use Tests\TestCase;

class QuestionRichEditorTest extends TestCase
{
    use BuildsAwwalPlusQuestionSyncFixtures;

    public function test_plain_posts_cannot_forge_rich_content(): void
    {
        $bank = $this->localBank();
        $this->actingAs($this->createSuperAdmin());
        $literal = RichText::MARK.'<b>plain</b>';
        $this->post(route('admin.question-banks.questions.store', $bank), [
            'type' => 'mcq', 'body_ar' => $literal, 'options_ar' => ['أ', $literal], 'correct_index' => 1,
            'question_code' => 'IGNORED', 'question_content_type' => 'image',
        ])->assertSessionHasNoErrors();

        $question = $bank->questions()->sole();
        $this->assertFalse($question->hasRichContent());
        $this->assertStringContainsString(e($literal), RichText::html($question->body_ar));
        $this->assertStringContainsString(e($literal), RichText::html($question->answer_data['options'][1]));
        $this->assertNull($question->question_code);
        $this->assertSame('text', $question->question_content_type);
    }

    public function test_legacy_text_and_images_round_trip_without_changing_stored_fields(): void
    {
        Storage::fake('public');
        $bank = $this->localBank();
        $this->actingAs($this->createSuperAdmin());
        $path = UploadedFile::fake()->image('legacy.png')->storeAs('bank questions', 'old image.png', 'public');
        foreach ([['text', null, "أ  < ب\r\nج"], ['image', $path, ''], ['image', $path, "نص مخفي  < ص\r\nس"]] as [$type, $attachment, $text]) {
            $question = $bank->questions()->create([
                'type' => 'essay', 'body_ar' => $text, 'question_code' => 'OLD-'.$bank->questions()->count(),
                'question_content_type' => $type, 'attachment_path' => $attachment,
            ]);
            $fields = ['body_ar', 'attachment_path', 'question_content_type', 'question_code'];
            $before = $question->only($fields);
            $this->assertSame($attachment, $question->shownImage());
            $this->assertSame($type === 'image' ? '' : $text, $question->shownBody());
            $update = route('admin.question-banks.questions.update', [$bank, $question]);
            $this->put($update, [
                'type' => 'essay', 'content_format' => 'html',
                'body_ar' => RichText::toEditor($question->body_ar, $question->shownImage()),
                'question_code' => 'NEW', 'question_content_type' => 'mixed',
            ])->assertSessionHasNoErrors();
            $this->assertSame($before, $question->fresh()->only($fields));

            if ($type === 'image') {
                $this->put($update, [
                    'type' => 'essay', 'content_format' => 'html',
                    'body_ar' => RichText::toEditor($question->shownBody(), $question->shownImage()),
                ])->assertSessionHasNoErrors();
                $this->assertSame($before, $question->fresh()->only($fields));
                $this->put($update, ['type' => 'essay', 'remove_attachment' => true])->assertSessionHasNoErrors();
                $this->assertSame($before, $question->fresh()->only($fields));
            }
        }
        Storage::disk('public')->assertExists($path);
    }

    public function test_editor_rejects_foreign_images_and_validates_options_and_byte_limits(): void
    {
        $this->actingAs($this->createSuperAdmin());
        $store = route('admin.question-banks.questions.store', $this->localBank());
        $base = ['type' => 'mcq', 'content_format' => 'html'];
        foreach (['https://other.example/storage/a.png', 'data:image/png;base64,abc', 'blob:https://school.example/a'] as $src) {
            $this->post($store, $base + ['body_ar' => '<img src="'.$src.'">'])->assertSessionHasErrors('body_ar');
        }
        $this->post($store, $base + ['body_ar' => str_repeat('أ', 30001)])->assertSessionHasErrors('body_ar');
        $base += ['body_ar' => '<p>السؤال</p>'];
        $this->post($store, $base + ['options_ar' => ['أ', '<p><br></p>']])->assertSessionHasErrors('options_ar');
        $this->post($store, $base + ['options_ar' => ['أ', str_repeat('أ', 30001)]])->assertSessionHasErrors('options_ar.1');
        $this->post($store, $base + ['options_ar' => ['أ', '', 'ب'], 'correct_index' => 1])->assertSessionHasErrors('correct_index');
        $this->post($store, $base + ['options_ar' => ['أ', '<p><img src="https://other.example/a.png"></p>']])->assertSessionHasErrors('options_ar.1');
        QuestionBank::query()->update(['category_type' => QuestionBank::CATEGORY_SPECIAL_PROGRAM]);
        $this->post($store, ['body_ar' => '<p><b>السؤال</b></p>', 'options_ar' => ['أ', 'ب'], 'correct_index' => 0] + $base)
            ->assertSessionHasErrors(['body_ar' => __('questions.errors.plain_only')]);
        $this->assertDatabaseEmpty('bank_questions');
    }

    public function test_image_upload_validates_contents_size_and_bank_write_access(): void
    {
        Storage::fake('public');
        $bank = $this->localBank();
        $this->actingAs($this->createSuperAdmin());
        $route = route('admin.question-banks.questions.images.store', $bank);

        foreach ([
            UploadedFile::fake()->createWithContent('vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>'),
            UploadedFile::fake()->createWithContent('renamed.png', '<?php echo "not an image";'),
            UploadedFile::fake()->image('large.jpg')->size(10241),
        ] as $file) {
            $this->postJson($route, ['file' => $file])->assertUnprocessable()->assertJsonValidationErrors('file');
        }
        $this->assertSame([], Storage::disk('public')->allFiles());
        $location = $this->postJson($route, ['file' => UploadedFile::fake()->image('valid.png')])
            ->assertOk()->json('location');
        $this->assertStringStartsWith('/storage/bank-questions/'.$bank->id.'/', $location);
        Storage::disk('public')->assertExists(substr($location, strlen('/storage/')));

        $this->actingAs($this->createSchoolAdmin($bank->school));
        $ownerBank = QuestionBank::create(['name_ar' => 'بنك المنصة', 'is_owner_bank' => true, 'visibility' => 'public']);
        $this->postJson(route('admin.question-banks.questions.images.store', $ownerBank), [
            'file' => UploadedFile::fake()->image('denied.png'),
        ])->assertForbidden();
        $this->assertCount(1, Storage::disk('public')->allFiles());
    }

    public function test_blank_option_is_skipped_and_the_rich_option_grades_through_exam_submit(): void
    {
        $bank = $this->localBank();
        $this->actingAs($this->createSuperAdmin())->post(route('admin.question-banks.questions.store', $bank), [
            'type' => 'mcq', 'content_format' => 'html', 'body_ar' => '<p>السؤال</p>',
            'options_ar' => ['أ', '<p>&nbsp;</p>', '<strong>ب</strong>'], 'correct_index' => '2',
        ])->assertSessionHasNoErrors();
        $source = $bank->questions()->sole();
        $option = RichText::MARK.'<strong>ب</strong>';
        $this->assertSame(['options' => ['أ', $option], 'correct' => 1], $source->answer_data);

        foreach ([
            '2026_05_25_130002_ac_add_session_token_to_student_exams_table',
            '2026_07_11_130000_add_gender_to_classes_table',
            '2026_11_19_100002_create_exam_students_table',
            '2026_11_19_371000_create_points_tables',
            '2026_12_10_800000_add_exam_timer_columns',
            '2026_12_11_800000_add_exam_presence_columns',
        ] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $class = ClassRoom::factory()->create();
        $student = $this->createStudent($bank->school);
        DB::table('class_student')->insert(['class_id' => $class->id, 'student_id' => $student->id]);
        $exam = Exam::factory()->create([
            'class_id' => $class->id, 'academic_year_id' => $class->academic_year_id,
            'start_time' => now()->subHour(), 'end_time' => now()->addHour(), 'status' => 'active', 'is_published' => true,
        ]);
        $questions = [];
        foreach (['multiple_choice', 'multiple_choice', 'multiple_choice', 'true_false'] as $index => $type) {
            $questions[] = $exam->questions()->create([
                'question' => $source->body_ar, 'type' => $type, 'options' => $source->answer_data['options'],
                'correct_answer' => $option, 'marks' => 2, 'order' => $index + 1,
            ]);
        }
        // Saving the copied question from the exam's own edit page keeps the formatted option as the correct one.
        $this->put(route('admin.exams.questions.update', [$exam, $questions[0]]), [
            'content_format' => 'html', 'type' => 'multiple_choice', 'marks' => 2, 'order' => 1,
            'question' => RichText::toEditor($source->body_ar).'<script>bad()</script>',
            'options' => array_map(RichText::toEditor(...), $source->answer_data['options']), 'correct_option' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame(['السؤال', ['أ', $option], $option], array_values($questions[0]->fresh()->only(['question', 'options', 'correct_answer'])));

        $attempt = StudentExam::create([
            'exam_id' => $exam->id, 'student_id' => $student->id, 'started_at' => now(),
            'status' => 'in_progress', 'attempt_number' => 1,
        ]);
        $this->actingAs($student)->post(route('student.exams.submit', $exam), [
            'answers' => array_combine(array_column($questions, 'id'), ['#opt:1', '#opt:0', '#opt:9', '#opt:1']),
        ])->assertRedirect(route('student.exams.result', $exam));

        $answers = StudentAnswer::where('student_exam_id', $attempt->id)->orderBy('question_id')->get();
        $this->assertSame([$option, '#opt:0', '#opt:9', '#opt:1'], $answers->pluck('answer')->all());
        $this->assertSame([true, false, false, false], $answers->pluck('is_correct')->all());
        $this->assertSame('2.00', $answers->first()->marks_obtained);
    }

    public function test_rich_question_uses_the_bank_editor_from_both_core_routes(): void
    {
        $bank = $this->localBank();
        $question = $bank->questions()->create(['type' => 'essay', 'body_ar' => RichText::MARK.'<b>سؤال</b>']);
        $this->actingAs($this->createSuperAdmin());
        $editor = route('admin.question-banks.questions.edit', [$bank, $question]);

        $this->get(route('admin.qb.questions.edit', $question))->assertRedirect($editor);
        $this->put(route('admin.qb.questions.update', $question), ['body_ar' => 'Attempted overwrite'])->assertRedirect($editor);
        $this->assertSame($question->body_ar, $question->fresh()->body_ar);
    }

    public function test_rich_option_keeps_linked_question_in_plus_and_pull_leaves_local_edit_alone(): void
    {
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id, [], [11]);
        $this->import();
        $question = BankQuestion::where('external_id', $id)->sole();
        $remote = (array) $this->plus()->table('questions')->find($id);
        $bank = $question->bank;

        $this->actingAs($this->createSuperAdmin())->put(route('admin.question-banks.questions.update', [$bank, $question]), [
            'type' => 'mcq', 'content_format' => 'html', 'body_ar' => RichText::toEditor($question->body_ar),
            'options_ar' => ['<strong>أ</strong>', 'ب'], 'correct_index' => 1,
        ])->assertSessionHasNoErrors()->assertSessionHas('warning', __('question_banks.awwal_plus_sync.kept_rich_warning'));

        $question->refresh();
        $this->assertSame('rich_content', AwwalPlusQuestionSync::localOnlyReason($question));
        $this->assertSame('deleted_here', $question->sync_status);
        $this->assertSame('kept_in_plus', $this->link($id)->status);
        $this->assertSame('rich_content', $this->link($id)->reason);
        $this->assertSame($remote, (array) $this->plus()->table('questions')->find($id));
        $this->plus()->table('questions')->where('id', $id)->update([
            'question_text' => '["Plus edit"]', 'updated_at' => now()->addMinute()->toDateTimeString(),
        ]);
        app(AwwalPlusQuestionSync::class)->pull();

        $this->assertSame($question->answer_data, $question->fresh()->answer_data);
        $this->assertSame($question->body_ar, $question->fresh()->body_ar);
    }

    public function test_formatting_one_copy_leaves_its_sibling_linked_to_plus(): void
    {
        $subject = $this->readySubject();
        $id = $this->question($subject->external_id, [], [11, 12]);
        $this->import();
        $copies = BankQuestion::where('external_id', $id)->orderBy('id')->get();
        $this->assertGreaterThan(1, $copies->count());

        $copies[0]->update(['body_ar' => RichText::MARK.'<b>سؤال</b>']);

        $this->assertSame('deleted_here', $copies[0]->fresh()->sync_status);
        $this->assertSame('linked', $copies[1]->fresh()->sync_status);
        $this->assertSame('linked', $this->link($id)->status);
        $this->assertNotNull($this->plus()->table('questions')->find($id));
    }

    private function localBank(): QuestionBank
    {
        return QuestionBank::create(['school_id' => School::factory()->create()->id, 'name_ar' => 'بنك', 'visibility' => 'private']);
    }
}
