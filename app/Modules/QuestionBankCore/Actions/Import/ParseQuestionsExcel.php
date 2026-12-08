<?php

namespace App\Modules\QuestionBankCore\Actions\Import;

use App\Models\AcademicTerm;
use App\Models\BankQuestion;
use App\Models\ClassRoom;
use App\Models\QuestionBank;
use App\Models\StudyWeek;
use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Skill;
use App\Support\PlatformCalendar;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * #254 — parses the QB-rebuild import xlsx (Questions sheet) into normalized rows
 * and runs the full validation matrix from the card BEFORE any DB write.
 *
 * Each returned row carries:
 *   - rowNumber        : 1-based Excel row (data starts at 2)
 *   - status           : valid | invalid | duplicate
 *   - errors           : Arabic messages for invalid/duplicate rows
 *   - raw              : original cell values (for the error report)
 *   - + the resolved payload keys consumed by MapAnswerData/CreateQuestion:
 *       type, question_category, question_code, body_ar, explanation, points,
 *       difficulty, question_content_type, is_full_image_question, attachment_url,
 *       subject_id, grade_id, class_id, semester_id, week_id, skill_id,
 *       options_ar[], correct_index, correct, short_answer, essay_answer,
 *       blanks[], matching_left[], matching_right[]
 *
 * Passages (القطعة): a row whose question_type is «قطعة» (or "passage") opens a
 * passage; the rows right after it with question_category = passage are its
 * sub-questions, in sheet order. Any other row closes the passage. The passage row
 * carries is_passage=true; each sub-question carries passage_row (the passage's Excel
 * row) + passage_sort. A passage and its sub-questions are accepted or rejected together.
 *
 * Image support: the parser records *_image URLs (Method 1 — links) and validates
 * extension/URL shape. ZIP image bundles (Method 2) are NOT consumed here — see the
 * real-vs-stub note in the spec.
 */
final class ParseQuestionsExcel
{
    private const ALLOWED_TYPES = ['mcq', 'true_false', 'short', 'essay', 'matching', 'fill_blank'];

    private const ALLOWED_CATEGORIES = ['normal', 'tahsili', 'passage'];

    private const CATEGORY_ALIASES = ['عادي' => 'normal', 'تحصيلي' => 'tahsili', 'قطعة' => 'passage', 'قطعه' => 'passage'];

    /** question_type values that mark a passage row. */
    private const PASSAGE_TYPES = ['قطعة', 'قطعه', 'passage'];

    private const ALLOWED_IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp']; // no svg: it can carry script

    private const DIFFICULTY_MAP = [
        'سهل' => 1, 'easy' => 1, '1' => 1,
        'متوسط' => 2, 'medium' => 2, '2' => 2,
        'صعب' => 3, 'hard' => 3, '3' => 3,
    ];

    /** Lookup caches (name → id) keyed within the bank's scope. */
    private array $subjects = [];

    private array $skills = [];

    private array $semesters = [];

    private array $weeks = [];

    private array $weeksByTerm = [];

    private array $gradeLevels = [];

