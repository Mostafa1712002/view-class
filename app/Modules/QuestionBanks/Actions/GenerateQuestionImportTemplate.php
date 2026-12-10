<?php

namespace App\Modules\QuestionBanks\Actions;

use App\Models\QuestionBank;
use App\Modules\QuestionBanks\Support\QuestionBankClassification;
use App\Support\FixedTermWeek;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class GenerateQuestionImportTemplate
{
    private const TYPES = ['mcq', 'true_false', 'fill_blank', 'matching', 'short', 'essay'];

    private const WIDTHS = [24, 50, 18, 18, 18, 18, 18, 24, 20, 22, 35];

    private const HEADING = [
        'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_CENTER,
            'vertical' => Alignment::VERTICAL_CENTER,
            'wrapText' => true,
            'readOrder' => Alignment::READORDER_RTL,
        ],
    ];

    private const SECTION = [
        'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => '1D4ED8']],
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EFF6FF']],
    ];

    /** Keeps full stops, quotes and asterisks on the correct side of Arabic text. */
    private const ARABIC_TEXT = [
        'font' => ['size' => 12],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_RIGHT,
            'vertical' => Alignment::VERTICAL_CENTER,
            'wrapText' => true,
            'readOrder' => Alignment::READORDER_RTL,
        ],
    ];

    public function execute(QuestionBank $bank, ?int $schoolId = null): string
    {
        $book = new Spreadsheet;
        $book->getProperties()->setTitle(config('app.name'));
        $questions = $book->getSheet(0);
        $instructions = $book->createSheet();
        $examples = $book->createSheet();
        $lists = $book->createSheet();
        foreach (array_combine(['questions', 'instructions', 'examples', 'lists'], $book->getAllSheets()) as $key => $sheet) {
            $sheet->setTitle(__("question_import.sheets.$key", [], 'ar'))->setRightToLeft(true);
        }
        $lists->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

        $classification = new QuestionBankClassification($bank, $schoolId);
        $weeks = $classification->weeks();
        $firstWeek = $weeks->first()?->name;
        $types = array_map(fn ($type) => __("questions.types.$type", [], 'ar'), self::TYPES);
        $levels = array_map(fn ($level) => __("questions.difficulty.$level", [], 'ar'), [1, 2, 3]);
        $guide = __('question_import.guide', [], 'ar');

        $headers = [];
        foreach (__('question_import.columns', [], 'ar') as $key => $name) {
            $headers[] = $name.match ($key) {
                'question_type', 'question_text' => ' *',
                'option_a', 'option_b', 'correct_answer' => ' **',
                default => '',
            };
        }
        foreach ([$questions, $examples] as $sheet) {
            foreach (self::WIDTHS as $index => $width) {
                $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width);
            }
            $sheet->getStyle('A:K')->applyFromArray([
                'numberFormat' => ['formatCode' => '@'],
                'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_TOP],
            ]);
            $this->writeRow($sheet, 1, $headers);
            $sheet->getStyle('A1:K1')->applyFromArray(self::HEADING);
            $sheet->getRowDimension(1)->setRowHeight(34);
            $sheet->freezePane('A2');
        }

        $this->buildLists($book, $questions, $lists, $classification, $weeks, $types, $levels, $guide);
        $this->buildInstructions($instructions, $guide, $firstWeek);
        $this->buildExamples($examples, $types, $levels, $firstWeek, $guide['examples_note']);
        foreach ([$questions, $instructions, $examples] as $sheet) {
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                ->setFitToWidth(1)->setFitToHeight(0);
        }
        $book->setActiveSheetIndex(0);

        $path = tempnam(sys_get_temp_dir(), 'qb_template_');
        (new Xlsx($book))->save($path);

        return $path;
    }

    private function buildLists(
        Spreadsheet $book,
        Worksheet $questions,
        Worksheet $lists,
        QuestionBankClassification $classification,
        Collection $weeks,
        array $types,
        array $levels,
        array $guide,
    ): void {
        foreach ([
            'A' => ['QuestionTypes', $types],
            'B' => ['QuestionLevels', $levels],
            'C' => ['QuestionWeeks', $weeks->pluck('name')->all()],
            'D' => ['ChoiceLetters', ['أ', 'ب', 'ج', 'د', 'هـ']],
            'E' => ['TruthAnswers', ['صح', 'خطأ']],
            'F' => ['EmptyAnswer', ['']],
        ] as $column => [$name, $values]) {
            foreach ($values as $row => $value) {
                $lists->setCellValueExplicit($column.($row + 1), $value, DataType::TYPE_STRING);
            }
            if ($values !== []) {
                $book->addNamedRange(new NamedRange($name, $lists, '$'.$column.'$1:$'.$column.'$'.count($values)));
            }
        }

        $this->validateList($questions, 'A2:A2000', 'QuestionTypes', $guide);
        $this->validateList($questions, 'I2:I2000', 'QuestionLevels', $guide);
        $this->validateList(
            $questions,
            'H2:H2000',
            'IF($A2=INDEX(QuestionTypes,1),ChoiceLetters,IF($A2=INDEX(QuestionTypes,2),TruthAnswers,EmptyAnswer))',
            $guide,
            false,
        );
        if ($weeks->isEmpty()) {
            return;
        }
        $this->validateList($questions, 'J2:J2000', 'QuestionWeeks', $guide);

        $skills = $classification->skills($weeks)->groupBy(QuestionBankClassification::weekField());
        $maxSkills = 0;
        foreach ($weeks->values() as $index => $week) {
            $column = $index + 7;
            $lists->setCellValueExplicit([$column, 1], $week->name, DataType::TYPE_STRING);
            $available = $skills->get($week->id, collect());
            if (FixedTermWeek::enabled()) {
                $available = $available->concat($skills->get('', collect()));
            }
            $available = $available->unique('id')->filter(fn ($skill) => trim($skill->name) !== '')->values();
            $nameCounts = $available->countBy(fn ($skill) => trim($skill->name));
            foreach ($available as $row => $skill) {
                $label = $nameCounts[trim($skill->name)] > 1
                    ? QuestionBankClassification::numberedSkillLabel($skill)
                    : $skill->name;
                $lists->setCellValueExplicit([$column, $row + 2], $label, DataType::TYPE_STRING);
            }
            $maxSkills = max($maxSkills, $available->count());
        }
        if ($maxSkills === 0) {
            return;
        }
        $last = Coordinate::stringFromColumnIndex($weeks->count() + 6);
        $book->addNamedRange(new NamedRange('SkillW', $lists, '$F$1:$'.$last.'$1'));
        // Escape Excel wildcards in week names. Column F supplies a blank fallback.
        $match = 'IFERROR(MATCH(SUBSTITUTE(SUBSTITUTE(SUBSTITUTE($J2,"~","~~"),"*","~*"),"?","~?"),SkillW,0)-1,0)';
        $count = "COUNTA(OFFSET(SkillW,1,$match,$maxSkills,1))";
        $this->validateList(
            $questions,
            'K2:K2000',
            "OFFSET(SkillW,1,$match,MAX(1,$count),1)",
            $guide,
            false,
        );
    }

    private function validateList(Worksheet $sheet, string $range, string $formula, array $guide, bool $stop = true): void
    {
        $validation = new DataValidation;
        $validation->setType(DataValidation::TYPE_LIST)
            ->setErrorStyle(DataValidation::STYLE_STOP)
            ->setAllowBlank(true)
            ->setShowDropDown(true)
            ->setShowErrorMessage($stop)
            ->setErrorTitle($guide['list_error_title'])
            ->setError($guide['list_error'])
            ->setFormula1($formula);
        $sheet->setDataValidation($range, $validation);
    }

    private function buildInstructions(Worksheet $sheet, array $guide, ?string $firstWeek): void
    {
        $widths = [32, 39, 67, 37];
        foreach ($widths as $index => $width) {
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width);
        }
        $sheet->getStyle('A:D')->applyFromArray(self::ARABIC_TEXT);
        $row = 1;
        $line = function (string $text, array $style = []) use ($sheet, $widths, &$row) {
            $range = "A{$row}:D{$row}";
            $sheet->mergeCells($range);
            $this->writeRow($sheet, $row, [$text], [array_sum($widths)]);
            $sheet->getStyle($range)->applyFromArray($style);
            $row++;
        };
        $table = function (array $headers, array $rows) use ($sheet, $widths, &$row) {
            $start = $row;
            $last = count($headers) === 4 ? 'D' : 'C';
            $this->writeRow($sheet, $row++, $headers, $widths);
            $sheet->getStyle("A{$start}:{$last}{$start}")->applyFromArray(self::HEADING);
            foreach ($rows as $values) {
                $this->writeRow($sheet, $row++, $values, $widths);
            }
            $end = $row - 1;
            $sheet->getStyle("A{$start}:{$last}{$end}")->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        };

        $line($guide['title'], array_replace_recursive(self::HEADING, ['font' => ['size' => 16]]));
        $line($guide['steps_title'], self::SECTION);
        foreach ($guide['steps'] as $index => $step) {
            $line(($index + 1).'. '.$step);
        }
        $line($guide['legend']);
        $line($guide['skills_note']);
        $line($guide['columns_title'], self::SECTION);
        $table(
            [$guide['col_name'], $guide['col_required'], $guide['col_accepts'], $guide['col_example']],
            array_map(fn ($values) => str_replace(':week', $firstWeek ?? '—', $values), $guide['columns']),
        );
        $line($guide['types_title'], self::SECTION);
        $types = [];
        foreach (self::TYPES as $type) {
            $types[] = [__("questions.types.$type", [], 'ar'), ...$guide['types'][$type]];
        }
        $table([$guide['type_name'], $guide['type_write'], $guide['type_answer']], $types);
        foreach (['limits', 'mistakes'] as $section) {
            $line($guide[$section.'_title'], self::SECTION);
            foreach ($guide[$section] as $bullet) {
                $line('• '.$bullet);
            }
        }
    }

    private function buildExamples(Worksheet $sheet, array $types, array $levels, ?string $firstWeek, string $note): void
    {
        $examples = [
            ['ما عاصمة المملكة العربية السعودية؟', ['جدة', 'الرياض', 'الدمام', 'أبها'], 'ب', 0],
            ['تدور الأرض حول الشمس.', [], 'صح', 0],
            ['عدد أيام الأسبوع ____ أيام، وعدد أشهر السنة ____ شهرًا.', [], 'سبعة | اثنا عشر', 0],
            ['صل كل دولة بعاصمتها.', [], 'مصر = القاهرة | المغرب = الرباط | الأردن = عمّان', 1],
            ['ما ناتج 7 × 8؟', [], '56', 1],
            ['اكتب فقرة قصيرة عن أهمية المحافظة على الماء.', [], 'الماء أساس الحياة، ونحافظ عليه بإغلاق الصنبور وإصلاح التسربات.', 2],
        ];
        foreach ($examples as $index => [$question, $options, $answer, $level]) {
            $this->writeRow($sheet, $index + 2, [
                $types[$index], $question, ...array_pad($options, 5, ''), $answer, $levels[$level],
                $index === 0 ? ($firstWeek ?? '') : '', '',
            ], self::WIDTHS);
        }
        $sheet->getStyle('A2:K9')->applyFromArray(self::ARABIC_TEXT);
        $sheet->getStyle('A1:K7')->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        $sheet->mergeCells('A9:K9');
        $this->writeRow($sheet, 9, [$note], [array_sum(self::WIDTHS)]);
        $sheet->getStyle('A9:K9')->getFont()->setBold(true)->getColor()->setRGB('B91C1C');
    }

    private function writeRow(Worksheet $sheet, int $row, array $values, array $widths = []): void
    {
        $lines = 1;
        foreach ($values as $index => $value) {
            $sheet->setCellValueExplicit([$index + 1, $row], $value, DataType::TYPE_STRING);
            if (isset($widths[$index])) {
                // Excel does not fit merged rows by itself; Arabic at size 12 fits about one letter per width unit.
                $charactersPerLine = (int) $widths[$index];
                $estimatedLines = array_sum(array_map(
                    fn ($line) => max(1, ceil(mb_strlen($line) / $charactersPerLine)),
                    explode("\n", $value),
                ));
                $lines = max($lines, $estimatedLines);
            }
        }
        if ($widths !== []) {
            $sheet->getRowDimension($row)->setRowHeight(min(409, 8 + 18 * $lines));
        }
    }
}
