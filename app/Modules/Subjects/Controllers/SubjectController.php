<?php

namespace App\Modules\Subjects\Controllers;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\Subject;
use App\Models\SubjectLesson;
use App\Models\SubjectTrack;
use App\Models\SubjectUnit;
use App\Modules\Promotion\Support\StandardGrades;
use App\Modules\Subjects\Actions\CopyTemplateContentAction;
use App\Modules\Subjects\Actions\ImportSubjectsFromExcelAction;
use App\Modules\Subjects\Repositories\Contracts\SubjectRepository;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;
use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class SubjectController extends Controller
{
    use HasSchoolScope;

    public function __construct(private SubjectRepository $subjects) {}

    public function index(Request $request): View
    {
        $schoolId = $this->scopedSchoolId();
        $subjects = $this->subjects->paginate($schoolId, $request->get('q'));
        $tracks = SubjectTrack::query()->forSchool($schoolId)
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->get();
        $templatesCount = $this->subjects->platformTemplates() instanceof \Illuminate\Support\Collection
            ? $this->subjects->platformTemplates()->count()
            : count((array) $this->subjects->platformTemplates());

        // Mirror the same scope used by paginate(): when no school is resolved
        // (super-admin with no active school) count across all schools so the
        // KPI tiles stay consistent with the table below.
        $scoped = fn () => Subject::query()->when($schoolId !== null, fn ($q) => $q->where('school_id', $schoolId));

        $stats = [
            'total' => $scoped()->count(),
            'templates' => $templatesCount,
        ];

        return view('admin.subjects.index', compact('subjects', 'stats', 'tracks'));
    }

    public function create(): View
    {
        $subject = new Subject;
        $gradeOptions = $this->gradeLevelOptions($this->activeSchoolId());

        return view('admin.subjects.create', compact('subject', 'gradeOptions'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateSubject($request);
        $data['school_id'] = $this->activeSchoolId();
        $data['source'] = 'manual';
        $data['is_active'] = true;

        $this->subjects->create($data);

        return redirect()
            ->route('admin.subjects.index')
            ->with('success', __('sprint4.subjects.flash.created'));
    }

    public function edit(int $id): View
    {
        $schoolId = $this->activeSchoolId();
        $subject = $this->subjects->findScoped($id, $schoolId);
        abort_if(! $subject, 404);

        $gradeOptions = $this->gradeLevelOptions($schoolId);
        foreach ($subject->grade_levels ?? [] as $level) {
            $ordinal = (int) $level;
            $gradeOptions[$ordinal] ??= StandardGrades::label($ordinal) ?? (string) $level;
        }
        ksort($gradeOptions);

        return view('admin.subjects.edit', compact('subject', 'gradeOptions'));
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $schoolId = $this->activeSchoolId();
        $subject = $this->subjects->findScoped($id, $schoolId);
        abort_if(! $subject, 404);

        $isModal = $request->boolean('_modal');
        $indexUrl = route('admin.subjects.index');
        if ($isModal) {
            $request->merge(['_subject_id' => $id]);
            $previousUrl = url()->previous();
            if (explode('?', $previousUrl, 2)[0] === $indexUrl) {
                $indexUrl = $previousUrl;
            }
        }

        try {
            $data = $this->validateSubject($request, $subject);
        } catch (ValidationException $exception) {
            if ($isModal) {
                $exception->redirectTo($indexUrl);
            }

            throw $exception;
        }

        if ($isModal) {
            if (array_key_exists('certificate_order', $data) && $data['certificate_order'] === null) {
                $data['certificate_order'] = 0;
            }

            // Set explicit clears on the model before the repository filters nulls.
            $nullable = Arr::only($data, ['name_en', 'section', 'total_hours', 'credit_hours', 'credit_value']);
            $subject->fill(array_filter($nullable, static fn ($value) => $value === null));
        }

        $data['is_active'] = true;
        $this->subjects->update($subject, $data);

        return redirect()->to($indexUrl)
            ->with('success', __('sprint4.subjects.flash.updated'));
    }

    public function destroy(int $id): RedirectResponse
    {
        $schoolId = $this->activeSchoolId();
        $subject = $this->subjects->findScoped($id, $schoolId);
        abort_if(! $subject, 404);

        $this->subjects->delete($subject);

        return redirect()
            ->route('admin.subjects.index')
            ->with('success', __('sprint4.subjects.flash.deleted'));
    }

    public function lessonTree(int $id): View
    {
        $subject = $this->findSubjectForContent($id);

        return view('admin.subjects.lesson-tree', compact('subject'));
    }

    public function storeUnit(Request $request, int $id): RedirectResponse
    {
        $subject = $this->findSubjectForContent($id);

        $data = $request->validate([
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
        ]);
        $data['subject_id'] = $subject->id;
        $data['sort_order'] = (int) ($subject->units()->max('sort_order') + 1);
        SubjectUnit::create($data);

        return redirect()
            ->route('admin.subjects.lesson-tree', $subject->id)
            ->with('success', __('sprint4.subjects.flash.unit_added'));
    }

    public function destroyUnit(int $id, int $unitId): RedirectResponse
    {
        $subject = $this->findSubjectForContent($id);

        $unit = $subject->units()->whereKey($unitId)->firstOrFail();
        $unit->delete();

        return redirect()
            ->route('admin.subjects.lesson-tree', $subject->id)
            ->with('success', __('sprint4.subjects.flash.unit_deleted'));
    }

    public function storeLesson(Request $request, int $id, int $unitId): RedirectResponse
    {
        $subject = $this->findSubjectForContent($id);

        $unit = $subject->units()->whereKey($unitId)->firstOrFail();

        $data = $request->validate([
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
        ]);
        $data['unit_id'] = $unit->id;
        $data['sort_order'] = (int) ($unit->lessons()->max('sort_order') + 1);
        SubjectLesson::create($data);

        return redirect()
            ->route('admin.subjects.lesson-tree', $subject->id)
            ->with('success', __('sprint4.subjects.flash.lesson_added'));
    }

    public function destroyLesson(int $id, int $unitId, int $lessonId): RedirectResponse
    {
        $subject = $this->findSubjectForContent($id);

        $unit = $subject->units()->whereKey($unitId)->firstOrFail();
        $lesson = $unit->lessons()->whereKey($lessonId)->firstOrFail();
        $lesson->delete();

        return redirect()
            ->route('admin.subjects.lesson-tree', $subject->id)
            ->with('success', __('sprint4.subjects.flash.lesson_deleted'));
    }

    public function domains(int $id): View
    {
        $subject = $this->findSubjectForContent($id);

        $domains = $subject->domains()->get();

        return view('admin.subjects.domains', compact('subject', 'domains'));
    }

    public function storeDomain(Request $request, int $id): RedirectResponse
    {
        $subject = $this->findSubjectForContent($id);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);
        $data['sort_order'] = (int) ($subject->domains()->max('sort_order') + 1);
        $subject->domains()->create($data);

        return redirect()
            ->route('admin.subjects.domains', $subject->id)
            ->with('success', __('domains.flash.added'));
    }

    public function updateDomain(Request $request, int $id, int $domainId): RedirectResponse
    {
        $subject = $this->findSubjectForContent($id);

        $domain = $subject->domains()->whereKey($domainId)->firstOrFail();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);
        $domain->update($data);

        return redirect()
            ->route('admin.subjects.domains', $subject->id)
            ->with('success', __('domains.flash.updated'));
    }

    public function destroyDomain(int $id, int $domainId): RedirectResponse
    {
        $subject = $this->findSubjectForContent($id);

        $domain = $subject->domains()->whereKey($domainId)->firstOrFail();
        $domain->delete();

        return redirect()
            ->route('admin.subjects.domains', $subject->id)
            ->with('success', __('domains.flash.deleted'));
    }

    private function findSubjectForContent(int $id): Subject
    {
        $subject = $this->subjects->findScoped($id, $this->activeSchoolId());
        $isSuperAdmin = auth()->user()?->isSuperAdmin();
        if ($subject === null && $isSuperAdmin) {
            $subject = Subject::query()->with('units.lessons')->whereNull('school_id')->find($id);
        }
        abort_if($subject === null || ($subject->school_id === null && ! $isSuperAdmin), 404);

        return $subject;
    }

    public function readyIndex(Request $request): View
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $syncEnabled = (bool) config('awwal_plus.sync');
        $gradeOptions = StandardGrades::options();
        $grade = $request->integer('grade');
        $subjects = collect($this->subjects->platformTemplates());
        if (isset($gradeOptions[$grade])) {
            $subjects = $subjects->filter(fn (Subject $subject) => in_array(
                $grade, array_map('intval', $subject->grade_levels ?? []), true
            ));
        }

        return view('admin.subjects.ready', [
            'subjects' => $subjects,
            'gradeOptions' => $gradeOptions,
            'grade' => $grade,
            'syncEnabled' => $syncEnabled,
            'lastSync' => $syncEnabled ? Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY) : null,
        ]);
    }

    public function readyCreate(): View
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        return view('admin.subjects.create', [
            'subject' => new Subject,
            'gradeOptions' => StandardGrades::options(),
            'formAction' => route('admin.subjects.ready.store'),
            'isReady' => true,
            'pageTitle' => __('sprint4.subjects.ready_create'),
        ]);
    }

    public function readyStore(Request $request, AwwalPlusSubjectSync $sync): RedirectResponse
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $data = $this->withoutNulls($this->validateSubject($request));
        $data['school_id'] = null;
        $data['source'] = 'viewclass';
        $data['is_active'] = true;

        $subject = Subject::create($data);

        $response = redirect()
            ->route('admin.subjects.ready.index')
            ->with('success', __('sprint4.subjects.flash.ready_created'));

        if (config('awwal_plus.sync') && ! $sync->push($subject)) {
            $response->with('warning', __('sprint4.subjects.plus.push_failed'));
        }

        return $response;
    }

    public function readyEdit(int $id): View
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $subject = Subject::query()->whereNull('school_id')->findOrFail($id);

        return view('admin.subjects.create', [
            'subject' => $subject,
            'gradeOptions' => StandardGrades::options(),
            'formAction' => route('admin.subjects.ready.update', $subject),
            'formMethod' => 'PUT',
            'isReady' => true,
            'pageTitle' => __('sprint4.subjects.ready_edit'),
        ]);
    }

    public function readyUpdate(Request $request, int $id, AwwalPlusSubjectSync $sync): RedirectResponse
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $syncEnabled = (bool) config('awwal_plus.sync');
        $response = redirect()->route('admin.subjects.ready.index')
            ->with('success', __('sprint4.subjects.flash.updated'));

        $subject = DB::transaction(function () use ($request, $id, $sync, $syncEnabled, $response) {
            // Use the same lock order as the pull: local subject, then Plus.
            $subject = Subject::query()->whereNull('school_id')->lockForUpdate()->findOrFail($id);
            $data = $this->validateSubject($request, $subject);
            $data['is_active'] = true;
            if (array_key_exists('certificate_order', $data)) {
                $data['certificate_order'] ??= 0;
            }

            if ($syncEnabled && $subject->external_platform === 'awwal_plus' && $subject->external_id !== null) {
                $grades = array_key_exists('grade_levels', $data) ? $data['grade_levels'] : $subject->grade_levels;
                if ($data['name'] !== $subject->name || $grades !== $subject->grade_levels) {
                    if (! $sync->updateInPlus($subject, $data['name'], $grades)) {
                        $response->with('warning', __('sprint4.subjects.plus.update_failed'));
                    }
                    unset($data['name'], $data['grade_levels']);
                }
            }

            $subject->update($data);

            return $subject;
        });

        if ($syncEnabled && $subject->external_id === null && ! $sync->push($subject)) {
            $response->with('warning', __('sprint4.subjects.plus.push_failed'));
        }

        return $response;
    }

    public function readyDestroy(int $id, AwwalPlusSubjectSync $sync): RedirectResponse
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $subject = Subject::query()->whereNull('school_id')->findOrFail($id);
        $subject->delete();

        $response = redirect()
            ->route('admin.subjects.ready.index')
            ->with('success', __('sprint4.subjects.flash.ready_deleted'));

        if (config('awwal_plus.sync') && $subject->refresh()->external_id !== null) {
            $sync->deleteInPlus($subject);
            if (in_array($subject->sync_status, ['kept_in_plus', 'pending_delete'], true)) {
                $response->with('warning', $subject->sync_error);
            }
        }

        return $response;
    }

    public function readySync(AwwalPlusSubjectSync $sync): RedirectResponse
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        abort_unless(config('awwal_plus.sync'), 404);

        $response = redirect()->route('admin.subjects.ready.index');

        try {
            $counts = $sync->pull(withSkills: true, trigger: 'button');
        } catch (Throwable $exception) {
            report($exception);

            return $response->with('error', __('sprint4.subjects.plus.error'));
        }

        if ($counts['busy'] ?? false) {
            return $response->with('warning', __('sprint4.subjects.plus.busy'));
        }

        return $response->with('success', __('sprint4.subjects.plus.summary', Arr::except($counts, 'skills')));
    }

    public function templatesIndex(): View
    {
        $schoolId = $this->activeSchoolId();
        $gradeLabels = $this->gradeLevelOptions($schoolId);

        $byGrade = [];
        $total = 0;
        foreach ($this->subjects->platformTemplates() as $template) {
            $levels = array_unique(array_map('intval', $this->templateGradeLevels($template, $gradeLabels) ?? []));
            if (! $template->grade_levels) {
                $levels = [0];
            }
            if (! $levels) {
                continue;
            }

            foreach ($levels as $level) {
                $byGrade[$level][] = $template;
            }
            $total++;
        }
        ksort($byGrade);

        // Which template IDs are already added to this school?
        $alreadyAdded = Subject::query()
            ->where('school_id', $schoolId)
            ->whereNotNull('template_subject_id')
            ->pluck('template_subject_id')
            ->all();

        return view('admin.subjects.templates', [
            'byGrade' => $byGrade,
            'gradeLabels' => $gradeLabels,
            'alreadyAdded' => $alreadyAdded,
            'total' => $total,
        ]);
    }

    public function templatesAttach(Request $request, CopyTemplateContentAction $copyContent): RedirectResponse
    {
        $schoolId = $this->activeSchoolId();
        $ids = array_map('intval', (array) $request->input('template_ids', []));
        $ids = array_filter($ids);

        if (empty($ids)) {
            return redirect()
                ->route('admin.subjects.templates.index')
                ->with('error', __('sprint4.subjects.add_template_no_selection'));
        }

        // Load only true platform templates (school_id NULL).
        $templateIds = Subject::query()->whereNull('school_id')->whereIn('id', $ids)->pluck('id');

        $gradeOptions = $this->gradeLevelOptions($schoolId);
        $count = 0;
        foreach ($templateIds as $templateId) {
            $count += DB::transaction(function () use ($schoolId, $templateId, $gradeOptions, $copyContent) {
                $template = Subject::query()->whereNull('school_id')->lockForUpdate()->find($templateId);
                if ($template === null) {
                    return 0;
                }

                $copy = Subject::query()->where('school_id', $schoolId)
                    ->where('template_subject_id', $template->id)->lockForUpdate()->first();
                if ($copy !== null) {
                    $copyContent->execute($template, $copy);

                    return 0;
                }

                $levels = $this->templateGradeLevels($template, $gradeOptions);
                if ($template->grade_levels && ! $levels) {
                    return 0;
                }

                $copy = $this->subjects->create([
                    'school_id' => $schoolId,
                    'name' => $template->name,
                    'name_en' => $template->name_en,
                    'code' => $template->code,
                    'description' => $template->description,
                    'is_core' => (bool) $template->is_core,
                    'is_active' => true,
                    'grade_levels' => $levels,
                    'section' => $template->section,
                    'credit_hours' => $template->credit_hours,
                    'certificate_order' => $template->certificate_order,
                    'source' => 'viewclass',
                    'template_subject_id' => $template->id,
                ]);
                $copyContent->execute($template, $copy);

                return 1;
            });
        }

        return redirect()
            ->route('admin.subjects.index')
            ->with('success', __('sprint4.subjects.add_template_success', ['count' => $count]));
    }

    /**
     * Stream the platform Excel template (one header row) the admin fills in
     * before bulk-importing subjects.
     */
    public function importTemplate(): StreamedResponse
    {
        $headers = [
            'الاسم بالعربي',
            'الاسم بالإنجليزي',
            'الاسم المختصر بالعربي',
            'الاسم المختصر بالإنجليزي',
            'لغة المادة',
            'الكود',
            'الشعبة',
            'الصف الدراسي',
            'الترتيب في الشهادة',
            'عدد الساعات',
            'عدد الحصص في الأسبوع',
            'القيمة المعتمدة',
        ];

        // A sample row to make the expected format obvious.
        $sample = ['الرياضيات', 'Mathematics', 'رياضيات', 'Math', 'عربي', 'MATH101', 'عام', '7', '1', '4', '5', '5'];

        $filename = 'subjects_import_template.csv';

        return response()->streamDownload(function () use ($headers, $sample) {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM so Excel opens the Arabic headers correctly.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers);
            fputcsv($out, $sample);
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function importStore(Request $request, ImportSubjectsFromExcelAction $action): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:5120'],
        ]);

        $schoolId = $this->activeSchoolId();

        try {
            $result = $action->execute($request->file('file'), $schoolId);
        } catch (\Throwable $e) {
            return redirect()
                ->route('admin.subjects.index')
                ->with('error', $e->getMessage());
        }

        $message = __('sprint4.subjects.import.summary', [
            'created' => $result->created,
            'skipped' => $result->skipped,
            'failed' => $result->failed,
        ]);

        $redirect = redirect()->route('admin.subjects.index');

        if ($result->created > 0) {
            return $redirect->with('success', $message);
        }

        return $redirect->with('error', $message);
    }

    public function creditHours(Request $request): View
    {
        $schoolId = $this->activeSchoolId();

        // Build grade-level dropdown options. ViewClass uses level 1-12 stored as
        // JSON-stringified ints in subjects.grade_levels (e.g. ["1","2"]). Show the
        // human label that matches Saudi naming conventions.
        $gradeOptions = $this->gradeLevelOptions($schoolId);

        $selectedLevel = (int) $request->query('grade_level', 0);
        $subjects = [];

        if ($selectedLevel > 0) {
            $subjects = $this->subjects->subjectsForGradeLevel($schoolId, $selectedLevel);
        }

        return view('admin.subjects.credit-hours', [
            'gradeOptions' => $gradeOptions,
            'selectedLevel' => $selectedLevel,
            'subjects' => $subjects,
        ]);
    }

    public function saveCreditHours(Request $request): RedirectResponse
    {
        $schoolId = $this->activeSchoolId();

        $hours = (array) $request->input('credit_hours', []);
        $active = (array) $request->input('credit_hours_active', []);
        $level = (int) $request->input('grade_level', 0);

        $count = $this->subjects->bulkSetCreditValues($schoolId, $hours, $active);

        $params = $level > 0 ? ['grade_level' => $level] : [];

        return redirect()
            ->route('admin.subjects.credit-hours', $params)
            ->with('success', __('sprint4.subjects.flash.credit_hours_saved', ['count' => $count]));
    }

    /**
     * Grade levels for the school's stage, with Saudi-style labels.
     *
     * @return array<int,string>
     */
    private function gradeLevelOptions(?int $schoolId): array
    {
        return StandardGrades::optionsForStage(School::find($schoolId)?->stage);
    }

    private function templateGradeLevels(Subject $template, array $gradeOptions): ?array
    {
        $levels = $template->grade_levels;
        if ($levels && $gradeOptions !== StandardGrades::options()) {
            $levels = array_filter($levels, fn ($level) => isset($gradeOptions[(int) $level]));
        }

        return $levels === null ? null : array_values($levels);
    }

    private function validateSubject(Request $request, ?Subject $subject = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'short_name_ar' => ['nullable', 'string', 'max:120'],
            'short_name_en' => ['nullable', 'string', 'max:120'],
            'language' => ['nullable', 'string', 'in:ar,en'],
            'code' => ['nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string'],
            'section' => ['nullable', 'string', 'max:120'],
            'icon' => ['nullable', 'string', 'max:60'],
            'grade_levels' => ['nullable', 'array'],
            'grade_levels.*' => ['integer', 'min:1', 'max:12'],
            'credit_hours' => ['nullable', 'integer', 'min:0', 'max:50'],
            'total_hours' => ['nullable', 'integer', 'min:0', 'max:50'],
            'credit_value' => ['nullable', 'integer', 'min:0', 'max:50'],
            'certificate_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);
    }
}
