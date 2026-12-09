<?php

namespace App\Modules\QuestionBankCore\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AcademicTerm;
use App\Models\ActivityLog;
use App\Modules\QuestionBankCore\Actions\Import\ParseSkillsExcel;
use App\Modules\QuestionBankCore\Models\SkillImportBatch;
use App\Modules\QuestionBankCore\Repositories\Contracts\SkillRepository;
use App\Modules\QuestionBankCore\Services\QbScopeService;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;
use App\Support\FixedTermWeek;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * #248 — Skills (المهارات) admin CRUD + Excel import. School-scoped via
 * scopedSchoolId() (skills carry school_id; null scope = super-admin global).
 * Reads gated by canDo('skills.view'); writes by skills.create/edit/delete;
 * import by skills.import. Route group also applies role:super-admin,school-admin
 * so a non-privileged role gets a hard 403.
 */
class SkillController extends Controller
{
    use HasSchoolScope;

    public function __construct(
        private SkillRepository $skills,
        private QbScopeService $scope,
    ) {}

    public function index(Request $request): View
    {
        abort_unless(auth()->user()->canDo('skills.view'), 403);

        $schoolId = $this->scopedSchoolId();
        $fixed = FixedTermWeek::enabled();
        $termField = $fixed ? 'term_number' : 'semester_id';
        $weekField = $fixed ? 'week_number' : 'week_id';
        $filters = [
            'q'           => trim((string) $request->get('q', '')),
            'subject_id'  => $request->get('subject_id'),
            'grade_level' => $request->get('grade_level'),
            $termField    => $request->get($termField),
            $weekField    => $request->get($weekField),
            'status'      => $request->get('status'),
        ];

        $subjects = $this->scope->subjectsForSchool($schoolId);
        $grades = __('question_banks.grades');

        return view('admin.qb.taxonomy.skills.index', [
            'skills'    => $this->skills->paginateForAdmin($schoolId, $filters),
            'filters'   => $filters,
            'subjects'  => $subjects,
            'semesters' => $fixed ? FixedTermWeek::terms() : $this->termsInScope($schoolId),
            'grades'    => $grades,
            'subjectGrades' => $subjects->mapWithKeys(fn ($subject) => [$subject->id => $this->gradesFor($subject)]),
            'weeks'     => $fixed ? FixedTermWeek::weeks() : $this->weeksFor((int) $filters['semester_id'] ?: null, $schoolId),
        ]);
    }

    public function create(): View
    {
        abort_unless(auth()->user()->canDo('skills.create'), 403);

        $schoolId = $this->scopedSchoolId();

        return view('admin.qb.taxonomy.skills.create', $this->formData($schoolId, new \App\Modules\QuestionBankCore\Models\Skill(['status' => 'active', 'skill_type' => 'normal'])));
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(auth()->user()->canDo('skills.create'), 403);

        $schoolId = $this->scopedSchoolId();
        $data = $this->validateSkill($request);
        $data['skill_type'] = 'normal'; // the type field was removed from the form (column kept)
        $data['school_id'] = $schoolId; // scope-stamped (null only for super-admin)
        $data['created_by'] = auth()->id();

        $skill = $this->skills->create($data);
        ActivityLog::log('skills.create', "إضافة مهارة: {$skill->name} (#{$skill->id})", $skill);

        return redirect()->route('admin.qb.skills.index')->with('success', 'تمت إضافة المهارة.');
    }

    public function edit(int $skillId): View
    {
        abort_unless(auth()->user()->canDo('skills.edit'), 403);

        $skill = $this->loadScoped($skillId);

        return view('admin.qb.taxonomy.skills.edit', $this->formData($this->scopedSchoolId(), $skill));
    }

    public function update(Request $request, int $skillId): RedirectResponse
    {
        abort_unless(auth()->user()->canDo('skills.edit'), 403);

        $skill = $this->loadScoped($skillId);
        $data = $this->validateSkill($request, $skill);

        $this->skills->update($skill, $data);
        ActivityLog::log('skills.edit', "تعديل مهارة (#{$skill->id})", $skill);

        return redirect()->route('admin.qb.skills.index')->with('success', 'تم تحديث المهارة.');
    }

    public function destroy(int $skillId): RedirectResponse
    {
        abort_unless(auth()->user()->canDo('skills.delete'), 403);

        $skill = $this->loadScoped($skillId);
        $this->skills->delete($skill);
        ActivityLog::log('skills.delete', "حذف مهارة (#{$skill->id})", $skill);

        return redirect()->route('admin.qb.skills.index')->with('success', 'تم حذف المهارة.');
    }

    // ── Excel import ──────────────────────────────────────────────────────────

    public function importIndex(): View
    {
        abort_unless(auth()->user()->canDo('skills.import'), 403);

        $schoolId = $this->scopedSchoolId();
        $history = SkillImportBatch::query()
            ->when($schoolId !== null, fn ($q) => $q->where('school_id', $schoolId))
            ->latest('id')->limit(10)->get();

        return view('admin.qb.taxonomy.skills.import', compact('history'));
    }