    private array $classes = [];

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws \RuntimeException on unreadable / wrong-format files.
     */
    public function execute(UploadedFile $file, QuestionBank $bank, ?int $schoolId): array
    {
        $this->loadLookups($bank, $schoolId);

        $spreadsheet = IOFactory::load($file->getRealPath());
        $sheet = $spreadsheet->getSheetByName('Questions') ?? $spreadsheet->getSheet(0);

        $rows = $sheet->toArray(null, true, true, true); // assoc by column letter
        if (count($rows) < 2) {
            return [];
        }

        // Header row (row 1) → map column-letter → normalized header name.
        $headerRow = $rows[1] ?? [];
        $colByHeader = [];
        foreach ($headerRow as $letter => $value) {
            $name = $this->normHeader($value);
            if ($name !== '') {
                $colByHeader[$name] = $letter;
            }
        }

        $embedded = $this->extractEmbeddedImages($sheet, $bank);

        $required = ['question_type', 'question_text', 'correct_answer'];
        $missingCols = array_values(array_diff($required, array_keys($colByHeader)));

        // Codes already present in the bank (duplicate-in-bank check).
        $existingCodes = BankQuestion::query()
            ->where('question_bank_id', $bank->id)
            ->whereNotNull('question_code')
            ->pluck('question_code')
            ->map(fn ($c) => mb_strtolower(trim((string) $c)))
            ->all();

        $seenInFile = [];
        $out = [];
        $openPassage = null; // index in $out of the passage whose sub-questions we are reading

        foreach ($rows as $rowNum => $cells) {
            if ($rowNum === 1) {
                continue; // header
            }
            // Skip fully empty rows.
            if (! $this->rowHasData($cells)) {
                continue;
            }

            // "public:" refs are only ever minted by extractEmbeddedImages(); a typed one
            // would point the question at an arbitrary public-disk file, so strip the
            // prefix and let validateImageRef() reject it like any bare filename.
            foreach ($colByHeader as $header => $letter) {
                $value = $cells[$letter] ?? '';
                if (str_ends_with($header, '_image') && ResolveImportImage::isEmbedded(ltrim((string) $value))) {
                    $cells[$letter] = substr(ltrim((string) $value), 7);
                }
            }
            // A picture embedded in a cell stands in for an empty *_image cell.
            foreach ($embedded[$rowNum] ?? [] as $letter => $ref) {
                if (trim((string) ($cells[$letter] ?? '')) === '') {
                    $cells[$letter] = $ref;
                }
            }

            $get = fn (string $header) => isset($colByHeader[$header])
                ? trim((string) ($cells[$colByHeader[$header]] ?? ''))
                : '';

            $raw = [];
            foreach ($colByHeader as $name => $letter) {
                $raw[$name] = trim((string) ($cells[$letter] ?? ''));
                if (ResolveImportImage::isEmbedded($raw[$name])) {
                    $raw[$name] = '[صورة مدمجة]';
                }
            }

            $errors = [];

            // Missing required columns is a file-level fault but reported per row.
            foreach ($missingCols as $mc) {
                $errors[] = "عمود مفقود في الملف: {$mc}";
            }

            if (in_array($this->norm($get('question_type')), self::PASSAGE_TYPES, true)) {
                $out[] = $this->passageRow($rowNum, $raw, $errors, $get);
                $openPassage = array_key_last($out);

                continue;
            }

            $code = $get('question_code');
            $category = $this->resolveCategory($get('question_category'), $errors);
            if ($category !== 'passage') {
                $openPassage = null;
            }
            $type = mb_strtolower($get('question_type'));
            if (! in_array($type, self::ALLOWED_TYPES, true)) {
                $errors[] = 'نوع سؤال غير مدعوم: '.($type ?: '(فارغ)');
                $type = $type ?: null;
            }

            $isFullImage = $this->boolish($get('is_full_image_question'));
            $body = $get('question_text');
            $questionImage = $get('question_image');

            // Image-extension / URL validation for the question image.
            if ($questionImage !== '') {
                $this->validateImageRef($questionImage, 'question_image', $errors);
            }

            // No text and no image.
            if ($body === '' && $questionImage === '') {
                $errors[] = 'سؤال بدون نص وبدون صورة.';
            }
            // Full-image question requires a code.
            if ($isFullImage && $code === '') {
                $errors[] = 'سؤال صورة كاملة بدون كود.';
            }

            // Classification lookups (by name, scope-aware).
            $subjectId = $this->resolveLookup($this->subjects, $get('subject'), 'مادة', $errors, optional: true);
            $gradeId = $this->resolveGrade($get('grade'), $errors);
            $semesterId = $this->resolveLookup($this->semesters, $get('semester'), 'فصل دراسي', $errors, optional: true);
            $weekId = $this->resolveWeek($get('week'), $semesterId, $errors);
            $skillId = $this->resolveLookup($this->skills, $get('skill'), 'مهارة', $errors, optional: true);
            $classId = $this->resolveLookup($this->classes, $get('class'), 'فصل', $errors, optional: true);

            $difficulty = $this->resolveDifficulty($get('difficulty_level'), $errors);
            $points = $this->resolveScore($get('score'));

            // Per-type answer resolution + validation.
            $answerPayload = $type ? $this->resolveAnswers($type, $cells, $colByHeader, $get, $errors) : [];

            // Duplicate code checks.
            $status = 'valid';
            if ($code !== '') {
                $lc = mb_strtolower($code);
                if (isset($seenInFile[$lc])) {
                    $errors[] = "كود مكرر داخل الملف: {$code}";
                    $status = 'duplicate';
                } elseif (in_array($lc, $existingCodes, true)) {
                    $errors[] = "كود مكرر داخل البنك: {$code}";
                    $status = 'duplicate';
                }
                $seenInFile[$lc] = true;
            }

            if (! empty($errors) && $status !== 'duplicate') {
                $status = 'invalid';
            }

            $contentType = $this->contentType($body, $questionImage, $isFullImage);

            $out[] = array_merge([
                'rowNumber' => $rowNum,
                'status' => $status,
                'errors' => $errors,
                'raw' => $raw,
                // payload
                'question_category' => $category,
                'question_code' => $code !== '' ? $code : null,
                'type' => $type,
                'body_ar' => $body !== '' ? $body : null,
                'explanation' => $get('explanation') !== '' ? $get('explanation') : null,
                'difficulty' => $difficulty,
                'points' => $points,
                'is_full_image_question' => $isFullImage,
                'question_content_type' => $contentType,
                'attachment_url' => $questionImage !== '' ? $questionImage : null,
                'subject_id' => $subjectId,
                'grade_id' => $gradeId,
                'class_id' => $classId,
                'semester_id' => $semesterId,
                'week_id' => $weekId,
                'skill_id' => $skillId,
            ], $answerPayload, $category === 'passage' ? [
                'passage_row' => $openPassage !== null ? $out[$openPassage]['rowNumber'] : null,
                'passage_sort' => $openPassage !== null ? ++$out[$openPassage]['children'] : null,
            ] : []);
        }

        return $this->checkPassages($out);
    }

