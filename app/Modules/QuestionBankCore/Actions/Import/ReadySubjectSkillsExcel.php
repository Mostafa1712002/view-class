<?php

namespace App\Modules\QuestionBankCore\Actions\Import;

use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Support\AwwalPlus\PlusSubjectRules;
use App\Support\FixedTermWeek;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Skills sheet of one ready subject, chosen on the import page: name | grade | term | week.
 * A skill taught over several weeks is repeated once per week; merge() turns those rows into one skill.
 */
final class ReadySubjectSkillsExcel
{
    public const COLUMNS = [
        'skill_name' => 'اسم المهارة',
        'grade' => 'الصف الدراسي',
        'semester' => 'الفصل الدراسي',
        'week' => 'الأسبوع',
    ];

    /** Allowed numbers per column: maximum and the Arabic explanation. */
    private const LIMITS = [
        'grade' => [12, 'رقم من 1 إلى 12'],
        'semester' => [2, 'رقم 1 أو 2'],
        'week' => [19, 'رقم من 1 إلى 19'],
    ];

    private const TEMPLATE_ROWS = 1000;

    public function template(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet()->setTitle('المهارات')->setRightToLeft(true);
        $sheet->fromArray(array_values(self::COLUMNS));
        $sheet->freezePane('A2');

        foreach (array_keys(self::LIMITS) as $index => $column) {
            [$max, $text] = self::LIMITS[$column];
            $letter = ['B', 'C', 'D'][$index];
            $sheet->setDataValidation($letter.'2:'.$letter.self::TEMPLATE_ROWS, (new DataValidation)
                ->setType(DataValidation::TYPE_WHOLE)->setOperator(DataValidation::OPERATOR_BETWEEN)
                ->setFormula1('1')->setFormula2((string) $max)->setAllowBlank(true)
                ->setShowInputMessage(true)->setPromptTitle(self::COLUMNS[$column])->setPrompt($text)
                ->setShowErrorMessage(true)->setErrorTitle('قيمة غير صحيحة')->setError('القيمة المسموحة: '.$text));
        }

        // The guide sits beside the table: only the four table columns are read on import.
        $sheet->fromArray([
            ['العمود', 'القيم المسموحة'],
            [self::COLUMNS['skill_name'], 'نص، وهو مطلوب'],
            [self::COLUMNS['grade'], self::LIMITS['grade'][1].' (1 = الأول الابتدائي، 7 = الأول المتوسط، 10 = الأول الثانوي)'],
            [self::COLUMNS['semester'], self::LIMITS['semester'][1].' (1 = الفصل الأول، 2 = الفصل الثاني)'],
            [self::COLUMNS['week'], self::LIMITS['week'][1]],
            ['المادة الدراسية', 'لا تُكتب في الملف، بل تُختار من صفحة الاستيراد'],
            ['مهارة في أكثر من أسبوع', 'كرّر السطر بالاسم نفسه مع رقم كل أسبوع، وستُحفظ مهارة واحدة بكل أسابيعها'],
        ], null, 'F1');
        $sheet->setCellValue('F9', 'مثال: مهارة تُدرَّس في الأسبوعين 3 و4');
        $sheet->fromArray([
            array_values(self::COLUMNS),
            ['قراءة الكلمات', 1, 1, 3],
            ['قراءة الكلمات', 1, 1, 4],
        ], null, 'F10');

        $head = ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '14233A']]];
        foreach (['A1:D1', 'F1:G1', 'F10:I10'] as $range) {
            $sheet->getStyle($range)->applyFromArray($head);
        }
        $sheet->getStyle('F9')->getFont()->setBold(true);
        foreach (['F1:G7', 'F10:I12'] as $range) {
            $sheet->getStyle($range)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('D9DEE7');
        }
        $sheet->getStyle('F2:G7')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        foreach (['A' => 40, 'B' => 16, 'C' => 16, 'D' => 12, 'E' => 4, 'F' => 26, 'G' => 52, 'H' => 16, 'I' => 12] as $letter => $width) {
            $sheet->getColumnDimension($letter)->setWidth($width);
        }

        return $spreadsheet;
    }

    /** @return array<int, array{rowNumber: int, status: string, errors: array, raw: array, payload: ?array}> */
    public function parse(UploadedFile $file, Subject $subject, array $allowedGrades): array
    {
        $rows = IOFactory::load($file->getRealPath())->getSheet(0)->toArray(null, true, true, false);
        $header = array_map(fn ($cell) => PlusSubjectRules::normalizeName((string) $cell), array_shift($rows) ?? []);
        $columns = array_map(fn (string $title) => array_search(PlusSubjectRules::normalizeName($title), $header, true), self::COLUMNS);
        if (in_array(false, $columns, true)) {
            throw ValidationException::withMessages([
                'file' => 'أعمدة الملف لا تطابق النموذج الحالي. حمّل نموذج Excel من هذه الصفحة ثم عبّئه وارفعه.',
            ]);
        }

        $existing = self::existingKeys($subject);
        $seen = [];
        $parsed = [];
        foreach ($rows as $index => $cells) {
            $raw = array_map(fn (int $column) => trim((string) ($cells[$column] ?? '')), $columns);
            if (implode('', $raw) === '') {
                continue;
            }

            $errors = [];
            if ($raw['skill_name'] === '') {
                $errors[] = 'اسم المهارة مطلوب.';
            } elseif (mb_strlen($raw['skill_name']) > 255) {
                $errors[] = 'اسم المهارة يجب ألا يتجاوز 255 حرفًا.';
            }
            $numbers = [];
            foreach (self::LIMITS as $column => [$max, $text]) {
                $numbers[$column] = filter_var(self::latinDigits($raw[$column]), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
                if ($numbers[$column] === false) {
                    $errors[] = self::COLUMNS[$column].': القيمة المسموحة '.$text.'.';
                }
            }
            if ($numbers['grade'] !== false && ! in_array($numbers['grade'], $allowedGrades, true)) {
                $errors[] = 'الصف الدراسي غير مرتبط بمادة «'.$subject->name.'».';
            }

            $payload = null;
            if ($errors === []) {
                $payload = [
                    'name' => $raw['skill_name'], 'subject_id' => $subject->id, 'grade_level' => $numbers['grade'],
                    'term_number' => $numbers['semester'], 'week_number' => $numbers['week'],
                ];
                $key = self::key($payload['name'], $payload['term_number'], $payload['grade_level']);
                if (isset($existing[$key])) {
                    $errors[] = 'المهارة مسجلة مسبقًا لهذه المادة في الصف والفصل المحددين، ويمكن تعديل أسابيعها من صفحة المهارات.';
                } elseif (isset($seen[$key][$payload['week_number']])) {
                    $errors[] = 'سطر مكرر، يطابق السطر رقم '.$seen[$key][$payload['week_number']].'.';
                } else {
                    $seen[$key][$payload['week_number']] = $index + 2;
                }
            }

            $parsed[] = [
                'rowNumber' => $index + 2,
                'status' => $errors === [] ? 'valid' : 'invalid',
                'errors' => $errors,
                'raw' => $raw,
                'payload' => $errors === [] ? $payload : null,
            ];
        }

        return $parsed;
    }

    /**
     * One skill per name, grade and term, with all its weeks.
     *
     * @return Collection<string, array>
     */
    public static function merge(array $rows): Collection
    {
        return collect($rows)->where('status', 'valid')->pluck('payload')
            ->groupBy(fn (array $row) => self::key($row['name'], $row['term_number'], $row['grade_level']))
            ->map(function (Collection $group) {
                $weeks = $group->pluck('week_number')->unique()->sort()->values()->all();

                return [
                    'weeks' => $weeks, 'week_number' => $weeks[0], 'grade_levels' => [$group[0]['grade_level']],
                    'status' => 'active', 'school_id' => null,
                ] + $group[0];
            });
    }

    /** @return array<string, int> keys of the subject's current skills */
    public static function existingKeys(Subject $subject): array
    {
        return Skill::query()->whereNull('school_id')->where('subject_id', $subject->id)->with(['grades', 'weeks'])->get()
            ->flatMap(fn (Skill $skill) => array_map(
                fn (int $grade) => self::key($skill->name, $skill->term_number, $grade), $skill->gradeLevels()))
            ->flip()->all();
    }

    private static function key(string $name, ?int $term, int $grade): string
    {
        return mb_strtolower(PlusSubjectRules::normalizeName($name)).'|'.$term.'|'.$grade;
    }

    private static function latinDigits(string $value): string
    {
        return strtr($value, array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range('0', '9')));
    }
}
