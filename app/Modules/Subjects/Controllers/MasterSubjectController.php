<?php

namespace App\Modules\Subjects\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MasterSubject;
use App\Models\School;
use App\Models\Subject;
use App\Support\SubjectKey;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class MasterSubjectController extends Controller
{
    public function index(): View
    {
        $masters = MasterSubject::withCount(['subjects' => fn ($subjects) => $subjects->withTrashed()])
            ->orderBy('name_ar')->get();

        return view('admin.master-subjects.index', compact('masters'));
    }

    public function store(Request $request): RedirectResponse
    {
        MasterSubject::create($this->validateMaster($request));

        return back()->with('success', __('master_subjects.created'));
    }

    public function update(Request $request, MasterSubject $masterSubject): RedirectResponse
    {
        $masterSubject->update($this->validateMaster($request));

        return back()->with('success', __('master_subjects.updated'));
    }

    public function destroy(MasterSubject $masterSubject): RedirectResponse
    {
        if ($masterSubject->subjects()->withTrashed()->exists()) {
            return back()->with('error', __('master_subjects.delete_mapped'));
        }

        $masterSubject->delete();

        return back()->with('success', __('master_subjects.deleted'));
    }

    public function mapping(Request $request): View
    {
        $filters = $request->validate([
            'school_id' => ['nullable', 'integer'],
            'unmapped' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:255'],
        ]);
        $schoolSubjects = Subject::whereNotNull('school_id');
        $total = (clone $schoolSubjects)->count();
        $mapped = (clone $schoolSubjects)->whereNotNull('master_subject_id')->count();

        $subjects = $schoolSubjects->with(['school', 'masterSubject'])->withCount('bankQuestions')
            ->when($filters['school_id'] ?? null, fn ($query, $id) => $query->where('school_id', $id))
            ->when($filters['unmapped'] ?? false, fn ($query) => $query->whereNull('master_subject_id'))
            ->when(isset($filters['q']), fn ($query) => $query->where('name', 'like', '%'.$filters['q'].'%'))
            ->orderBy('school_id')->orderBy('name')->orderBy('id')->paginate(50)->withQueryString();
        $schools = School::orderBy('name')->get();
        $masters = MasterSubject::where('is_active', true)->orderBy('name_ar')->orderBy('id')->get();
        $mastersByName = $masters->groupBy(fn (MasterSubject $master) => SubjectKey::normalize($master->name_ar));
        $suggestions = $subjects->getCollection()->whereNull('master_subject_id')->mapWithKeys(function (Subject $subject) use ($mastersByName) {
            $name = SubjectKey::normalize($subject->name);
            $master = $name !== '' ? ($mastersByName[$name] ?? null)?->first() : null;

            return $master ? [$subject->id => $master->id] : [];
        });

        return view('admin.master-subjects.mapping', compact('subjects', 'schools', 'masters', 'filters', 'total', 'mapped', 'suggestions'));
    }

    public function saveMapping(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'map' => ['sometimes', 'array', 'max:50'],
            'map.*' => ['nullable', 'integer', 'exists:master_subjects,id'],
            'bulk_master_id' => ['nullable', 'integer', Rule::exists('master_subjects', 'id')->where('is_active', true)],
            'bulk_ids' => ['required_with:bulk_master_id', 'array', 'max:50'],
            'bulk_ids.*' => ['integer'],
        ]);
        $map = isset($data['bulk_master_id'])
            ? array_fill_keys($data['bulk_ids'], $data['bulk_master_id'])
            : ($data['map'] ?? []);

        Validator::validate(['subject_ids' => array_keys($map)], [
            'subject_ids.*' => ['integer', Rule::exists('subjects', 'id')->withoutTrashed()->whereNotNull('school_id')],
        ]);
        $map = array_combine(array_map('intval', array_keys($map)), array_values($map));

        $updated = DB::transaction(function () use ($map) {
            $updated = 0;
            foreach (Subject::whereKey(array_keys($map))->orderBy('id')->lockForUpdate()->get() as $subject) {
                $subject->master_subject_id = $map[$subject->id];
                if ($subject->isDirty('master_subject_id')) {
                    $subject->save();
                    $updated++;
                }
            }

            return $updated;
        });

        return back()->with('success', __('master_subjects.mapping_saved', ['count' => $updated]));
    }

    private function validateMaster(Request $request): array
    {
        return $request->validate([
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
