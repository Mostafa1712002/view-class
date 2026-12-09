<?php

namespace App\Modules\QuestionBankCore\Actions\Import;

use App\Models\AcademicTerm;
use App\Models\StudyWeek;
use App\Models\Subject;
use App\Support\FixedTermWeek;
use App\Support\PlatformCalendar;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Parses the skills import xlsx into normalized, validated rows before any DB write.
 * Each returned row carries:
 *   - rowNumber : 1-based Excel row (data starts at 2)
 *   - status    : valid | invalid
 *   - errors    : Arabic messages
 *   - raw       : original cell values (for the preview / error display)
 *   - payload   : the resolved Skill attributes (only when valid)
 *
 * Subject names are resolved within the caller's school scope. Semester and week
 * names use the same scope in dated mode, and map to fixed numbers in fixed mode.
 */
final class ParseSkillsExcel
{
    public const COLUMNS = ['skill_name', 'subject', 'grade', 'semester', 'week', 'status'];

    private array $subjects = [];

    private array $semesters = [];

    private array $weeks = [];

    /**
     * @return array<int,array<string,mixed>>
     */
    public function execute(UploadedFile $file, ?int $schoolId): array
    {
        $this->loadLookups($schoolId);

        $sheet = IOFactory::load($file->getRealPath())->getSheet(0);
        $rows = $sheet->toArray(null, true, true, false); // 0-indexed columns

        if (count($rows) < 2) {
            return [];
        }

        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $rows[0]);
        $colIndex = [];
        foreach (self::COLUMNS as $name) {
            $idx = array_search($name, $header, true);
            $colIndex[$name] = $idx === false ? null : $idx;
        }

        $parsed = [];
        for ($r = 1; $r < count($rows); $r++) {
            $raw = $rows[$r];
            // skip fully-empty rows
            if (count(array_filter($raw, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $parsed[] = $this->parseRow($r + 1, $raw, $colIndex, $schoolId);
        }

        return $parsed;
    }

    private function parseRow(int $rowNumber, array $raw, array $colIndex, ?int $schoolId): array
    {
        $get = fn (string $name) => $colIndex[$name] === null ? '' : trim((string) ($raw[$colIndex[$name]] ?? ''));
        $errors = [];

        $name = $get('skill_name');
        if ($name === '') {
            $errors[] = 'اسم المهارة مطلوب.';
        }

        // subject (required, resolved by name)
        $subjectName = $get('subject');
        $subject = null;
        if ($subjectName === '') {
            $errors[] = 'المادة مطلوبة.';
        } else {
            $subject = $this->subjects[$this->norm($subjectName)] ?? null;
            if ($subject === null) {
                $errors[] = "المادة «{$subjectName}» غير موجودة في النظام.";
            }
        }

        $platform = (bool) config('awwal_plus.sync');
        $gradeRaw = $get('grade');
        $grade = null;
        if ($gradeRaw !== '') {
            $grade = filter_var($gradeRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
            if ($grade === false) {
                $errors[] = 'الصف الدراسي يجب أن يكون رقمًا من 1 إلى 12.';
            } elseif ($subject && $subject->grade_levels && ! in_array($grade, array_map('intval', $subject->grade_levels), true)) {
                $errors[] = 'الصف الدراسي غير مرتبط بالمادة المختارة.';
            }
        } elseif ($platform) {
            $errors[] = 'الصف الدراسي مطلوب.';
        }

        $fixed = $platform || FixedTermWeek::enabled();
        // semester (optional)
        $semesterName = $get('semester');
        $semester = null;
        if ($semesterName !== '') {
            $semester = $fixed
                ? match ($semesterName) {
                    '1', '2' => (int) $semesterName,
                    default => FixedTermWeek::termNumberFromName($semesterName, null),
                }
                : ($this->semesters[$this->norm($semesterName)] ?? null);
            if ($semester === null || ($fixed && ! array_key_exists($semester, FixedTermWeek::terms()))) {
                $errors[] = "الفصل الدراسي «{$semesterName}» غير موجود.";
            }
        } elseif ($platform) {
            $errors[] = 'الفصل الدراسي مطلوب.';
        }

        // week (optional)
        $weekName = $get('week');
        $week = null;
        if ($weekName !== '') {
            $week = $fixed
                ? FixedTermWeek::weekNumberFromRow($weekName, null)
                : ($this->weeks[$semester][$this->norm($weekName)] ?? null);
            if ($week === null) {
                $errors[] = $fixed
                    ? "الأسبوع «{$weekName}» غير موجود."
                    : "الأسبوع «{$weekName}» غير موجود في الفصل الدراسي المحدد.";
            }
        } elseif ($platform) {
            $errors[] = 'الأسبوع الدراسي مطلوب.';
        }

        $statusRaw = $get('status');
        $status = in_array($this->norm($statusRaw), ['inactive', 'غير نشط', 'معطل'], true) ? 'inactive' : 'active';

        $valid = $errors === [];

        return [
            'rowNumber' => $rowNumber,
            'status'    => $valid ? 'valid' : 'invalid',
            'errors'    => $errors,
            'raw'       => [
                'skill_name' => $name, 'subject' => $subjectName, 'semester' => $semesterName,
                'grade' => $gradeRaw, 'week' => $weekName, 'status' => $statusRaw,
            ],
            'payload'   => $valid ? [
                'school_id'   => $platform ? null : $schoolId,
                'name'        => $name,
                'subject_id'  => $subject?->id,
                'grade_level' => $grade,
                ($fixed ? 'term_number' : 'semester_id') => $semester,
                ($fixed ? 'week_number' : 'week_id')     => $week,
                'status'      => $status,
            ] : null,
        ];
    }

    private function loadLookups(?int $schoolId): void
    {
        $this->subjects = $this->semesters = $this->weeks = [];

        $platform = (bool) config('awwal_plus.sync');
        Subject::query()
            ->when($platform, fn ($q) => $q->whereNull('school_id'))
            ->when(! $platform && $schoolId !== null, fn ($q) => $q->where(fn ($w) => $w->where('school_id', $schoolId)->orWhereNull('school_id')))
            ->get(['id', 'name', 'name_en', 'grade_levels'])
            ->each(function ($s) {
                $this->subjects[$this->norm($s->name)] = $s;
                if ($s->name_en) {
                    $this->subjects[$this->norm($s->name_en)] = $s;
                }
            });

        if ($platform || FixedTermWeek::enabled()) {
            return;
        }

        $termIds = [];
        $preferSchool = $schoolId !== null && PlatformCalendar::enabled();
        AcademicTerm::query()
            ->forSchool($schoolId)
            ->get(['id', 'name'])
            ->each(function ($t) use (&$termIds, $preferSchool) {
                $name = $this->norm($t->name);
                if (! $preferSchool || ! isset($this->semesters[$name])) {
                    $this->semesters[$name] = $t->id;
                }
                $termIds[] = $t->id;
            });

        StudyWeek::query()
            ->whereIn('academic_term_id', $termIds)
            ->get(['id', 'name', 'academic_term_id'])
            ->each(fn ($w) => $this->weeks[$w->academic_term_id][$this->norm($w->name)] = $w->id);
    }

    private function norm(string $v): string
    {
        return mb_strtolower(trim($v));
    }
}