    // ── passages ────────────────────────────────────────────────────────────

    private function passageRow(int $rowNum, array $raw, array $errors, callable $get): array
    {
        $text = $get('question_text');
        $image = $get('question_image');
        if ($image !== '') {
            $this->validateImageRef($image, 'question_image', $errors);
        }
        if ($text === '' && $image === '') {
            $errors[] = 'قطعة بدون نص وبدون صورة.';
        }
        $semesterId = $this->resolveLookup($this->semesters, $get('semester'), 'فصل دراسي', $errors, optional: true);
        $payload = [
            'is_passage' => true,
            'children' => 0,
            'passage_code' => $get('question_code') !== '' ? $get('question_code') : null,
            'passage_text' => $text,
            'attachment_url' => $image !== '' ? $image : null,
            'subject_id' => $this->resolveLookup($this->subjects, $get('subject'), 'مادة', $errors, optional: true),
            'semester_id' => $semesterId,
            'week_id' => $this->resolveWeek($get('week'), $semesterId, $errors),
            'skill_id' => $this->resolveLookup($this->skills, $get('skill'), 'مهارة', $errors, optional: true),
            'difficulty' => $this->resolveDifficulty($get('difficulty_level'), $errors),
        ];

        return ['rowNumber' => $rowNum, 'status' => 'valid', 'errors' => $errors, 'raw' => $raw] + $payload;
    }

    /**
     * Structural checks once every row is read: orphan sub-questions, empty passages,
     * and all-or-nothing per passage so a passage never imports with a hole in it.
     *
     * @param  array<int,array<string,mixed>>  $out
     * @return array<int,array<string,mixed>>
     */
    private function checkPassages(array $out): array
    {
        $blocks = []; // passage rowNumber => [indexes in $out]
        foreach ($out as $i => $r) {
            if (! empty($r['is_passage'])) {
                $blocks[$r['rowNumber']] = [$i];
                if ($r['children'] === 0) {
                    $out[$i]['errors'][] = 'قطعة بدون أسئلة فرعية: اكتب أسئلتها في الصفوف التالية مباشرة مع question_category = passage.';
                }
            } elseif (($r['question_category'] ?? null) === 'passage') {
                if ($r['passage_row'] === null) {
                    $out[$i]['errors'][] = 'سؤال قطعة (question_category = passage) بدون صف قطعة قبله.';
                    $out[$i]['status'] = 'invalid'; // even a duplicate: policy "new" must not import it standalone
                } else {
                    $blocks[$r['passage_row']][] = $i;
                }
            }
        }

        foreach ($out as $i => $r) {
            if (! empty($out[$i]['errors']) && $out[$i]['status'] === 'valid') {
                $out[$i]['status'] = 'invalid';
            }
        }

        foreach ($blocks as $passageRow => $idx) {
            $bad = array_values(array_filter($idx, fn ($i) => $out[$i]['status'] === 'invalid'));
            if ($bad === []) {
                continue;
            }
            $badRows = implode('، ', array_map(fn ($i) => $out[$i]['rowNumber'], $bad));
            foreach ($idx as $i) {
                if (! in_array($i, $bad, true)) {
                    $out[$i]['errors'][] = "لم تُستورد القطعة (الصف {$passageRow}) لأن صفوفها بها أخطاء: {$badRows}.";
                    $out[$i]['status'] = 'invalid';
                }
            }
        }

        return $out;
    }

