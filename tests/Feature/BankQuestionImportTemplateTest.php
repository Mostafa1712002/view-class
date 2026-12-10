<?php

namespace Tests\Feature;

use App\Models\QuestionBank;
use App\Models\QuestionImportError;
use App\Models\School;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Modules\QuestionBanks\Actions\GenerateQuestionImportTemplate;
use App\Modules\QuestionBanks\Actions\ParseQuestionsExcel;
use App\Support\RichText;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText as ExcelRichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BankQuestionImportTemplateTest extends TestCase
{
    private const HEADERS = [
        'نوع السؤال *', 'نص السؤال *', 'الخيار أ **', 'الخيار ب **', 'الخيار ج', 'الخيار د',
        'الخيار هـ', 'الإجابة الصحيحة **', 'مستوى السؤال', 'الأسبوع', 'المهارة',
    ];

    private array $paths = [];

    public function refreshDatabase(): void
    {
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
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            unlink($path);
        }
        parent::tearDown();
    }

    private function bank(?School $school = null): QuestionBank
    {
        return QuestionBank::create([
            'school_id' => ($school ?? School::factory()->create())->id,
            'name_ar' => 'بنك',
            'visibility' => 'private',
            'status' => 'active',
        ]);
    }

    private function template(QuestionBank $bank, ?int $schoolId = null): Spreadsheet
    {
        $path = (new GenerateQuestionImportTemplate)->execute($bank, $schoolId);
        $this->paths[] = $path;

        return IOFactory::load($path);
    }

    private function upload(Spreadsheet $book): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bank_question_import_');
        $this->paths[] = $path;
        $writer = new Xlsx($book);
        $writer->setPreCalculateFormulas(false)->save($path);

        return new UploadedFile($path, 'questions.xlsx', test: true);
    }

    private function parse(QuestionBank $bank, Spreadsheet $book): array
    {
        return (new ParseQuestionsExcel)->execute($this->upload($book), $bank, $bank->school_id);
    }

    public function test_arabic_template_layout_and_range_validations(): void
    {
        app()->setLocale('en');
        config(['academic_calendar.fixed_terms_weeks' => true]);
        (require database_path('migrations/2026_12_09_100000_add_fixed_term_week_columns.php'))->up();
        $bank = $this->bank();
        $bank->update(['term_number' => 1]);
        $school = School::factory()->create();
        $subject = Subject::factory()->create(['school_id' => $school->id]);
        $bank->subjects()->attach($subject);
        foreach ([
            ['=مهارة مدرسة المعلم', 1, $school->id],
            ['مهارة عامة', null, null],
            ['مهارة مدرسة أخرى', 1, School::factory()->create()->id],
        ] as [$name, $week, $schoolId]) {
            Skill::create([
                'name' => $name, 'week_number' => $week, 'school_id' => $schoolId,
                'subject_id' => $subject->id, 'status' => 'active',
            ]);
        }

        $book = $this->template($bank, $school->id);
        $this->assertSame(config('app.name'), $book->getProperties()->getTitle());
        $this->assertSame(['الأسئلة', 'التعليمات', 'أمثلة', 'القوائم'], $book->getSheetNames());
        foreach ($book->getAllSheets() as $sheet) {
            $this->assertTrue($sheet->getRightToLeft());
        }
        $this->assertSame(0, $book->getActiveSheetIndex());
        $questions = $book->getActiveSheet();
        $this->assertSame('A2', $questions->getFreezePane());
        $this->assertSame(self::HEADERS, $questions->rangeToArray('A1:K1')[0]);
        $zip = new \ZipArchive;
        $zip->open($this->paths[0]);
        $sheetXml = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        $this->assertCount(1, $sheetXml->sheetData->row);
        $this->assertCount(11, $sheetXml->sheetData->row[0]->c);
        $columnStyle = $book->getCellXfByIndex($questions->getColumnDimension('B')->getXfIndex());
        $this->assertSame('@', $columnStyle->getNumberFormat()->getFormatCode());
        $this->assertTrue($columnStyle->getAlignment()->getWrapText());

        $lists = $book->getSheetByName('القوائم');
        $this->assertSame(Worksheet::SHEETSTATE_HIDDEN, $lists->getSheetState());
        $this->assertSame('الأسبوع 1', $lists->getCell('G1')->getValue());
        $this->assertContains('=مهارة مدرسة المعلم', array_column($lists->rangeToArray('G2:G3'), 0));
        $this->assertContains('مهارة عامة', array_column($lists->rangeToArray('H2:H2'), 0));
        $this->assertNotContains('مهارة مدرسة أخرى', array_column($lists->rangeToArray('G2:G3'), 0));

        $validations = $questions->getDataValidationCollection();
        $this->assertEqualsCanonicalizing(['A2:A2000', 'H2:H2000', 'I2:I2000', 'J2:J2000', 'K2:K2000'], array_keys($validations));
        foreach ($validations as $range => $validation) {
            $this->assertLessThan(255, strlen($validation->getFormula1()));
            $this->assertTrue($validation->getAllowBlank());
            $this->assertSame(! in_array($range[0], ['H', 'K'], true), $validation->getShowErrorMessage());
        }
        $this->assertStringContainsString('COUNTA', $validations['K2:K2000']->getFormula1());
        $this->assertSame(__('question_import.guide.examples_note', [], 'ar'), $book->getSheetByName('أمثلة')->getCell('A9')->getValue());

        $questions->fromArray([['essay', 'نص', null, null, null, null, null, null, null, 'الأسبوع 1']], null, 'A2');
        $questions->setCellValueExplicit('K2', '=مهارة مدرسة المعلم', DataType::TYPE_STRING);
        $row = (new ParseQuestionsExcel)->execute($this->upload($book), $bank, $school->id)[0];
        $this->assertSame('valid', $row['status']);
        $this->assertSame(1, $row['week_number']);
        $this->assertSame(Skill::where('name', '=مهارة مدرسة المعلم')->sole()->id, $row['skill_id']);
    }

    public function test_copied_examples_parse_with_exact_answers_even_after_reordering_sheets(): void
    {
        $bank = $this->bank();
        $book = $this->template($bank);
        $examples = $book->getSheetByName('أمثلة');
        $book->getSheetByName('الأسئلة')->fromArray($examples->rangeToArray('A2:K7'), null, 'A2');
        $book->setIndexByName('الأسئلة', 2);
        $rows = $this->parse($bank, $book);

        $this->assertSame(array_fill(0, 6, 'valid'), array_column($rows, 'status'));
        $this->assertSame([
            ['options' => ['جدة', 'الرياض', 'الدمام', 'أبها'], 'correct' => 1],
            ['correct' => 'true'],
            ['blanks' => ['سبعة', 'اثنا عشر']],
            ['pairs' => [
                ['left' => 'مصر', 'right' => 'القاهرة'],
                ['left' => 'المغرب', 'right' => 'الرباط'],
                ['left' => 'الأردن', 'right' => 'عمّان'],
            ]],
            ['model_answer' => '56'],
            ['model_answer' => 'الماء أساس الحياة، ونحافظ عليه بإغلاق الصنبور وإصلاح التسربات.'],
        ], array_column($rows, 'answer_data'));
    }

    public static function mistakes(): array
    {
        $answer = 'الإجابة الصحيحة';
        $letters = 'حرف الخيار الصحيح (أ، ب)';
        $badAnswer = fn ($value, $accepted) => ['not_accepted', ['column' => $answer, 'value' => $value, 'accepted' => $accepted]];

        return [
            'yes' => [['A2' => 'true_false', 'C2' => 'صح', 'D2' => 'خطأ', 'H2' => 'نعم'], $badAnswer('نعم', 'صح أو خطأ')],
            'unknown type' => [['A2' => 'unknown'], ['not_accepted', [
                'column' => 'نوع السؤال', 'value' => 'unknown',
                'accepted' => 'اختيار من متعدد، صح وخطأ، املأ الفراغات، توصيل بين عمودين، إجابة قصيرة، سؤال إنشائي',
            ]]],
            'unknown level' => [['I2' => 'صعب جداً'], ['not_accepted', [
                'column' => 'مستوى السؤال', 'value' => 'صعب جداً', 'accepted' => 'سهل، متوسط، صعب',
            ]]],
            'empty answer' => [['H2' => ''], ['required', ['column' => $answer, 'accepted' => $letters]]],
            'empty option' => [['H2' => 'د'], ['empty_option', [
                'column' => $answer, 'value' => 'د', 'option' => 'الخيار د', 'letters' => 'أ، ب',
            ]]],
            'one option' => [['D2' => ''], ['options_min', ['count' => 1]]],
            'digit as letter' => [['H2' => '1'], $badAnswer('1', $letters)],
            'bad matching' => [['A2' => 'matching', 'C2' => '', 'D2' => '', 'H2' => 'مصر = القاهرة | المغرب == الرباط'],
                $badAnswer('مصر = القاهرة | المغرب == الرباط', 'زوجان على الأقل، مثل: مصر = القاهرة | المغرب = الرباط')],
            'comparison is not a pair' => [['A2' => 'matching', 'C2' => '', 'D2' => '', 'H2' => 'س >= 3 | ص = 4'],
                $badAnswer('س >= 3 | ص = 4', 'زوجان على الأقل، مثل: مصر = القاهرة | المغرب = الرباط')],
            'empty blank within parts' => [['A2' => 'fill_blank', 'C2' => '', 'D2' => '', 'H2' => 'سبعة | | ثلاثة'],
                $badAnswer('سبعة | | ثلاثة', 'إجابة كل فراغ، وبين كل إجابتين العلامة |')],
            'formula' => [[], ['formula', ['column' => 'نص السؤال', 'value' => '=1+1']], 'formula'],
            'date' => [[], ['date', ['column' => 'نص السؤال', 'value' => '2026-12-10']], 'date'],
            'superscript' => [[], ['raised_text', ['column' => 'نص السؤال', 'value' => 'س2']], 'superscript'],
            'image' => [[], ['floating_image', []], 'B2'],
            'image below the question' => [[], ['floating_image', []], 'B9'],
            'options in essay' => [['A2' => 'essay'], ['options_unused', ['value' => '«أول»، «ثان»']]],
        ];
    }

    #[DataProvider('mistakes')]
    public function test_mistake_produces_exact_validation_message(array $changes, array $expected, ?string $format = null): void
    {
        app()->setLocale('ar');
        $bank = $this->bank();
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([self::HEADERS]);
        $cells = ['A2' => 'mcq', 'B2' => 'سؤال', 'C2' => 'أول', 'D2' => 'ثان', 'H2' => 'أ'];
        foreach ($changes + $cells as $coordinate => $value) {
            $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_STRING);
        }
        switch ($format) {
            case 'formula':
                $sheet->setCellValue('B2', '=1+1');
                break;
            case 'date':
                $sheet->setCellValue('B2', Date::PHPToExcel(new \DateTimeImmutable('2026-12-10')));
                $sheet->getStyle('B2')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
                break;
            case 'superscript':
                $text = new ExcelRichText;
                $text->createText('س');
                $text->createTextRun('2')->getFont()->setSuperscript(true);
                $sheet->setCellValue('B2', $text);
                break;
            case 'B2':
            case 'B9':
                $drawing = new MemoryDrawing;
                $drawing->setImageResource(imagecreatetruecolor(2, 2));
                $drawing->setRenderingFunction(MemoryDrawing::RENDERING_PNG);
                $drawing->setMimeType(MemoryDrawing::MIMETYPE_PNG);
                $drawing->setCoordinates($format)->setWorksheet($sheet);
                break;
        }

        [$row] = $this->parse($bank, $book);
        $this->assertSame('invalid', $row['status']);
        $this->assertNull($row['answer_data']);
        $this->assertSame([__('question_import.validation.'.$expected[0], $expected[1])], $row['errors']);
    }

    public function test_csv_preserves_plain_text_and_zero_is_a_false_answer(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bank_question_import_');
        $this->paths[] = $path;
        file_put_contents($path, "\xEF\xBB\xBFquestion_type,question_text,correct_answer\nصح أو خطأ,=س,٠\n");
        $file = new UploadedFile($path, 'questions.csv', test: true);
        $parser = new ParseQuestionsExcel;
        $bank = $this->bank();
        [$row] = $parser->execute($file, $bank);

        $this->assertSame(['valid', 'true_false', '=س', ['correct' => 'false']], [
            $row['status'], $row['question_type'], $row['question_text'], $row['answer_data'],
        ]);

        file_put_contents($path, "week,skill\n");
        $this->expectExceptionMessage(__('question_import.errors.bad_format', ['columns' => 'نوع السؤال، نص السؤال']));
        $parser->execute($file, $bank);
    }

    public function test_preview_csv_and_import_preserve_valid_answers_and_plain_text(): void
    {
        Storage::fake('local');
        $bank = $this->bank();
        $this->actingAs($this->createSchoolAdmin(School::findOrFail($bank->school_id)));
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Questions');
        $sheet->fromArray([
            ['question_code', 'question_content_type', 'question_type *', "\u{FEFF} question_text **", 'option_a', 'option_b', 'option_c', 'option_e', 'correct_answer'],
            ['OLD-1', 'text', 'mcq', '  5 > 3 & 3 < 5  ', null, null, '<!--rich--><b>خيار</b>', 'آخر', 'C.'],
            ['OLD-2', 'text', 'true_false', '=س', 'صح', 'خطأ'],
            ['OLD-3', 'text', 'true_false', 'سؤال صحيح'],
            ['OLD-4', 'text', 'true_false', 'سؤال خاطئ', null, null, null, null, 'نعم'],
            ['OLD-5', 'text', 'essay', '<!--rich--><b>نص</b>'],
        ]);
        $sheet->setCellValueExplicit('D3', '=س', DataType::TYPE_STRING);
        $sheet->setCellValue('I3', false);
        $sheet->setCellValue('I4', true);
        $sheet->setCellValue('I7', '=1+1');
        $sheet->setCellValue('Z8', '=1+1');

        $routes = 'admin.question-banks.questions.import.';
        $this->get(route($routes.'form', $bank))->assertOk()
            ->assertSee('id="import-guide"', false)->assertSee(__('question_import.guide.page_title'));
        $preview = $this->post(route($routes.'preview', $bank), ['file' => $this->upload($book)])->assertOk();
        $error = __('question_import.validation.not_accepted', [
            'column' => 'correct_answer', 'value' => 'نعم', 'accepted' => __('question_import.validation.accepted.true_false'),
        ]);
        $preview->assertSee($error)->assertSee(__('question_import.preview.col_answer'))->assertSee('خيار');
        $batch = $preview->viewData('batch');
        $rows = $preview->viewData('rows');
        $this->assertSame(['valid', 'valid', 'valid', 'invalid', 'valid', 'invalid'], array_column($rows, 'status'));
        $this->assertSame(['options' => [' <!--rich--><b>خيار</b>', 'آخر'], 'correct' => 0], $rows[0]['answer_data']);
        $this->assertSame(['correct' => 'false'], $rows[1]['answer_data']);
        $this->assertSame(['correct' => 'true'], $rows[2]['answer_data']);
        $this->assertSame(0, QuestionImportError::count());

        $csv = $this->get(route($routes.'errors', [$bank, $batch]))->assertOk()->streamedContent();
        $lines = explode("\n", trim($csv));
        $this->assertCount(3, $lines);
        [$number, $message, $raw] = str_getcsv($lines[1], escape: '');
        $this->assertSame(['5', $error], [$number, $message]);
        $this->assertSame('نعم', json_decode($raw, true)['correct_answer']);
        $this->assertSame([], array_intersect(['answer_data', 'errors', 'status'], array_keys(json_decode($raw, true))));

        $this->post(route($routes.'execute', [$bank, $batch]))->assertOk()
            ->assertViewHas('result', fn ($result) => $result->imported === 4 && $result->failed === 2);
        $questions = $bank->questions()->get()->keyBy('question_code');
        $this->assertSame('5 > 3 & 3 < 5', $questions['OLD-1']->body_ar);
        $this->assertSame('=س', $questions['OLD-2']->body_ar);
        $this->assertSame(' <!--rich--><b>نص</b>', $questions['OLD-5']->body_ar);
        $this->assertFalse(RichText::isRich($questions['OLD-5']->body_ar));
        $this->assertFalse(RichText::isRich($questions['OLD-1']->answer_data['options'][0]));
    }
}
