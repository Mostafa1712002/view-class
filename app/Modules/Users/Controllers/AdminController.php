<?php

namespace App\Modules\Users\Controllers;

use App\Modules\Users\Support\StaffAccess;
use App\Http\Controllers\Controller;
use App\Models\EducationalCompany;
use App\Models\JobTitle;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Modules\QuestionBankCore\Models\Compound;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;
use App\Modules\Users\Repositories\Contracts\AdminRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class AdminController extends Controller
{
    use HasSchoolScope;

    private const MANAGER_LINKS = ['company' => 'educational_company_id', 'complex' => 'compound_id'];

    public function __construct(private readonly AdminRepository $admins)
    {
    }

    public function index(Request $request): RedirectResponse
    {
        $this->listSchoolId();
        session()->reflash();

        return redirect()->route('admin.users.team.index', ['tab' => 'admins'] + $request->query());
    }

    public function listData(Request $request): array
    {
        $schoolId = $this->listSchoolId();
        $q = $request->string('q')->toString();
        $jobTitleId = (int) $request->input('job_title_id') ?: null;

        $admins = $this->buildAdminListQuery($schoolId, $q ?: null, $jobTitleId)
            ->with(['jobTitle', 'roles', 'school', 'educationalCompany', 'compound'])
            ->orderBy('users.name')
            ->paginate(25)
            ->withQueryString();

        $jobTitles = JobTitle::query()->forSchool($schoolId)->active()->orderBy('sort_order')->get();

        // === Admins card 55 — page KPIs ===
        $stats = $this->computeAdminStats($schoolId);

        return [
            'admins' => $admins,
            'jobTitles' => $jobTitles,
            'q' => $q,
            'stats' => $stats,
        ];
    }

    /**
     * Shared admin list builder — duplicates the repo's logic so we can
     * inject job_title_id filtering without touching the contract. (card 55)
     */
    private function buildAdminListQuery(?int $schoolId, ?string $search, ?int $jobTitleId)
    {
        $endUserRoles = ['student', 'parent', 'teacher'];

        $q = User::query()
            ->whereHas('roles', fn ($r) => $r->whereNotIn('slug', $endUserRoles))
            ->whereDoesntHave('roles', fn ($r) => $r->whereIn('slug', $endUserRoles));

        $isSuperAdmin = auth()->user()?->isSuperAdmin();
        $managerRoles = ['company-manager', 'complex-manager'];
        if (! $isSuperAdmin) {
            $q->whereDoesntHave('roles', fn ($r) => $r->whereIn('slug', $managerRoles));
        }
        if ($schoolId !== null) {
            $q->where(function ($w) use ($schoolId, $isSuperAdmin, $managerRoles) {
                $w->where('users.school_id', $schoolId)
                  ->orWhereHas('roles', fn ($r) => $r->where('slug', 'super-admin'));
                if ($isSuperAdmin) {
                    $w->orWhereHas('roles', fn ($r) => $r->whereIn('slug', $managerRoles));
                }
            });
        }

        if ($search !== null && trim($search) !== '') {
            $needle = '%'.trim($search).'%';
            $q->where(function ($w) use ($needle) {
                $w->where('users.name', 'like', $needle)
                  ->orWhere('users.username', 'like', $needle)
                  ->orWhere('users.email', 'like', $needle)
                  ->orWhere('users.national_id', 'like', $needle);
            });
        }

        if ($jobTitleId) {
            $q->where('users.job_title_id', $jobTitleId);
        }

        return $q;
    }

    /**
     * Lightweight per-school KPI counts for the admins index page.
     * (Admins card 55)
     */
    private function computeAdminStats(?int $schoolId): array
    {
        $base = $this->buildAdminListQuery($schoolId, null, null);

        $total = (clone $base)->count();
        $active = (clone $base)->where('users.is_active', true)->count();
        $withJob = (clone $base)->whereNotNull('users.job_title_id')->count();
        $super = (clone $base)->whereHas('roles', fn ($r) => $r->where('slug', 'super-admin'))->count();

        return compact('total', 'active', 'withJob', 'super');
    }

    public function create(Request $request): View
    {
        $this->authorizeManagerFields($request);
        $managerType = $request->validate(['manager_type' => 'nullable|in:company,complex'])['manager_type'] ?? null;
        $jobTitles = JobTitle::query()->forSchool($this->activeSchoolId())->active()->orderBy('sort_order')->get();
        $selectedJobTitleId = (int) $request->query('job_title_id') ?: null;
        $schools = $this->assignableSchools();
        $selectedSchoolIds = [];
        return view('admin.users.admins.create', compact('jobTitles', 'selectedJobTitleId', 'schools', 'selectedSchoolIds')
            + $this->managerFormData($managerType));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManagerFields($request);
        $managerType = $request->validate(['manager_type' => 'nullable|in:company,complex'])['manager_type'] ?? null;
        $data = $this->validateAdmin($request, managerType: $managerType);
        // Primary school = first linked school a super-admin picked; a school
        // admin is forced to their own scope. (assignableSchools/writeSchoolId
        // live in HasSchoolScope, shared with the student/teacher/parent forms.)
        $schoolId = auth()->user()?->isSuperAdmin()
            ? ((int) ($data['school_ids'][0] ?? 0) ?: null)
            : $this->activeSchoolId();
        $photoPath = $request->hasFile('profile_picture')
            ? $request->file('profile_picture')->store('admins', 'public')
            : null;
        $name = $this->composeName($data);
        DB::transaction(function () use ($data, $schoolId, $photoPath, $name, $managerType) {
            $plain = ($data['password'] ?? null) ?: ($data['national_id'] ?? str()->random(8));
            $user = new User($this->withoutNulls(array_merge([
                'school_id' => $schoolId,
                'name' => $name,
                'name_ar' => $name,
                'username' => $data['username'],
                'email' => ($data['email'] ?? null) ?: ($data['username'].'@viewclass.local'),
                'national_id' => $data['national_id'] ?? null,
                'job_title_id' => $data['job_title_id'] ?? null,
                'gender' => $data['gender'] ?? null,
                'phone' => $data['phone'] ?? null,
                'profile_picture' => $photoPath,
                'password' => Hash::make($plain),
                'plain_password_for_card' => encrypt($plain),
                'is_active' => true,
                'status' => 'active',
            ], $this->profileAttributes($data))));
            if ($managerType !== null) {
                $user->forceFill([
                    'school_id' => null,
                    self::MANAGER_LINKS[$managerType] => $data[self::MANAGER_LINKS[$managerType]],
                ])->save();
                $user->roles()->sync([
                    Role::where('slug', 'school-admin')->sole()->id,
                    Role::where('slug', $managerType.'-manager')->sole()->id,
                ]);

                return;
            }
            $user->save();
            // Non-admin titles (counselor, supervisor, canteen…) become «موظف»:
            // access from the job title only. Manager/vice/custom titles stay school-admin.
            $isStaff = in_array($user->jobTitle?->slug, StaffAccess::STAFF_TITLE_SLUGS, true);
            $role = Role::where('slug', $isStaff ? StaffAccess::ROLE : 'school-admin')->first();
            if ($role) {
                $user->roles()->syncWithoutDetaching($role);
            }
            // Link the admin to the schools it manages (super-admin only, card #307).
            if (! $isStaff && auth()->user()?->isSuperAdmin() && ! empty($data['school_ids'])) {
                $user->managedSchools()->sync($data['school_ids']);
            }
        });
        return redirect()->route('admin.users.admins.index')
            ->with('status', __('users.admin_created'));
    }

    public function edit(int $id): View|RedirectResponse
    {
        $admin = $this->admins->findScoped($id, $this->activeSchoolId());
        if (!$admin) {
            return redirect()->route('admin.users.admins.index')->with('error', __('users.not_found'));
        }
        $jobTitles = JobTitle::query()->forSchool($this->activeSchoolId())->active()->orderBy('sort_order')->get();
        $selectedJobTitleId = $admin->job_title_id;
        $schools = $this->assignableSchools();
        $selectedSchoolIds = $admin->managedSchools()->pluck('schools.id')->all();
        return view('admin.users.admins.edit', compact('admin', 'jobTitles', 'selectedJobTitleId', 'schools', 'selectedSchoolIds')
            + $this->managerFormData($this->managerType($admin)));
    }

    public function show(int $id): View|RedirectResponse
    {
        $admin = $this->admins->findScoped($id, $this->activeSchoolId());
        if (!$admin) {
            return redirect()->route('admin.users.admins.index')->with('error', __('users.not_found'));
        }
        $admin->loadMissing(['jobTitle', 'roles']);
        return view('admin.users.admins.show', compact('admin'));
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $admin = $this->admins->findScoped($id, $this->activeSchoolId());
        if (!$admin) {
            return redirect()->route('admin.users.admins.index')->with('error', __('users.not_found'));
        }
        $this->authorizeManagerFields($request);
        $managerType = $this->managerType($admin);
        $data = $this->validateAdmin($request, $id, $managerType);
        $name = $this->composeName($data);
        $admin->fill(array_merge([
            'name' => $name,
            'name_ar' => $name,
            'username' => $data['username'],
            'email' => ($data['email'] ?? null) ?: ($data['username'].'@viewclass.local'),
            'national_id' => $data['national_id'] ?? null,
            'job_title_id' => $data['job_title_id'] ?? null,
            'gender' => $data['gender'] ?? ($managerType !== null ? $admin->gender : null),
            'phone' => $data['phone'] ?? null,
        ], $this->profileAttributes($data)));
        if ($request->hasFile('profile_picture')) {
            $admin->profile_picture = $request->file('profile_picture')->store('admins', 'public');
        }
        if (!empty($data['password'])) {
            $admin->password = Hash::make($data['password']);
            $admin->plain_password_for_card = encrypt($data['password']);
        }
        if ($managerType !== null) {
            $managerLink = self::MANAGER_LINKS[$managerType];
            $admin->forceFill([$managerLink => $data[$managerLink]]);
        }
        $admin->save();
        // Sync managed schools (super-admin only, card #307).
        if ($managerType === null && auth()->user()?->isSuperAdmin()) {
            $admin->managedSchools()->sync($data['school_ids'] ?? []);
        }
        return redirect()->route('admin.users.admins.index')
            ->with('status', __('users.admin_updated'));
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        $admin = $this->admins->findScoped($id, $this->activeSchoolId());
        if (! $admin) {
            return redirect()->back()->with('error', __('users.not_found'));
        }

        // Guard against accidental deletion: the acting admin must re-enter their
        // own password to confirm (see the delete modal in admins/index).
        if (! Hash::check((string) $request->input('confirm_password'), (string) auth()->user()->password)) {
            return redirect()->back()
                ->with('error', __('users.delete_password_wrong'));
        }

        $admin->delete();
        return redirect()->back()
            ->with('status', __('users.admin_deleted'));
    }

    public function supervisees(int $id): View|RedirectResponse
    {
        $admin = $this->admins->findScoped($id, $this->activeSchoolId());
        if (!$admin) {
            return redirect()->route('admin.users.admins.index')->with('error', __('users.not_found'));
        }
        $schoolId = $this->activeSchoolId();
        $jobSlug = optional($admin->jobTitle)->slug;
        $type = $jobSlug === 'counselor' ? 'student' : 'teacher';

        $candidates = User::query()
            ->whereHas('roles', fn ($r) => $r->where('slug', $type))
            ->when($schoolId, fn ($q) => $q->where('school_id', $schoolId))
            ->orderBy('name')
            ->get();

        $assigned = DB::table('admin_supervisees')
            ->where('admin_id', $admin->id)
            ->where('supervisee_type', $type)
            ->pluck('supervisee_id')
            ->all();

        return view('admin.users.admins.supervisees', compact('admin', 'candidates', 'assigned', 'type'));
    }

    public function syncSupervisees(Request $request, int $id): RedirectResponse
    {
        $admin = $this->admins->findScoped($id, $this->activeSchoolId());
        if (!$admin) {
            return redirect()->route('admin.users.admins.index')->with('error', __('users.not_found'));
        }
        $type = $request->input('type', 'teacher');
        $ids = collect($request->input('ids', []))->map(fn ($v) => (int) $v)->filter()->all();

        DB::transaction(function () use ($admin, $type, $ids) {
            DB::table('admin_supervisees')
                ->where('admin_id', $admin->id)
                ->where('supervisee_type', $type)
                ->delete();
            foreach ($ids as $sid) {
                DB::table('admin_supervisees')->insert([
                    'admin_id' => $admin->id,
                    'supervisee_type' => $type,
                    'supervisee_id' => $sid,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
        return redirect()->route('admin.users.admins.supervisees', $admin->id)
            ->with('status', __('users.supervisees_synced'));
    }

    private function authorizeManagerFields(Request $request): void
    {
        abort_if($request->hasAny(['manager_type', ...array_values(self::MANAGER_LINKS)])
            && ! $request->user()->isSuperAdmin(), 403);
    }

    private function managerType(User $admin): ?string
    {
        return match (true) {
            $admin->isCompanyManager() => 'company',
            $admin->isComplexManager() => 'complex',
            default => null,
        };
    }

    private function managerFormData(?string $managerType): array
    {
        return [
            'managerType' => $managerType,
            'managerLink' => self::MANAGER_LINKS[$managerType] ?? null,
            'managerOptions' => match ($managerType) {
                'company' => EducationalCompany::orderBy('name_ar')->get(),
                'complex' => Compound::orderBy('name_ar')->get(),
                default => collect(),
            },
        ];
    }

    private function validateAdmin(Request $request, ?int $id = null, ?string $managerType = null): array
    {
        return $request->validate([
            'name' => 'nullable|string|max:255',
            'username' => 'required|string|max:64|unique:users,username'.($id ? ','.$id : ''),
            'email' => 'nullable|email|max:255|unique:users,email'.($id ? ','.$id : ''),
            'national_id' => 'nullable|string|max:32',
            'first_name' => 'nullable|string|max:64',
            'father_name' => 'nullable|string|max:64',
            'grandfather_name' => 'nullable|string|max:64',
            'family_name' => 'nullable|string|max:64',
            'name_en' => 'nullable|string|max:255',
            'date_of_birth' => 'nullable|date',
            'birth_place' => 'nullable|string|max:128',
            'nationality' => 'nullable|string|max:64',
            'address' => 'nullable|string|max:500',
            'job_title_id' => $managerType === null ? 'nullable|integer|exists:job_titles,id' : 'exclude',
            'gender' => 'nullable|in:male,female',
            'phone' => 'nullable|string|max:32',
            'phone_secondary' => 'nullable|string|max:32',
            'whatsapp' => 'nullable|string|max:32',
            'password' => 'nullable|string|min:6|max:64',
            'profile_picture' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'school_ids' => $managerType === null ? 'nullable|array' : 'exclude',
            'school_ids.*' => 'integer|exists:schools,id',
            'educational_company_id' => $managerType === 'company' ? 'required|integer|exists:educational_companies,id' : 'exclude',
            'compound_id' => $managerType === 'complex' ? 'required|integer|exists:compounds,id,deleted_at,NULL' : 'exclude',
        ]);
    }

    /**
     * Compose a full display name from the detailed name parts when the
     * single "name" field is left blank. Falls back to the given name.
     */
    private function composeName(array $data): string
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        $parts = array_filter([
            $data['first_name'] ?? null,
            $data['father_name'] ?? null,
            $data['grandfather_name'] ?? null,
            $data['family_name'] ?? null,
        ], fn ($v) => trim((string) $v) !== '');
        $composed = trim(implode(' ', $parts));
        return $composed !== '' ? $composed : ($data['username'] ?? '');
    }

    /**
     * Build the shared profile attributes written on both store and update.
     */
    private function profileAttributes(array $data): array
    {
        return [
            'first_name' => $data['first_name'] ?? null,
            'father_name' => $data['father_name'] ?? null,
            'grandfather_name' => $data['grandfather_name'] ?? null,
            'family_name' => $data['family_name'] ?? null,
            'name_en' => $data['name_en'] ?? null,
            'date_of_birth' => $data['date_of_birth'] ?? null,
            'birth_place' => $data['birth_place'] ?? null,
            'nationality' => $data['nationality'] ?? null,
            'address' => $data['address'] ?? null,
            'phone_secondary' => $data['phone_secondary'] ?? null,
            'whatsapp' => $data['whatsapp'] ?? null,
        ];
    }
}