    // ── answer resolution ───────────────────────────────────────────────────

    /**
     * Translate the Excel answer columns into the keys MapAnswerData reads.
     */
    private function resolveAnswers(string $type, array $cells, array $colByHeader, callable $get, array &$errors): array
    {
        return match ($type) {
            'mcq' => $this->resolveMcq($cells, $colByHeader, $get, $errors),
            'true_false' => $this->resolveTrueFalse($get, $errors),
            'short' => ['short_answer' => $this->requireModelAnswer($get, $errors)],
            'essay' => ['essay_answer' => $this->requireModelAnswer($get, $errors)],
            'fill_blank' => $this->resolveFillBlank($get, $errors),
            'matching' => $this->resolveMatching($get, $errors),
            default => [],
        };
    }

    private function resolveMcq(array $cells, array $colByHeader, callable $get, array &$errors): array
    {
        $options = [];
        $optionImages = [];
        for ($i = 1; $i <= 5; $i++) {
            $text = isset($colByHeader["answer_{$i}_text"])
                ? trim((string) ($cells[$colByHeader["answer_{$i}_text"]] ?? ''))
                : '';
            $img = isset($colByHeader["answer_{$i}_image"])
                ? trim((string) ($cells[$colByHeader["answer_{$i}_image"]] ?? ''))
                : '';
            if ($img !== '') {
                $this->validateImageRef($img, "answer_{$i}_image", $errors);
            }
            if ($text !== '' || $img !== '') {
                if ($img !== '') {
                    $optionImages[count($options)] = $img; // dense index, matches correct_index
                }
                $options[] = $text;
            }
        }

        if (count($options) < 2) {
            $errors[] = 'سؤال اختيار بدون اختيارات كافية (خياران على الأقل).';
        }

        $correctIndex = $this->parseCorrectIndex($get('correct_answer'), count($options));
        if ($correctIndex === null) {
            $errors[] = 'إجابة صحيحة غير موجودة أو خارج نطاق الخيارات.';
        }

        return ['options_ar' => $options, 'option_images' => $optionImages, 'correct_index' => $correctIndex];
    }

    private function resolveTrueFalse(callable $get, array &$errors): array
    {
        $raw = $this->norm($this->westernDigits($get('correct_answer')));
        $true = in_array($raw, ['true', '1', 'صح', 'صحيح', 'نعم', 'yes', 't'], true);
        $false = in_array($raw, ['false', '0', 'خطأ', 'خاطئة', 'خطا', 'لا', 'no', 'f'], true);
        if (! $true && ! $false) {
            $errors[] = 'سؤال صح وخطأ بإجابة غير صحيحة (true/false).';

            return ['correct' => null];
        }

        return ['correct' => $true ? 'true' : 'false'];
    }

    private function requireModelAnswer(callable $get, array &$errors): ?string
    {
        $a = $get('correct_answer');
        if ($a === '') {
            $errors[] = 'إجابة صحيحة (نموذجية) غير موجودة.';

            return null;
        }

        return $a;
    }

    private function resolveFillBlank(callable $get, array &$errors): array
    {
        $blanks = array_values(array_filter(array_map('trim', explode('|', $get('correct_answer'))), fn ($v) => $v !== ''));
        if (count($blanks) < 1) {
            $errors[] = 'سؤال املأ الفراغ بدون إجابات.';
        }

        return ['blanks' => $blanks];
    }

    private function resolveMatching(callable $get, array &$errors): array
    {
        $left = [];
        $right = [];
        foreach (explode('|', $get('correct_answer')) as $pair) {
            $pair = trim($pair);
            if ($pair === '' || ! str_contains($pair, '=>')) {
                continue;
            }
            [$r, $l] = array_map('trim', explode('=>', $pair, 2));
            if ($l !== '' && $r !== '') {
                $left[] = $l;
                $right[] = $r;
            }
        }
        if (count($left) < 2) {
            $errors[] = 'سؤال توصيل بأقل من زوجين صحيحين (يمين=>يسار).';
        }

        return ['matching_left' => $left, 'matching_right' => $right];
    }