    public function importTemplate(): BinaryFileResponse
    {
        abort_unless(auth()->user()->canDo('skills.import'), 403);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Skills');
        foreach (ParseSkillsExcel::COLUMNS as $i => $h) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue($col.'1', $h);
        }
        $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count(ParseSkillsExcel::COLUMNS));
        $sheet->getStyle('A1:'.$last.'1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'B8860B']],
        ]);
        $sample = FixedTermWeek::enabled()
            ? ['قراءة الكلمات', 'اللغة العربية', '1', FixedTermWeek::termLabel(1), FixedTermWeek::weekLabel(1), 'active']
            : ['قراءة الكلمات', 'اللغة العربية', '1', 'الفصل الأول', 'الأسبوع الأول', 'active'];
        foreach ($sample as $i => $v) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValueExplicit($col.'2', (string) $v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
        for ($i = 1; $i <= count(ParseSkillsExcel::COLUMNS); $i++) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'skills_');
        (new Xlsx($spreadsheet))->save($tmp);

        return response()->download($tmp, 'skills_import_template.xlsx')->deleteFileAfterSend(true);
    }

    public function importPreview(Request $request, ParseSkillsExcel $parser): View|RedirectResponse
    {
        abort_unless(auth()->user()->canDo('skills.import'), 403);

        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240']]);

        $schoolId = $this->scopedSchoolId();
        $file = $request->file('file');

        try {
            $rows = $parser->execute($file, $schoolId);
        } catch (\Throwable $e) {
            return back()->withErrors(['file' => 'تعذر قراءة الملف: '.$e->getMessage()]);
        }
        if ($rows === []) {
            return back()->withErrors(['file' => 'الملف فارغ أو لا يحتوي على بيانات.']);
        }

        $valid = collect($rows)->where('status', 'valid')->count();
        $batch = SkillImportBatch::create([
            'school_id'         => $schoolId,
            'original_filename' => $file->getClientOriginalName(),
            'total_rows'        => count($rows),
            'valid_rows'        => $valid,
            'invalid_rows'      => count($rows) - $valid,
            'status'            => 'previewed',
            'preview_data'      => $rows,
            'created_by'        => auth()->id(),
        ]);

        return view('admin.qb.taxonomy.skills.import_preview', compact('batch', 'rows'));
    }

    public function importConfirm(int $batchId): RedirectResponse
    {
        abort_unless(auth()->user()->canDo('skills.import'), 403);

        $schoolId = $this->scopedSchoolId();
        $batch = SkillImportBatch::query()
            ->whereKey($batchId)
            ->when($schoolId !== null, fn ($q) => $q->where('school_id', $schoolId))
            ->first();
        abort_if(! $batch, 404);

        $rows = $batch->preview_data ?? [];
        if ($rows === []) {
            return redirect()->route('admin.qb.skills.import.index')->withErrors(['file' => 'انتهت صلاحية المعاينة، أعد رفع الملف.']);
        }

        $now = now();
        $insert = [];
        $fixed = FixedTermWeek::enabled();
        foreach ($rows as $row) {
            if (($row['status'] ?? null) !== 'valid' || empty($row['payload'])) {
                continue;
            }
            if (array_key_exists('semester_id', $row['payload']) === $fixed) {
                return redirect()->route('admin.qb.skills.import.index')->withErrors(['file' => 'انتهت صلاحية المعاينة، أعد رفع الملف.']);
            }
            $insert[] = array_merge($row['payload'], ['created_at' => $now, 'updated_at' => $now]);
        }
        $this->skills->insertMany($insert);

        $batch->update(['status' => 'imported', 'imported_rows' => count($insert)]);
        ActivityLog::log('skills.import', "استيراد مهارات من Excel (مستورد: ".count($insert).")", $batch);

        return redirect()->route('admin.qb.skills.index')
            ->with('success', 'تم استيراد '.count($insert).' مهارة بنجاح.');
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function loadScoped(int $skillId): \App\Modules\QuestionBankCore\Models\Skill
    {
        $skill = $this->skills->find($skillId);
        abort_if(! $skill, 404);
        // Scope guard: a non-super-admin may only touch their own school's skills
        // (global school_id=null skills are super-admin only).
        $schoolId = $this->scopedSchoolId();
        if ($schoolId !== null) {
            abort_unless((int) $skill->school_id === (int) $schoolId, 403);
        }

        return $skill;
    }

    /** Terms of the school's academic years (all schools for a super-admin). */
    private function termsInScope(?int $schoolId): \Illuminate\Support\Collection
    {
        return AcademicTerm::query()
            ->with('academicYear:id,name,school_id')
            ->forSchool($schoolId)
            ->orderByDesc('academic_year_id')->orderBy('sort_order')
            ->get();
    }

    private function weeksFor(?int $termId, ?int $schoolId): \Illuminate\Support\Collection
    {
        if (! $termId || ! $this->termsInScope($schoolId)->contains('id', $termId)) {
            return collect();
        }

        return $this->scope->weeksForSemester($termId);
    }

    /** AJAX: weeks of a term (same scope check as the form). */
    public function weeks(int $termId): \Illuminate\Http\JsonResponse
    {
        abort_unless(auth()->user()->canDo('skills.view'), 403);
        abort_unless($this->termsInScope($this->scopedSchoolId())->contains('id', $termId), 403, 'الفصل الدراسي خارج نطاقك.');

        return response()->json(['weeks' => $this->scope->weeksForSemester($termId)->map(fn ($w) => ['id' => $w->id, 'name' => $w->name])->values()]);
    }

    private function validateSkill(Request $request, ?\App\Modules\QuestionBankCore\Models\Skill $existing = null): array
    {
        $fixed = FixedTermWeek::enabled();
        $termField = $fixed ? 'term_number' : 'semester_id';
        $weekField = $fixed ? 'week_number' : 'week_id';
        if ($fixed) {
            $termIds = array_keys(FixedTermWeek::terms());
            if ($existing?->term_number !== null) {
                $termIds[] = $existing->term_number;
            }
        } else {
            $termIds = $this->termsInScope($this->scopedSchoolId())->pluck('id')->all();
        }

        $data = $request->validate([
            'name'        => ['required', 'string', 'max:255'],
            'subject_id'  => ['nullable', 'integer', 'exists:subjects,id'],
            'grade_level' => ['nullable', 'integer', 'min:1', 'max:12'],
            $termField    => ['nullable', 'integer', Rule::in($termIds)],
            $weekField    => $fixed
                ? ['nullable', 'integer', 'between:1,19']
                : ['nullable', 'integer', Rule::exists('study_weeks', 'id')->where('academic_term_id', (int) $request->input('semester_id'))],
            'status'      => ['required', 'in:active,inactive'],
        ], [
            'semester_id.in'  => 'الفصل الدراسي خارج نطاقك.',
            'week_id.exists'  => 'الأسبوع المختار لا يتبع الفصل الدراسي المختار.',
            'term_number.integer' => 'الفصل الدراسي المختار غير صالح.',
            'term_number.in' => 'الفصل الدراسي المختار غير صالح.',
            'week_number.integer' => 'الأسبوع الدراسي يجب أن يكون رقمًا من 1 إلى 19.',
            'week_number.between' => 'الأسبوع الدراسي يجب أن يكون رقمًا من 1 إلى 19.',
        ]);

        // The grade must be one of the chosen subject's linked grades (an unchanged legacy value is tolerated on edit).
        if (($data['grade_level'] ?? null) !== null) {
            $subject = ! empty($data['subject_id']) ? \App\Models\Subject::find($data['subject_id']) : null;
            $unchanged = $existing && (int) $existing->grade_level === (int) $data['grade_level'] && (int) $existing->subject_id === (int) ($data['subject_id'] ?? 0);
            if (! $unchanged && ! array_key_exists((int) $data['grade_level'], $this->gradesFor($subject))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['grade_level' => 'الصف الدراسي غير مرتبط بالمادة المختارة.']);
            }
        }

        // A cleared select must be written as NULL (the repository update keeps whatever is passed).
        foreach (['subject_id', 'grade_level', $termField, $weekField] as $k) {
            $data[$k] = $data[$k] ?? null;
        }
        if ($fixed) {
            $data['semester_id'] = $data['week_id'] = null;
        }

        return $data;
    }

    private function formData(?int $schoolId, \App\Modules\QuestionBankCore\Models\Skill $skill): array
    {
        $fixed = FixedTermWeek::enabled();

        return [
            'skill'     => $skill,
            'subjects'  => $this->scope->subjectsForSchool($schoolId),
            'semesters' => $fixed ? FixedTermWeek::terms() : $this->termsInScope($schoolId),
            'grades'    => __('question_banks.grades'),
            'weeks'     => $fixed ? FixedTermWeek::weeks() : $this->weeksFor((int) old('semester_id', $skill->semester_id) ?: null, $schoolId),
            'subjectGrades' => $this->scope->subjectsForSchool($schoolId)->mapWithKeys(fn ($s) => [$s->id => $this->gradesFor($s)]),
        ];
    }

    /** Grade options of a subject (its linked grade_levels; all grades when none are linked). */
    private function gradesFor(?\App\Models\Subject $subject): array
    {
        if (! $subject) {
            return [];
        }
        $all = __('question_banks.grades');
        $linked = array_map('intval', $subject->grade_levels ?? []);

        return $linked === [] ? $all : array_intersect_key($all, array_flip($linked));
    }
}
