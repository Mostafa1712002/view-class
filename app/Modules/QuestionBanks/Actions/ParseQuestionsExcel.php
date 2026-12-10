<?php

namespace App\Modules\QuestionBanks\Actions;

use App\Models\ExamQuestion;
use App\Models\QuestionBank;
use App\Modules\QuestionBanks\Support\QuestionBankClassification;
use App\Support\FixedTermWeek;
use App\Support\RichText;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText as ExcelRichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\BaseDrawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class ParseQuestionsExcel
{
    private const OPTIONS = ['option_a', 'option_b', 'option_c', 'option_d', 'option_e'];

    private const LETTERS = ['أ', 'ب', 'ج', 'د', 'هـ'];

    private const TYPES = ['mcq', 'true_false', 'fill_blank', 'matching', 'short', 'essay'];

    private const DIFFICULTIES = [
        'سهل' => 1, 'easy' => 1, '1' => 1,
        'متوسط' => 2, 'medium' => 2, '2' => 2,
        'صعب' => 3, 'hard' => 3, '3' => 3,
    ];

    public function execute(UploadedFile $file, QuestionBank $bank, ?int $schoolId = null): array
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $path = $file->getRealPath();
        $records = match ($extension) {
            'csv', 'txt' => $this->readCsv($path),
            'xlsx', 'xls' => $this->readWorkbook($path),
            default => throw new \InvalidArgumentException(__('question_import.errors.invalid_file')),
        };

        $classification = new QuestionBankClassification($bank, $schoolId);
        $weeks = $classification->weeks();
        $weeksByName = $weeks->groupBy(fn ($week) => $this->normalize($week->name));
        $skillsByWeek = $classification->skills($weeks)->groupBy(QuestionBankClassification::weekField());
        $labels = array_combine(self::TYPES, array_map(fn ($type) => __("questions.types.$type", [], 'ar'), self::TYPES));
        $types = array_flip(array_map($this->normalize(...), $labels)) + array_combine(self::TYPES, self::TYPES) + [
            'صح او خطا' => 'true_false',
            'مقالي' => 'essay',
            'توصيل' => 'matching',
            'اكمل الفراغ' => 'fill_blank',
            'املا الفراغ' => 'fill_blank',
        ];

        $rows = [];
        foreach ($records as $number => [$data, $headers, $problems, $hasImage]) {
            $rows[] = $this->buildRow($number, $data, $headers, $problems, $hasImage, $types, $labels, $weeksByName, $skillsByWeek);
        }

        return $rows;
    }

    private function readCsv(string $path): iterable
    {
        $handle = fopen($path, 'r');
        if (! $handle || ! mb_check_encoding(file_get_contents($path), 'UTF-8')) {
            throw new \RuntimeException(__('question_import.errors.parse_failed'));
        }

        try {
            if (fread($handle, 3) !== "\xEF\xBB\xBF") {
                rewind($handle);
            }
            [$columns, $headers] = $this->mapHeaders(fgetcsv($handle, escape: '') ?: []);
            for ($number = 2; ($record = fgetcsv($handle, escape: '')) !== false; $number++) {
                $data = [];
                foreach ($columns as $key => $index) {
                    $data[$key] = $record[$index] ?? null;
                }
                if (array_filter($data, fn ($value) => $this->hasText($value))) {
                    yield $number => [$data, $headers, [], false];
                }
            }
        } finally {
            fclose($handle);
        }
    }

    private function readWorkbook(string $path): iterable
    {
        if (! class_exists(IOFactory::class)) {
            throw new \RuntimeException(__('question_import.errors.missing_library'));
        }

        $reader = IOFactory::createReaderForFile($path);
        $sheetNames = $reader->listWorksheetNames($path);
        $arabicName = __('question_import.sheets.questions', [], 'ar');
        $name = match (true) {
            in_array($arabicName, $sheetNames, true) => $arabicName,
            in_array('Questions', $sheetNames, true) => 'Questions',
            default => $sheetNames[0],
        };
        $reader->setReadDataOnly(false)->setReadEmptyCells(false)->setIncludeCharts(false)->setLoadSheetsOnly($name);
        $book = $reader->load($path);

        try {
            $sheet = $book->getSheet(0);
            $rawHeaders = [];
            foreach ($sheet->getRowIterator(1, 1)->current()->getCellIterator(iterateOnlyExistingCells: true) as $cell) {
                $value = $cell->getValue();
                if (is_string($value) && $cell->getDataType() !== DataType::TYPE_FORMULA) {
                    $rawHeaders[$cell->getColumn()] = $value;
                } elseif ($value instanceof ExcelRichText) {
                    $rawHeaders[$cell->getColumn()] = $value->getPlainText();
                }
            }
            [$columns, $headers] = $this->mapHeaders($rawHeaders);

            // A picture floats over the sheet: report it on its row, or on the question above an empty row.
            $images = [];
            foreach ($sheet->getDrawingCollection() as $drawing) {
                [, $row] = Coordinate::coordinateFromString($drawing->getCoordinates());
                $row = min((int) $row, $sheet->getHighestDataRow());
                while ($row > 1 && ! array_filter($columns, fn ($column) => $sheet->cellExists($column.$row)
                    && ! in_array($sheet->getCell($column.$row)->getValue(), [null, ''], true))) {
                    $row--;
                }
                $images[$row] = true;
            }

            $lastRow = $sheet->getHighestDataRow();
            for ($number = 2; $number <= $lastRow; $number++) {
                $data = [];
                $problems = [];
                foreach ($columns as $key => $column) {
                    $address = $column.$number;
                    if (! $sheet->cellExists($address)) {
                        continue;
                    }
                    [$value, $problem] = $this->readCell($sheet->getCell($address), $sheet);
                    $data[$key] = $value;
                    if ($problem !== null) {
                        $problems[$key] = $problem;
                    }
                }
                if ($problems !== [] || array_filter($data, fn ($value) => $this->hasText($value))) {
                    yield $number => [$data, $headers, $problems, isset($images[$number])];
                }
            }
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function readCell(Cell $cell, Worksheet $sheet): array
    {
        $value = $cell->getValue();
        $type = $cell->getDataType();
        if ($value instanceof BaseDrawing || $type === DataType::TYPE_DRAWING_IN_CELL) {
            return [null, 'image_unsupported'];
        }
        if ($type === DataType::TYPE_FORMULA || $type === DataType::TYPE_ERROR) {
            return [(string) $value, $type === DataType::TYPE_FORMULA ? 'formula' : 'cell_error'];
        }
        if ($value === null || $value === '') {
            return [null, null];
        }

        $text = match ($type) {
            DataType::TYPE_NUMERIC => $cell->getFormattedValue(),
            DataType::TYPE_BOOL => $value ? 'TRUE' : 'FALSE',
            default => (string) $value,
        };
        if ($type === DataType::TYPE_NUMERIC && Date::isDateTime($cell, $value)) {
            return [$text, 'date'];
        }
        $font = $sheet->getParent()->getCellXfByIndex($cell->getXfIndex())->getFont();
        if ($font->getSuperscript() || $font->getSubscript()) {
            return [$text, 'raised_text'];
        }
        if ($value instanceof ExcelRichText) {
            foreach ($value->getRichTextElements() as $run) {
                $font = $run->getFont();
                if ($font !== null && ($font->getSuperscript() || $font->getSubscript())) {
                    return [$text, 'raised_text'];
                }
            }
        }

        return [$text, null];
    }

    private function mapHeaders(array $raw): array
    {
        $arabic = __('question_import.columns', [], 'ar');
        $keys = [...array_keys($arabic), 'question_code', 'question_content_type', 'explanation'];
        $lookup = array_combine($keys, $keys) + array_flip($arabic);
        $columns = [];
        $headers = [];
        foreach ($raw as $index => $label) {
            $label = preg_replace('/[\p{Cf}*]/u', '', $label) ?? $label;
            $label = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $label) ?? $label;
            $normalized = preg_replace('/[\s\p{Z}]+/u', ' ', $label) ?? $label;
            $key = $lookup[mb_strtolower($normalized)] ?? null;
            if ($key !== null && ! isset($columns[$key])) {
                $columns[$key] = $index;
                $headers[$key] = $label;
            }
        }
        $missing = array_diff(['question_type', 'question_text'], array_keys($columns));
        if ($missing !== []) {
            throw new \RuntimeException(__('question_import.errors.bad_format', [
                'columns' => implode('، ', array_map(fn ($key) => $arabic[$key], $missing)),
            ]));
        }

        return [$columns, $headers + $arabic];
    }

    private function normalize(?string $value): string
    {
        $value = $value ?? '';
        $value = preg_replace('/[\p{Cf}\p{M}ـ]/u', '', $value) ?? $value;
        $value = preg_replace('/[\s\p{Z}]+/u', ' ', $value) ?? $value;

        return mb_strtolower(trim(strtr($value, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ])));
    }

    private function hasText(?string $value): bool
    {
        return $value !== null && preg_match('/[^\s\p{Z}\p{Cf}]/u', $value) !== 0;
    }

    private function buildRow(
        int $number,
        array $data,
        array $headers,
        array $problems,
        bool $hasImage,
        array $types,
        array $labels,
        Collection $weeksByName,
        Collection $skillsByWeek,
    ): array {
        $row = ['rowNumber' => $number];
        foreach (['question_code', 'question_type', 'question_content_type', 'question_text', ...self::OPTIONS,
            'correct_answer', 'difficulty', 'explanation', 'week', 'skill'] as $key) {
            $value = $data[$key] ?? null;
            $row[$key === 'difficulty' ? 'difficulty_raw' : $key] = $this->hasText($value) ? trim($value) : null;
        }

        $errors = [];
        $add = function (string $message, string $key, array $replacements = []) use (&$errors, $data, $headers) {
            $errors[] = __("question_import.validation.$message", $replacements + [
                'column' => $headers[$key] ?? $key,
                'value' => $data[$key] ?? '',
            ]);
        };
        foreach ($problems as $key => $problem) {
            if ($problem !== 'image_unsupported') {
                $add($problem, $key);
            }
        }

        $type = $types[$this->normalize($row['question_type'])] ?? null;
        if (! isset($problems['question_type'])) {
            if ($type === null) {
                $add($row['question_type'] === null ? 'required' : 'not_accepted', 'question_type', [
                    'accepted' => implode('، ', $labels),
                ]);
            } else {
                $row['question_type'] = $type;
            }
        }

        $contentType = strtolower(trim($row['question_content_type'] ?? 'text'));
        $row['question_content_type'] = $contentType;
        if (! isset($problems['question_content_type']) && ! in_array($contentType, ['text', 'image', 'mixed'], true)) {
            $add('invalid_content_type', 'question_content_type');
        }
        if (in_array('image_unsupported', $problems, true) || in_array($contentType, ['image', 'mixed'], true)) {
            $errors[] = __('question_import.validation.image_unsupported');
        } elseif ($hasImage) {
            $errors[] = __('question_import.validation.floating_image');
        }
        if ($contentType !== 'image' && ! isset($problems['question_text']) && $row['question_text'] === null) {
            $add('required', 'question_text', ['accepted' => __('question_import.validation.accepted.text')]);
        }

        foreach (['question_text', ...self::OPTIONS, 'correct_answer', 'explanation'] as $key) {
            if (! isset($problems[$key]) && strlen($data[$key] ?? '') > 60000) {
                $add('too_long', $key);
            }
        }
        $level = $this->normalize($row['difficulty_raw']);
        $row['difficulty'] = self::DIFFICULTIES[$level] ?? 1;
        if (! isset($problems['difficulty']) && $row['difficulty_raw'] !== null && ! isset(self::DIFFICULTIES[$level])) {
            $add('not_accepted', 'difficulty', [
                'accepted' => implode('، ', array_map(fn ($n) => __("questions.difficulty.$n", [], 'ar'), [1, 2, 3])),
            ]);
        }

        $weekField = QuestionBankClassification::weekField();
        $row[$weekField] = null;
        $row['skill_id'] = null;
        $weekInvalid = isset($problems['week']);
        if (! $weekInvalid && $row['week'] !== null) {
            $week = $this->normalize($row['week']);
            if (FixedTermWeek::enabled() && ctype_digit($week)) {
                $week = $this->normalize(FixedTermWeek::weekLabel((int) $week));
            }
            $matches = $weeksByName->get($week, collect());
            if ($matches->count() === 1) {
                $row[$weekField] = $matches->first()->id;
            } else {
                $weekInvalid = true;
                $accepted = FixedTermWeek::enabled() ? 'fixed_week' : 'week';
                $add('week_missing', 'week', ['accepted' => __("question_import.validation.accepted.$accepted")]);
            }
        }
        if (! $weekInvalid && ! isset($problems['skill']) && $row['skill'] !== null) {
            $weekId = $row[$weekField];
            $skills = $skillsByWeek->get($weekId, collect());
            if (FixedTermWeek::enabled() && $weekId !== null) {
                $skills = $skills->concat($skillsByWeek->get('', collect()));
            }
            $skills = $skills->unique('id')->filter(fn ($skill) => trim($skill->name) !== '');
            $value = trim($row['skill']);
            $exact = $skills->filter(
                fn ($skill) => trim($skill->name) === $value
                    || QuestionBankClassification::numberedSkillLabel($skill) === $value,
            );
            $matches = $exact->isNotEmpty() ? $exact : $skills->filter(
                fn ($skill) => $this->normalize($skill->name) === $this->normalize($row['skill']),
            );
            if ($matches->count() === 1) {
                $row['skill_id'] = $matches->first()->id;
            } elseif ($matches->isEmpty()) {
                $add('skill_missing', 'skill');
            } else {
                $add('skill_duplicate', 'skill');
            }
        }

        $answer = isset($problems['question_type']) ? null : $this->buildAnswer($type, $row, $problems, $headers, $add, $errors);
        $row['status'] = $errors === [] ? 'valid' : 'invalid';
        $row['errors'] = $errors;
        $row['answer_data'] = $errors === [] ? $answer : null;

        return $row;
    }

    private function buildAnswer(?string $type, array $row, array $problems, array $headers, callable $add, array &$errors): ?array
    {
        $options = [];
        foreach (self::OPTIONS as $index => $key) {
            if (! isset($problems[$key]) && $row[$key] !== null) {
                $options[$index] = RichText::fromPlain($row[$key]);
            }
        }
        if ($type === 'mcq' && count($options) < 2 && ! array_intersect_key($problems, array_flip(self::OPTIONS))) {
            $errors[] = __('question_import.validation.options_min', ['count' => count($options)]);
        }
        if (in_array($type, ['fill_blank', 'matching', 'short', 'essay'], true) && $options !== []) {
            $errors[] = __('question_import.validation.options_unused', [
                'value' => implode('، ', array_map(fn ($option) => "«{$option}»", $options)),
            ]);
        }
        if (isset($problems['correct_answer']) || $type === null) {
            return null;
        }

        $value = $row['correct_answer'];
        if (in_array($type, ['short', 'essay'], true)) {
            return ['model_answer' => $value];
        }
        $letters = implode('، ', $options === [] ? self::LETTERS : array_intersect_key(self::LETTERS, $options));
        $acceptedKey = $type === 'mcq' ? 'letters' : $type;
        $accepted = ['accepted' => __("question_import.validation.accepted.$acceptedKey", ['letters' => $letters])];
        if ($value === null) {
            $add('required', 'correct_answer', $accepted);

            return null;
        }

        if ($type === 'mcq') {
            $letter = rtrim(preg_replace('/[.)\-:]$/', '', $this->normalize($value)));
            $index = array_search($letter, ['a', 'b', 'c', 'd', 'e'], true);
            if ($index === false) {
                $index = array_search($letter, ['ا', 'ب', 'ج', 'د', 'ه'], true);
            }
            if ($index !== false) {
                $key = self::OPTIONS[$index];
                if (isset($problems[$key])) {
                    return null;
                }
                if (! isset($options[$index])) {
                    $add('empty_option', 'correct_answer', ['option' => $headers[$key], 'letters' => $letters]);

                    return null;
                }

                return ['options' => array_values($options), 'correct' => array_search($index, array_keys($options), true)];
            }
        } elseif ($type === 'true_false') {
            $truth = ExamQuestion::truthValue($this->normalize($value));
            if ($truth !== null) {
                return ['correct' => $truth ? 'true' : 'false'];
            }
        } elseif ($type === 'fill_blank') {
            $parts = array_map('trim', explode('|', $value));
            $blanks = array_values(array_filter($parts, $this->hasText(...)));
            if ($blanks === []) {
                $add('required', 'correct_answer', $accepted);

                return null;
            }
            if (count($blanks) === count($parts)) {
                return ['blanks' => $blanks];
            }
        } elseif ($type === 'matching') {
            $parts = array_map('trim', explode('|', $value));
            if (! $this->hasText(end($parts))) {
                array_pop($parts);
            }
            $pairs = [];
            foreach ($parts as $part) {
                $sides = array_map('trim', explode(str_contains($part, '=>') ? '=>' : '=', $part));
                // «>=» and «<=» belong to the text, not between the two sides.
                if (substr_count($part, '=') !== 1 || preg_match('/[<>]=/', $part) || count($sides) !== 2 || ! $this->hasText($sides[0]) || ! $this->hasText($sides[1])) {
                    break;
                }
                $pairs[] = ['left' => $sides[0], 'right' => $sides[1]];
            }
            if (count($pairs) >= 2 && count($pairs) === count($parts)) {
                return ['pairs' => $pairs];
            }
        }
        $add('not_accepted', 'correct_answer', $accepted);

        return null;
    }
}