    private function parseCorrectIndex(string $value, int $optionCount): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        // Letter A..E
        $value = $this->westernDigits($value);
        $upper = strtoupper(rtrim($value, ".)-: "));
        // Latin letters, plus the Arabic option labels teachers use (أ ب ج د هـ).
        $letters = ['A' => 0, 'B' => 1, 'C' => 2, 'D' => 3, 'E' => 4,
            'أ' => 0, 'ا' => 0, 'ب' => 1, 'ج' => 2, 'د' => 3, 'ه' => 4, 'هـ' => 4];
        if (isset($letters[$upper])) {
            $idx = $letters[$upper];
        } elseif (is_numeric($value)) {
            $idx = ((int) $value) - 1; // 1-based in the sheet
        } else {
            return null;
        }

        return ($idx >= 0 && $idx < $optionCount) ? $idx : null;
    }

    // ── lookups ─────────────────────────────────────────────────────────────

    private function loadLookups(QuestionBank $bank, ?int $schoolId): void
    {
        $effSchool = $schoolId ?? $bank->school_id;

        $this->subjects = $this->keyByName(
            Subject::query()
                ->where('is_active', true)
                ->when($effSchool, fn ($q) => $q->where(fn ($w) => $w->where('school_id', $effSchool)->orWhereNull('school_id')))
                ->get(['id', 'name', 'name_en', 'short_name_ar', 'short_name_en']),
            ['name', 'name_en', 'short_name_ar', 'short_name_en']
        );

        $this->skills = $this->keyByName(
            Skill::query()
                ->when($effSchool, fn ($q) => $q->where(fn ($w) => $w->where('school_id', $effSchool)->orWhereNull('school_id')))
                ->get(['id', 'name']),
            ['name']
        );

        $preferSchool = $effSchool !== null && PlatformCalendar::enabled();
        $this->semesters = $this->keyByName(
            AcademicTerm::query()
                ->forSchool($effSchool)
                ->get(['id', 'name']),
            ['name'],
            $preferSchool
        );

        $weekQuery = StudyWeek::query();
        if ($effSchool) {
            // study_weeks.academic_term_id → academic_terms → academic_years.school_id
            $termIds = AcademicTerm::query()
                ->forSchool($effSchool)
                ->pluck('id');
            $weekQuery->whereIn('academic_term_id', $termIds);
            if ($preferSchool) {
                $weekQuery->with('term.academicYear');
            }
        }
        $weeks = $weekQuery->get(PlatformCalendar::enabled() ? ['id', 'name', 'academic_term_id'] : ['id', 'name']);
        if ($preferSchool) {
            $weeks = $weeks->sortBy(fn (StudyWeek $week) => $week->term->academicYear->school_id === null);
        }
        $this->weeks = $this->keyByName($weeks, ['name'], $preferSchool);
        $this->weeksByTerm = PlatformCalendar::enabled()
            ? $weeks->groupBy('academic_term_id')->map(fn ($termWeeks) => $this->keyByName($termWeeks, ['name']))->all()
            : [];

        $classQuery = ClassRoom::query()->where('is_active', true);
        if ($effSchool) {
            $classQuery->whereHas('section', fn ($q) => $q->where('school_id', $effSchool));
        }
        $classes = $classQuery->get(['id', 'name', 'grade_level']);
        $this->classes = $this->keyByName($classes, ['name']);
        $this->gradeLevels = $classes->pluck('grade_level')->map(fn ($g) => (string) $g)->unique()->all();
    }

    private function keyByName($collection, array $fields, bool $firstWins = false): array
    {
        $map = [];
        foreach ($collection as $item) {
            foreach ($fields as $f) {
                $val = $this->norm($item->{$f} ?? '');
                if ($val !== '' && (! $firstWins || ! isset($map[$val]))) {
                    $map[$val] = $item->id;
                }
            }
        }

        return $map;
    }

    private function resolveWeek(string $name, ?int $termId, array &$errors): ?int
    {
        $weeks = PlatformCalendar::enabled() && $termId !== null ? ($this->weeksByTerm[$termId] ?? []) : $this->weeks;

        return $this->resolveLookup($weeks, $name, 'أسبوع', $errors, optional: true);
    }

    private function resolveLookup(array $map, string $value, string $label, array &$errors, bool $optional = false): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $key = $this->norm($value);
        if (isset($map[$key])) {
            return $map[$key];
        }
        $errors[] = "{$label} غير موجودة: {$value}";

        return null;
    }

    private function resolveGrade(string $value, array &$errors): ?int
    {
        $value = $this->westernDigits(trim($value));
        if ($value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            $errors[] = "صف غير صحيح: {$value}";

            return null;
        }
        // grade_id here is the grade_level integer (matches manual create form).
        if (! empty($this->gradeLevels) && ! in_array($value, $this->gradeLevels, true)) {
            $errors[] = "صف غير موجود: {$value}";

            return null;
        }

        return (int) $value;
    }

    private function resolveDifficulty(string $value, array &$errors): int
    {
        $value = $this->norm($this->westernDigits($value));
        if ($value === '') {
            return 1;
        }
        if (! isset(self::DIFFICULTY_MAP[$value])) {
            $errors[] = "مستوى صعوبة غير صحيح: {$value}";

            return 1;
        }

        return self::DIFFICULTY_MAP[$value];
    }

    private function resolveScore(string $value): float
    {
        $value = $this->westernDigits(trim($value));

        return ($value !== '' && is_numeric($value)) ? (float) $value : 1.0;
    }

    private function resolveCategory(string $value, array &$errors): string
    {
        $value = $this->norm($value);
        $value = self::CATEGORY_ALIASES[$value] ?? $value;
        if ($value === '') {
            return 'normal';
        }
        if (! in_array($value, self::ALLOWED_CATEGORIES, true)) {
            $errors[] = "تصنيف غير مدعوم: {$value}";

            return 'normal';
        }

        return $value;
    }

    private function validateImageRef(string $ref, string $field, array &$errors): void
    {
        if (ResolveImportImage::isEmbedded($ref)) {
            return;
        }
        // A URL (downloaded at confirm) or a picture embedded in the cell. Bare
        // filenames can't be resolved (no ZIP bundle), so reject them up front.
        $isUrl = (bool) filter_var($ref, FILTER_VALIDATE_URL);
        $path = $isUrl ? parse_url($ref, PHP_URL_PATH) : $ref;
        $ext = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));

        if (! $isUrl) {
            $errors[] = "الصورة في ({$field}) يجب أن تكون رابطًا كاملًا (https://…) أو صورة مدمجة داخل الخلية: {$ref}";

            return;
        }
        if ($ext !== '' && ! in_array($ext, self::ALLOWED_IMAGE_EXT, true)) {
            $errors[] = "امتداد صورة غير مدعوم ({$field}): .{$ext}";
        }
    }

    private function contentType(string $body, string $image, bool $isFullImage): string
    {
        if ($isFullImage) {
            return 'image';
        }
        if ($body !== '' && $image !== '') {
            return 'mixed';
        }
        if ($image !== '') {
            return 'image';
        }

        return 'text';
    }

    private function boolish(string $value): bool
    {
        return in_array($this->norm($value), ['1', 'yes', 'true', 'نعم', 'صح'], true);
    }

    private function rowHasData(array $cells): bool
    {
        foreach ($cells as $v) {
            if (trim((string) $v) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Pictures a teacher pasted into the sheet, keyed [row][column letter] => "public:<path>".
     * They are stored right away; unconfirmed previews leave a few orphan files at most.
     *
     * @return array<int,array<string,string>>
     */
    private function extractEmbeddedImages(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, QuestionBank $bank): array
    {
        $out = [];
        foreach ($sheet->getDrawingCollection() as $drawing) {
            if (! $drawing instanceof \PhpOffice\PhpSpreadsheet\Worksheet\Drawing) {
                continue;
            }
            // Trust the decoded bytes, not the declared extension.
            $bytes = @file_get_contents($drawing->getPath());
            $info = $bytes ? @getimagesizefromstring($bytes) : false;
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
            if ($ext === null || strlen($bytes) > 5 * 1024 * 1024) {
                continue;
            }
            [$col, $row] = Coordinate::coordinateFromString($drawing->getCoordinates());
            $path = "bank-questions/{$bank->id}/imports/".bin2hex(random_bytes(10)).'.'.$ext;
            \Illuminate\Support\Facades\Storage::disk('public')->put($path, $bytes);
            $out[(int) $row][$col] = 'public:'.$path;
        }

        return $out;
    }

    /** "Question Text" / "question-text " → question_text. */
    private function normHeader($value): string
    {
        return preg_replace('/[\s\-]+/u', '_', $this->norm(str_replace("\u{FEFF}", '', (string) $value)));
    }

    private function westernDigits(string $value): string
    {
        return strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', ',' => '.',
        ]);
    }

    private function norm($value): string
    {
        return mb_strtolower(trim((string) $value));
    }
}
