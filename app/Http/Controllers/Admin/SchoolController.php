<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EducationalCompany;
use App\Models\School;
use App\Models\User;
use App\Modules\QuestionBankCore\Models\Compound;
use App\Support\ImageBackgroundRemover;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class SchoolController extends Controller
{
    public function index(Request $request)
    {
        $name = trim((string) $request->get('q', ''));
        $companyId = $request->get('company_id');
        $complexId = $request->get('compound_id');
        $stage = in_array($request->get('stage'), ['primary', 'intermediate', 'secondary'], true) ? $request->get('stage') : null;
        $gender = in_array($request->get('gender'), ['boys', 'girls', 'mixed'], true) ? $request->get('gender') : null;

        $schools = School::query()
            ->with(['educationalCompany:id,name_ar,name_en', 'compounds:id,name_ar,name_en', 'manager:id,name', 'agents:users.id,users.name'])
            ->withCount(['users', 'sections', 'classes'])
            ->withCount([
                'users as students_count' => function ($q) {
                    $q->whereHas('roles', fn ($r) => $r->where('slug', 'student'));
                },
                'users as licensed_students_count' => function ($q) {
                    $q->whereHas('roles', fn ($r) => $r->where('slug', 'student'))
                        ->where('status', 'active');
                },
            ])
            ->when($name !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name_ar', 'like', "%{$name}%")
                ->orWhere('name_en', 'like', "%{$name}%")
                ->orWhere('name', 'like', "%{$name}%")))
            ->when($companyId === '__none__', fn ($q) => $q->whereNull('educational_company_id'))
            ->when($companyId && $companyId !== '__none__', fn ($q) => $q->where('educational_company_id', $companyId))
            ->when($complexId, fn ($q) => $q->whereHas('compounds', fn ($c) => $c->where('compounds.id', $complexId)))
            ->when($stage, fn ($q) => $q->where('stage', $stage))
            ->when($gender, fn ($q) => $q->where('student_gender', $gender))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate(15)
            ->withQueryString();

        $companies = EducationalCompany::orderBy('name_ar')->get(['id', 'name_ar', 'name_en']);
        $complexes = Compound::orderBy('name_ar')->get(['id', 'name_ar', 'name_en']);

        return view('admin.schools.index', compact('schools', 'companies', 'complexes', 'name', 'companyId', 'complexId', 'stage', 'gender'));
    }

    public function create()
    {
        $companies = EducationalCompany::orderBy('name_ar')->get();
        $complexes = collect();
        $branches = \App\Modules\SchoolBranches\Models\SchoolBranch::where('is_active', true)
            ->orderBy('name_ar')->get();
        $cities = config('saudi_cities', []);
        $timezones = $this->timezoneOptions();
        $managerCandidates = $this->staffCandidates('manager');
        $agentCandidates = $this->staffCandidates('agent');
        return view('admin.schools.create', compact('companies', 'complexes', 'branches', 'cities', 'timezones', 'managerCandidates', 'agentCandidates'));
    }

    public function store(Request $request)
    {
        $validated = $this->validateSchool($request);
        $compoundId = $validated['compound_id'] ?? null;
        unset($validated['compound_id'], $validated['stamp_keep_background']);

        if ($request->hasFile('logo')) {
            $validated['logo'] = $request->file('logo')->store('schools', 'public');
        }
        if ($request->hasFile('stamp')) {
            $path = $request->file('stamp')->store('schools/stamps', 'public');
            $processed = $request->boolean('stamp_keep_background') ? null : ImageBackgroundRemover::process($path);
            $validated['stamp'] = $processed ?? $path;
        }

        // Backfill the legacy `name` column from name_ar so old code keeps working.
        $validated['name'] = $validated['name'] ?? $validated['name_ar'];
        // Auto-generate code if not given (e.g. DEMO-AUTO-3).
        $validated['code'] = $validated['code'] ?? $this->generateCode($validated['name_ar']);

        $agents = $this->pullAgents($validated);

        $school = School::create($validated);
        // Single source of truth = compound_school pivot (no schools.complex_id column).
        // sync() with at most one id enforces "one complex per school".
        $school->compounds()->sync(array_filter([$compoundId]));
        $school->agents()->sync($agents);
        $school->syncStageGrades();

        return redirect()->route('admin.schools.index')
            ->with('success', __('common.created_successfully'));
    }

    public function show(School $school)
    {
        $school->load(['sections', 'academicYears', 'educationalCompany', 'manager:id,name', 'agents:users.id,users.name']);
        return view('admin.schools.show', compact('school'));
    }

    public function edit(School $school)
    {
        $companies = EducationalCompany::orderBy('name_ar')->get();
        $complexes = $school->educational_company_id
            ? Compound::where('educational_company_id', $school->educational_company_id)->orderBy('name_ar')->get()
            : collect();
        $branches = \App\Modules\SchoolBranches\Models\SchoolBranch::where('is_active', true)
            ->orderBy('name_ar')->get();
        $cities = config('saudi_cities', []);
        $timezones = $this->timezoneOptions();
        $selectedComplexId = $school->compounds->first()?->id;
        $managerCandidates = $this->staffCandidates('manager', [$school->manager_user_id]);
        $agentCandidates = $this->staffCandidates('agent', $school->agents()->pluck('users.id')->all());
        return view('admin.schools.edit', compact('school', 'companies', 'complexes', 'branches', 'cities', 'timezones', 'selectedComplexId', 'managerCandidates', 'agentCandidates'));
    }

    public function update(Request $request, School $school)
    {
        $validated = $this->validateSchool($request, $school->id);
        $compoundId = $validated['compound_id'] ?? null;
        unset($validated['compound_id'], $validated['stamp'], $validated['stamp_keep_background']);
        $keepStampBackground = $request->boolean('stamp_keep_background');

        if ($request->hasFile('logo')) {
            $validated['logo'] = $request->file('logo')->store('schools', 'public');
        }
        if ($request->hasFile('stamp')) {
            $path = $request->file('stamp')->store('schools/stamps', 'public');
            $processed = $keepStampBackground ? null : ImageBackgroundRemover::process($path);
            $validated['stamp'] = $processed ?? $path;
        } elseif ($school->stamp) {
            $isProcessed = ImageBackgroundRemover::isProcessed($school->stamp);
            if ($keepStampBackground && $isProcessed) {
                $original = ImageBackgroundRemover::originalOf($school->stamp);
                if (Storage::disk('public')->exists($original)) {
                    $validated['stamp'] = $original;
                }
            } elseif (! $keepStampBackground && ! $isProcessed) {
                $processed = ImageBackgroundRemover::process($school->stamp);
                if ($processed !== null) {
                    $validated['stamp'] = $processed;
                }
            }
        }

        $validated['name'] = $validated['name'] ?? $validated['name_ar'];

        $agents = $this->pullAgents($validated);

        $school->update($validated);
        $school->compounds()->sync(array_filter([$compoundId]));
        $school->agents()->sync($agents);
        if ($school->wasChanged('stage')) {
            $school->syncStageGrades();
        }

        return redirect()->route('admin.schools.index')
            ->with('success', __('common.updated_successfully'));
    }

    public function destroy(School $school)
    {
        if ($school->users()->count() > 0) {
            return back()->with('error', __('schools.cannot_delete_has_users'));
        }

        $school->delete();

        return redirect()->route('admin.schools.index')
            ->with('success', __('common.deleted_successfully'));
    }

    private function validateSchool(Request $request, ?int $schoolId = null): array
    {
        $codeRule = 'nullable|string|max:50|unique:schools,code';
        if ($schoolId) {
            $codeRule .= ',' . $schoolId;
        }

        $cityKeys = array_keys(config('saudi_cities', []));
        $cityRule = $cityKeys ? 'required|in:' . implode(',', $cityKeys) : 'required|string|max:100';

        $tzKeys = array_keys($this->timezoneOptions());
        $tzRule = 'required|in:' . implode(',', $tzKeys);

        return $request->validate([
            'name_ar' => 'required|string|max:255',
            'name_en' => 'required|string|max:255',
            'branch' => 'nullable|string|max:255',
            'branch_id' => 'nullable|exists:school_branches,id',
            'sort_order' => 'nullable|integer|min:0',
            'educational_track' => 'nullable|in:national,international,general,k12',
            'stage' => 'required|in:primary,intermediate,secondary',
            'city' => $cityRule,
            'student_gender' => 'required|in:boys,girls,mixed',
            'timezone' => $tzRule,
            'default_language' => 'required|in:ar,en',
            'educational_company_id' => 'nullable|exists:educational_companies,id',
            'compound_id' => 'nullable|exists:compounds,id',
            'code' => $codeRule,
            'address' => 'nullable|string|max:500',
            'phone' => 'nullable|string|max:30',
            'fax' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:255',
            'website' => 'nullable|url|max:255',
            'facebook' => 'nullable|url|max:255',
            'twitter' => 'nullable|url|max:255',
            'instagram' => 'nullable|url|max:255',
            'linkedin' => 'nullable|url|max:255',
            'logo' => 'nullable|image|max:2048',
            'stamp' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'stamp_keep_background' => 'nullable|boolean',
            'manager_user_id' => ['nullable', Rule::in($this->staffCandidates('manager', [School::find($schoolId)?->manager_user_id])->pluck('id')->all())],
            'agent_user_ids' => 'nullable|array',
            'agent_user_ids.*' => ['nullable', Rule::in($agentIds = $this->staffCandidates('agent', $schoolId ? DB::table('school_agents')->where('school_id', $schoolId)->pluck('user_id')->all() : [])->pluck('id')->all())],
            'print_agent_ids' => 'nullable|array',
            'print_agent_ids.*' => ['nullable', Rule::in($agentIds)],
            'is_active' => 'sometimes|boolean',
        ]);
    }

    /**
     * Take the agent fields out of the validated data and return the
     * school_agents sync payload: id => [print_on_certificate].
     * schools.agent_user_id keeps mirroring the first agent for old readers.
     */
    private function pullAgents(array &$validated): array
    {
        $ids = array_values(array_unique(array_filter($validated['agent_user_ids'] ?? [])));
        $print = array_filter($validated['print_agent_ids'] ?? []);
        unset($validated['agent_user_ids'], $validated['print_agent_ids']);
        $validated['agent_user_id'] = $ids[0] ?? null;

        return collect($ids)->mapWithKeys(fn ($id) => [$id => ['print_on_certificate' => in_array($id, $print)]])->all();
    }

    /**
     * Users who can be linked to a school as its manager (job title
     * «مدير مدرسة» or the school-admin role) or agent (job title «وكيل»).
     * Not limited to the school's own users: a new school has none yet.
     * The currently linked user is always kept so editing never drops it.
     */
    private function staffCandidates(string $kind, array $keepIds = [])
    {
        $keepIds = array_filter($keepIds);

        return User::query()
            ->where(function ($q) use ($kind, $keepIds) {
                $q->whereHas('jobTitle', fn ($j) => $j->where('slug', $kind === 'manager' ? 'school_manager' : 'vice'));
                if ($kind === 'manager') {
                    $q->orWhereHas('roles', fn ($r) => $r->where('slug', 'school-admin'));
                }
                if ($keepIds) {
                    $q->orWhereIn('users.id', $keepIds);
                }
            })
            ->with('school:id,name,name_ar')
            ->orderBy('name')
            ->get(['id', 'name', 'school_id']);
    }

    /**
     * Curated timezone list for the schools form. Defaults are biased toward
     * KSA (the platform's primary market) but include neighbours so multinational
     * companies can use the same select.
     *
     * @return array<string,string>
     */
    private function timezoneOptions(): array
    {
        return [
            'Asia/Riyadh'   => 'Asia/Riyadh (UTC+3)',
            'Asia/Aden'     => 'Asia/Aden (UTC+3)',
            'Asia/Kuwait'   => 'Asia/Kuwait (UTC+3)',
            'Asia/Bahrain'  => 'Asia/Bahrain (UTC+3)',
            'Asia/Qatar'    => 'Asia/Qatar (UTC+3)',
            'Asia/Dubai'    => 'Asia/Dubai (UTC+4)',
            'Asia/Muscat'   => 'Asia/Muscat (UTC+4)',
            'Asia/Baghdad'  => 'Asia/Baghdad (UTC+3)',
            'Asia/Amman'    => 'Asia/Amman (UTC+3)',
            'Asia/Damascus' => 'Asia/Damascus (UTC+3)',
            'Asia/Beirut'   => 'Asia/Beirut (UTC+3)',
            'Asia/Jerusalem'=> 'Asia/Jerusalem (UTC+3)',
            'Africa/Cairo'  => 'Africa/Cairo (UTC+2)',
            'Africa/Khartoum'=> 'Africa/Khartoum (UTC+2)',
            'Africa/Tripoli'=> 'Africa/Tripoli (UTC+2)',
            'Africa/Tunis'  => 'Africa/Tunis (UTC+1)',
            'Africa/Algiers'=> 'Africa/Algiers (UTC+1)',
            'Africa/Casablanca'=> 'Africa/Casablanca (UTC+1)',
            'Europe/Istanbul'=> 'Europe/Istanbul (UTC+3)',
            'UTC'           => 'UTC',
        ];
    }

    private function generateCode(string $name): string
    {
        $base = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name) ?: 'SCH', 0, 6));
        $i = 1;
        do {
            $code = $base . '-' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            $i++;
        } while (School::withTrashed()->where('code', $code)->exists());
        return $code;
    }
}
