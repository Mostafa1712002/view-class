<?php

namespace App\Modules\QuestionBanks\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\QuestionBank;
use App\Models\QuestionBankAccessRequest;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Modules\QuestionBanks\Notifications\BankAccessDecided;
use App\Modules\QuestionBanks\Notifications\BankAccessRequested;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use App\Modules\QuestionBanks\Support\AwwalPlusAccess;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class QuestionBankController extends Controller
{
    use HasSchoolScope;

    public function __construct(private QuestionBankRepository $banks) {}

    public function index(Request $request): View
    {
        $schoolId = $this->activeSchoolId();
        $filters = $this->extractFilters($request);

        $banks = $this->banks->paginate($schoolId, $filters);
        $stats = $this->banks->stats($schoolId);

        $visibleBanks = QuestionBank::query()
            ->where('is_library', false)
            ->visibleToSchool($schoolId, includeOwner: true)
            ->accessibleTo($request->user());
        $schools = School::whereIn('id', (clone $visibleBanks)->select('school_id'))->orderBy('name')->get(['id', 'name']);
        $terms = AcademicTerm::whereIn('id', $visibleBanks->select('semester_id'))
            ->with('academicYear:id,name')->orderByDesc('academic_year_id')->orderBy('sort_order')->get();
        $creators = $this->creatorsForSchool($schoolId);

        $vocab = $this->vocabulary();

        // Owner-bank access state for a school-admin (drives request/copy buttons).
        $approvedOwnerBankIds = [];
        $pendingOwnerBankIds = [];
        $user = auth()->user();
        if ($user && ! $user->isSuperAdmin() && $schoolId) {
            $reqs = QuestionBankAccessRequest::where('school_id', $schoolId)->get(['question_bank_id', 'status']);
            $approvedOwnerBankIds = $reqs->where('status', 'approved')->pluck('question_bank_id')->all();
            $pendingOwnerBankIds = $reqs->where('status', 'pending')->pluck('question_bank_id')->all();
        }

        return view('admin.question-banks.index', [
            'banks'        => $banks,
            'stats'        => $stats,
            'approvedOwnerBankIds' => $approvedOwnerBankIds,
            'pendingOwnerBankIds'  => $pendingOwnerBankIds,
            'filters'      => $filters,
            'schools'      => $schools,
            'terms'        => $terms,
            'creators'     => $creators,
            'statuses'     => $vocab['statuses'],
            'sources'      => $vocab['sources'],
            'grades'       => $vocab['grades'],
            'categories'   => $vocab['categories'],
        ]);
    }

    public function library(): View
    {
        $banks = $this->banks->library();
        return view('admin.question-banks.library', compact('banks'));
    }

    public function clone(int $id): RedirectResponse
    {
        $template = QuestionBank::query()->where('is_library', true)->findOrFail($id);
        $schoolId = $this->activeSchoolId();
        $copy = $this->banks->clone($template, $schoolId, auth()->id());

        return redirect()
            ->route('admin.question-banks.edit', $copy->id)
            ->with('success', __('sprint4.question_banks.flash.cloned'));
    }

    public function create(): View
    {
        $schoolId = $this->activeSchoolId();
        $bank = new QuestionBank([
            'visibility' => QuestionBank::VISIBILITY_PRIVATE,
            'status' => QuestionBank::STATUS_ACTIVE,
            'source' => QuestionBank::SOURCE_MANUAL,
        ]);
        $subjects = $this->subjectsForSchool($schoolId);
        $teachers = $this->teachersForSchool($schoolId);
        $shareSchools = $this->schoolsForSharing();
        $vocab = $this->vocabulary();

        return view('admin.question-banks.create', array_merge([
            'bank'         => $bank,
            'subjects'     => $subjects,
            'teachers'     => $teachers,
            'shareSchools' => $shareSchools,
            'terms'        => $this->termsForSchool($schoolId),
        ], $vocab));
    }

    public function createBatch(): View
    {
        $schoolId = $this->activeSchoolId();
        $subjects = $this->subjectsForSchool($schoolId);
        $vocab    = $this->vocabulary();

        return view('admin.question-banks.create-batch', array_merge([
            'subjects'     => $subjects,
            'shareSchools' => $this->schoolsForSharing(),
            'terms'        => $this->termsForSchool($schoolId),
        ], $vocab));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateBank($request);

        // «الأول بلس» owner tier: super-admin only; persisted as a public bank flagged is_owner_bank.
        $wantsOwner = ($data['visibility'] === 'owner');
        if ($wantsOwner) {
            if (! (auth()->user()?->isSuperAdmin() ?? false)) {
                abort(403, __('question_banks.error_general_forbidden'));
            }
            $data['visibility'] = 'public';
            $data['is_owner_bank'] = true;
        }

        // Only super-admin or school-admin can create general (public) banks.
        if ($data['visibility'] === 'public' && ! $this->canManageGeneralBanks()) {
            abort(403, __('question_banks.error_general_forbidden'));
        }

        // Auto-derive bank name from the single subject_id when provided.
        $singleSubjectId = $data['subject_id'] ?? null;
        if ($singleSubjectId) {
            $subject = Subject::find($singleSubjectId);
            $derivedNameAr = $subject ? ('بنك أسئلة ' . $subject->name) : ($data['name_ar'] ?? '');
            $derivedNameEn = $subject?->name_en ? ('Question Bank — ' . $subject->name_en) : ($data['name_en'] ?? null);
        } else {
            $derivedNameAr = $data['name_ar'] ?? '';
            $derivedNameEn = $data['name_en'] ?? null;
        }

        $subjectIds  = $singleSubjectId ? [(int) $singleSubjectId] : [];
        $memberRoles = $this->memberRolesFromRequest($data);
        $schoolIds   = $data['visibility'] === 'public' ? ($data['school_ids'] ?? []) : [];

        $payload = [
            'name_ar'                 => $derivedNameAr,
            'name_en'                 => $derivedNameEn,
            'description'             => $data['description'] ?? null,
            'school_id'               => $this->resolveSchoolForPayload($data),
            'is_library'              => false,
            'visibility'              => $data['visibility'],
            'status'                  => $data['status'],
            'source'                  => QuestionBank::SOURCE_MANUAL,
            'grade_level'             => $data['grade_level'] ?? null,
            'semester_id'             => $data['semester_id'] ?? null,
            // Only a super-admin can carve a bank into the owner («منصة الأول») tier.
            'is_owner_bank'           => (auth()->user()?->isSuperAdmin() ?? false) && (bool) ($data['is_owner_bank'] ?? false),
            'created_by'              => auth()->id(),
        ];

        $this->banks->create($payload, $subjectIds, $memberRoles, $schoolIds);

        return redirect()
            ->route('admin.question-banks.index')
            ->with('success', __('question_banks.flash_created'));
    }

    public function storeBatch(Request $request): RedirectResponse
    {
        // Multi-tenant scope: a non-super-admin may only batch-create banks for
        // subjects that belong to their own school (or company/global subjects
        // with a null school_id). Super-admin (null active school) is unrestricted.
        $activeSchoolId = $this->activeSchoolId();
        $subjectScope = Rule::exists('subjects', 'id')->where(function ($q) use ($activeSchoolId) {
            if ($activeSchoolId !== null) {
                $q->where(function ($qq) use ($activeSchoolId) {
                    $qq->where('school_id', $activeSchoolId)->orWhereNull('school_id');
                });
            }
        });

        $data = $request->validate([
            'visibility'    => ['required', 'in:public,private'],
            'status'        => ['required', 'in:active,inactive,under_review,archived'],
            'grade_level'   => ['required', 'integer', 'min:1', 'max:12'],
            'semester_id'   => ['required', 'integer', $this->termRule()],
            'subject_ids'   => ['required', 'array', 'min:1'],
            'subject_ids.*' => ['integer', $subjectScope],
            'school_ids'    => ['nullable', 'array'],
            'school_ids.*'  => ['integer', 'exists:schools,id'],
            'skip_existing' => ['nullable', 'boolean'],
        ], $this->requiredMessages());

        if ($data['visibility'] === 'public' && ! $this->canManageGeneralBanks()) {
            abort(403, __('question_banks.error_general_forbidden'));
        }

        $schoolId     = $this->resolveSchoolForPayload($data);
        $skipExisting = (bool) ($data['skip_existing'] ?? true);
        $schoolIds    = $data['visibility'] === 'public' ? ($data['school_ids'] ?? []) : [];
        $memberRoles  = [];
        $termId       = $data['semester_id'] ?? null;

        $created = 0;
        $skipped = 0;

        foreach ($data['subject_ids'] as $subjectId) {
            // Re-verify scope inside the loop (defense in depth); reject cross-tenant.
            $subject = Subject::where('id', $subjectId)
                ->when($activeSchoolId !== null, fn ($q) => $q->where(
                    fn ($qq) => $qq->where('school_id', $activeSchoolId)->orWhereNull('school_id')
                ))
                ->first();
            abort_if(! $subject, 403, __('question_banks.error_general_forbidden'));

            // Duplicate check: same school + subject + grade + term
            $duplicateQuery = QuestionBank::query()
                ->where('school_id', $schoolId)
                ->where('grade_level', $data['grade_level'] ?? null)
                ->whereHas('subjects', fn ($q) => $q->where('subjects.id', $subjectId));

            if ($termId !== null) {
                $duplicateQuery->where('semester_id', $termId);
            }

            if ($duplicateQuery->exists()) {
                if ($skipExisting) {
                    $skipped++;
                    continue;
                }
            }

            $payload = [
                'name_ar'                 => 'بنك أسئلة ' . $subject->name,
                'name_en'                 => $subject->name_en ? 'Question Bank — ' . $subject->name_en : null,
                'school_id'               => $schoolId,
                'is_library'              => false,
                'visibility'              => $data['visibility'],
                'status'                  => $data['status'],
                'source'                  => QuestionBank::SOURCE_MANUAL,
                'grade_level'             => $data['grade_level'] ?? null,
                'semester_id'             => $termId,
                'created_by'              => auth()->id(),
            ];

            $this->banks->create($payload, [$subjectId], $memberRoles, $schoolIds);
            $created++;
        }

        $message = $skipped > 0
            ? __('question_banks.batch_created_partial', ['created' => $created, 'skipped' => $skipped])
            : __('question_banks.batch_created_success', ['count' => $created]);

        return redirect()->route('admin.question-banks.index')->with('success', $message);
    }

    public function edit(int $id): View
    {
        $schoolId = $this->activeSchoolId();
        $bank = $this->banks->findScoped($id, $schoolId);
        abort_if(! $bank, 404);
        abort_unless((new AwwalPlusAccess)->canManageBank(auth()->user(), $bank), 403, __('question_banks.awwal_plus_write_forbidden'));

        $subjects = $this->subjectsForSchool($schoolId);
        $teachers = $this->teachersForSchool($schoolId);
        $shareSchools = $this->schoolsForSharing();
        $vocab = $this->vocabulary();

        return view('admin.question-banks.edit', array_merge([
            'bank' => $bank,
            'subjects' => $subjects,
            'teachers' => $teachers,
            'shareSchools' => $shareSchools,
            'terms'        => $this->termsForSchool($schoolId),
        ], $vocab));
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $schoolId = $this->activeSchoolId();
        $bank = $this->banks->findScoped($id, $schoolId);
        abort_if(! $bank, 404);
        abort_unless((new AwwalPlusAccess)->canManageBank(auth()->user(), $bank), 403, __('question_banks.awwal_plus_write_forbidden'));

        $data = $this->validateBank($request);

        // «الأول بلس» owner tier: super-admin only; persisted as a public bank flagged is_owner_bank.
        $wantsOwner = ($data['visibility'] === 'owner');
        if ($wantsOwner) {
            if (! (auth()->user()?->isSuperAdmin() ?? false)) {
                abort(403, __('question_banks.error_general_forbidden'));
            }
            $data['visibility'] = 'public';
            $data['is_owner_bank'] = true;
        }

        // Only super-admin or school-admin can update/change a general bank.
        $becomingPublic = $data['visibility'] === 'public';
        if ($becomingPublic && ! $this->canManageGeneralBanks()) {
            abort(403, __('question_banks.error_general_forbidden'));
        }

        $subjectIds = ! empty($data['subject_id']) ? [(int) $data['subject_id']] : null;
        $memberRoles = $this->memberRolesFromRequest($data);
        $schoolIds = $becomingPublic ? ($data['school_ids'] ?? []) : [];

        $this->banks->update($bank, [
            'name_ar' => $data['name_ar'],
            'name_en' => $data['name_en'] ?? null,
            'description' => $data['description'] ?? null,
            'visibility' => $data['visibility'],
            'status' => $data['status'],
            'grade_level' => $data['grade_level'] ?? null,
            'semester_id' => $data['semester_id'] ?? null,
            'is_owner_bank' => (auth()->user()?->isSuperAdmin() ?? false) && (bool) ($data['is_owner_bank'] ?? false),
        ], $subjectIds, $memberRoles, $schoolIds);

        // The repository drops nulls, so clearing the term needs an explicit write.
        if (empty($data['semester_id'])) {
            $bank->forceFill(['semester_id' => null])->save();
        }

        return redirect()
            ->route('admin.question-banks.index')
            ->with('success', __('question_banks.flash_updated'));
    }

    /**
     * Quick-approve: move a bank from under_review → active.
     */
    public function approve(int $id): RedirectResponse
    {
        abort_unless($this->canManageGeneralBanks(), 403, __('question_banks.error_general_forbidden'));

        $schoolId = $this->activeSchoolId();
        $bank = $this->banks->findScoped($id, $schoolId);
        abort_if(! $bank, 404);
        abort_unless((new AwwalPlusAccess)->canManageBank(auth()->user(), $bank), 403, __('question_banks.awwal_plus_write_forbidden'));

        $this->banks->approve($bank);

        return redirect()
            ->route('admin.question-banks.index')
            ->with('success', __('question_banks.flash_approved'));
    }

    /**
     * Promote a private bank to public.
     * Super-admin only.
     */
    public function promote(Request $request, int $id): RedirectResponse
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $schoolId = $this->activeSchoolId();
        $bank = $this->banks->findScoped($id, $schoolId);
        abort_if(! $bank, 404);
        abort_if($bank->visibility === QuestionBank::VISIBILITY_PUBLIC, 422);

        $schoolIds = $request->input('school_ids', []);
        $this->banks->promote($bank, $schoolIds);

        return redirect()
            ->route('admin.question-banks.index')
            ->with('success', __('question_banks.flash_promoted'));
    }

    /**
     * Copy all approved questions from a general bank into a new private bank
     * for the authenticated user's school.
     */
    public function copyToMySchool(Request $request, int $id): RedirectResponse
    {
        $schoolId = $this->activeSchoolId();
        abort_if(! $schoolId, 403);

        $bank = $this->banks->findScoped($id, $schoolId);
        abort_if(! $bank, 404);
        abort_if($bank->is_owner_bank, 403, __('question_banks.access_not_granted'));
        abort_if($bank->visibility !== QuestionBank::VISIBILITY_PUBLIC, 422);

        $copy = $this->banks->copyToSchool($bank, $schoolId, auth()->id());

        return redirect()
            ->route('admin.question-banks.edit', $copy->id)
            ->with('success', __('question_banks.flash_copied'));
    }

    // ---- Phase 3: promote selected questions into a public/owner bank ----

    public function copyQuestions(Request $request, int $bankId): RedirectResponse
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $data = $request->validate([
            'question_ids'     => ['required', 'array', 'min:1'],
            'question_ids.*'   => ['integer'],
            'destination_bank_id' => ['required', 'integer'],
        ]);

        // Source bank + destination bank must both exist; destination must be a
        // public or owner bank (not a private school bank).
        $src = QuestionBank::findOrFail($bankId);
        $dest = QuestionBank::findOrFail((int) $data['destination_bank_id']);
        abort_if($dest->id === $src->id, 422);
        abort_unless($dest->is_owner_bank || $dest->visibility === QuestionBank::VISIBILITY_PUBLIC, 422, __('question_banks.copy_dest_invalid'));

        $result = $this->banks->copyQuestions($data['question_ids'], $dest, auth()->id(), $src->id);

        return redirect()
            ->back()
            ->with('success', __('question_banks.flash_questions_copied', ['count' => $result['copied'], 'bank' => $dest->name_ar]));
    }

    /** Destination banks a super-admin may promote INTO: public + owner banks. */
    public function promotionTargets(): \Illuminate\Support\Collection
    {
        return QuestionBank::query()
            ->where('is_library', false)
            ->where(fn ($q) => $q->where('is_owner_bank', true)->orWhere('visibility', QuestionBank::VISIBILITY_PUBLIC))
            ->orderBy('name_ar')
            ->get(['id', 'name_ar', 'name_en', 'is_owner_bank', 'visibility']);
    }

    // ---- Phase 4: cross-tenant access request + approval ----

    public function requestAccess(Request $request, int $bankId): RedirectResponse
    {
        $schoolId = $this->activeSchoolId();
        abort_if(! $schoolId, 403);

        $bank = QuestionBank::findOrFail($bankId);
        abort_unless($bank->is_owner_bank, 422, __('question_banks.access_only_owner'));

        $req = QuestionBankAccessRequest::updateOrCreate(
            ['question_bank_id' => $bank->id, 'school_id' => $schoolId],
            ['requested_by' => auth()->id(), 'status' => 'pending', 'decided_by' => null, 'decided_at' => null],
        );

        $schoolName = School::whereKey($schoolId)->value('name') ?? '';
        foreach ($this->superAdmins() as $admin) {
            $this->pushNotice($admin, new BankAccessRequested($bank->id, $bank->name_ar ?? '', $schoolName), route('admin.question-banks.access-requests'));
        }

        return redirect()->back()->with('success', __('question_banks.flash_access_requested'));
    }

    public function accessRequests(): View
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $requests = QuestionBankAccessRequest::with(['bank:id,name_ar,name_en', 'school:id,name', 'requester:id,name,username'])
            ->orderByRaw("FIELD(status,'pending','approved','rejected')")
            ->orderByDesc('id')
            ->paginate(30);

        return view('admin.question-banks.access-requests', compact('requests'));
    }

    /** The notifications table is the app's own (user_id/title/body), not Laravel's database channel. */
    private function pushNotice(User $user, \Illuminate\Notifications\Notification $notice, string $url): void
    {
        $data = $notice->toArray($user);
        \App\Models\Notification::create([
            'user_id' => $user->id,
            'type' => $data['type'],
            'title' => $data['title'],
            'body' => $data['message'],
            'color' => 'info',
            'action_url' => $url,
        ]);
    }

    public function decideAccessRequest(Request $request, int $requestId): RedirectResponse
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $decision = $request->validate(['decision' => ['required', 'in:approved,rejected']])['decision'];
        $req = QuestionBankAccessRequest::with('bank')->findOrFail($requestId);

        $req->update(['status' => $decision, 'decided_by' => auth()->id(), 'decided_at' => now()]);

        $admins = User::where('school_id', $req->school_id)
            ->whereHas('roles', fn ($r) => $r->where('slug', 'school-admin'))
            ->get();
        foreach ($admins as $admin) {
            $this->pushNotice($admin, new BankAccessDecided($req->question_bank_id, $req->bank->name_ar ?? '', $decision === 'approved'), route('admin.question-banks.index', ['tab' => 'owner']));
        }

        return redirect()->back()->with('success', __('question_banks.flash_access_decided'));
    }

    /** School copies from an owner bank — gated by an approved access request. */
    public function copyFromOwner(Request $request, int $bankId): RedirectResponse
    {
        $schoolId = $this->activeSchoolId();
        abort_if(! $schoolId, 403);

        $bank = QuestionBank::findOrFail($bankId);
        abort_unless($bank->is_owner_bank, 422);
        abort_unless($this->banks->hasApprovedAccess($bank->id, $schoolId), 403, __('question_banks.access_not_granted'));

        $copy = $this->banks->copyToSchool($bank, $schoolId, auth()->id());

        return redirect()
            ->route('admin.question-banks.edit', $copy->id)
            ->with('success', __('question_banks.flash_copied'));
    }

    /** @return \Illuminate\Support\Collection<int,User> */
    private function superAdmins(): \Illuminate\Support\Collection
    {
        return User::whereHas('roles', fn ($r) => $r->where('slug', 'super-admin'))->get();
    }

    public function destroy(int $id): RedirectResponse
    {
        $schoolId = $this->activeSchoolId();
        $bank = $this->banks->findScoped($id, $schoolId);
        abort_if(! $bank, 404);
        abort_unless((new AwwalPlusAccess)->canManageBank(auth()->user(), $bank), 403, __('question_banks.awwal_plus_write_forbidden'));

        $this->banks->delete($bank);

        return redirect()
            ->route('admin.question-banks.index')
            ->with('success', __('question_banks.flash_deleted'));
    }

    private function extractFilters(Request $request): array
    {
        $tab = $request->get('tab', 'all');
        // Map tab shortcuts to visibility/status filters (don't override explicit filter values)
        $visibilityFromTab = match ($tab) {
            'general' => 'public',
            'private' => 'private',
            'owner'   => null,
            default   => $request->get('visibility'),
        };
        $statusFromTab = ($tab === 'under_review') ? 'under_review' : $request->get('status');

        return [
            'q'          => trim((string) $request->get('q', '')),
            'visibility' => $visibilityFromTab,
            // The owner («منصة الأول») tier is carved out of the other tabs.
            'is_owner_bank' => $tab === 'owner',
            'status'     => $statusFromTab,
            'subject_id' => $request->get('subject_id'),
            'school_id' => $request->get('school_id'),
            'semester_id' => $request->get('semester_id'),
            'grade_level' => $request->get('grade_level'),
            'creator_id' => $request->get('creator_id'),
        ];
    }

    private function validateBank(Request $request): array
    {
        $data = $request->validate([
            'name_ar'                 => ['nullable', 'string', 'max:255'],
            'name_en'                 => ['nullable', 'string', 'max:255'],
            'description'             => ['nullable', 'string', 'max:1000'],
            'visibility'              => ['required', 'in:public,private,owner'],
            'is_owner_bank'           => ['nullable', 'boolean'],
            'status'                  => ['required', 'in:active,inactive,under_review,archived'],
            'grade_level'             => ['required', 'integer', 'min:1', 'max:12'],
            'semester_id'             => ['required', 'integer', $this->termRule()],
            'subject_id'              => ['required', 'integer', 'exists:subjects,id'],
            'viewer_ids'              => ['nullable', 'array'],
            'viewer_ids.*'            => ['integer', Rule::in($this->memberCandidateIds())],
            'editor_ids'              => ['nullable', 'array'],
            'editor_ids.*'            => ['integer', Rule::in($this->memberCandidateIds())],
            'school_ids'              => ['nullable', 'array'],
            'school_ids.*'            => ['integer', 'exists:schools,id'],
        ], $this->requiredMessages());

        // One account cannot be both view-only and add/edit.
        if (array_intersect($data['viewer_ids'] ?? [], $data['editor_ids'] ?? [])) {
            throw ValidationException::withMessages(['editor_ids' => __('question_banks.form.member_in_both')]);
        }

        return $data;
    }

    /** @return array<int,string> user id => 'viewer'|'editor' */
    private function memberRolesFromRequest(array $data): array
    {
        return collect($data['viewer_ids'] ?? [])->mapWithKeys(fn ($id) => [(int) $id => 'viewer'])
            ->union(collect($data['editor_ids'] ?? [])->mapWithKeys(fn ($id) => [(int) $id => 'editor']))
            ->all();
    }

    private function memberCandidateIds(): array
    {
        return $this->teachersForSchool($this->activeSchoolId())->pluck('id')->all();
    }

    private function requiredMessages(): array
    {
        return [
            'subject_id.required'  => __('question_banks.required_subject'),
            'subject_ids.required' => __('question_banks.required_subject'),
            'subject_ids.min'      => __('question_banks.required_subject'),
            'grade_level.required' => __('question_banks.required_grade'),
            'semester_id.required' => __('question_banks.required_term'),
        ];
    }

    /**
     * Public banks created from inside a school stay attached to that school
     * (so the school still owns it) but become visible everywhere thanks to
     * the visibility flag. A super-admin without an active school scope can
     * still create a true platform-wide public bank (school_id = null).
     */
    private function resolveSchoolForPayload(array $data): ?int
    {
        return $this->activeSchoolId();
    }

    /** Terms of the school's academic years (all schools for a super-admin without an active school). */
    private function termsForSchool(?int $schoolId): \Illuminate\Support\Collection
    {
        return AcademicTerm::query()
            ->with('academicYear:id,name,is_current')
            ->whereHas('academicYear', fn ($q) => $schoolId !== null ? $q->where('school_id', $schoolId) : $q)
            ->orderBy('academic_year_id', 'desc')->orderBy('sort_order')
            ->get();
    }

    private function termRule()
    {
        $schoolId = $this->activeSchoolId();

        return Rule::exists('academic_terms', 'id')->where(fn ($q) => $schoolId === null ? $q : $q->whereIn(
            'academic_year_id',
            AcademicYear::where('school_id', $schoolId)->select('id')
        ));
    }

    private function subjectsForSchool(?int $schoolId): \Illuminate\Support\Collection
    {
        $query = Subject::query()->select('id', 'name', 'name_en', 'grade_levels')->where('is_active', true);
        if ($schoolId !== null) {
            $query->where('school_id', $schoolId);
        }
        return $query->orderBy('name')->get();
    }

    private function teachersForSchool(?int $schoolId): \Illuminate\Support\Collection
    {
        $query = User::query()->select('id', 'name', 'username');
        if ($schoolId !== null) {
            $query->where('school_id', $schoolId);
        }
        $query->whereHas('roles', function ($q) {
            $q->whereIn('slug', ['teacher', 'school-admin', 'super-admin']);
        });
        return $query->orderBy('name')->get();
    }

    /**
     * Schools selectable as sharing targets for a general (public) bank.
     * Super-admins see every school; a school-scoped admin sees the schools in
     * the same educational company (so a group of schools can share one bank).
     */
    private function schoolsForSharing(): \Illuminate\Support\Collection
    {
        $query = \App\Models\School::query()
            ->select('id', 'name', 'name_ar', 'name_en')
            ->where('is_active', true);

        $user = auth()->user();
        if ($user && ! $user->isSuperAdmin()) {
            $companyId = \App\Models\School::query()
                ->whereKey($user->school_id)
                ->value('educational_company_id');
            if ($companyId !== null) {
                $query->where('educational_company_id', $companyId);
            } elseif ($user->school_id) {
                $query->whereKey($user->school_id);
            }
        }

        return $query->orderBy('name')->get();
    }

    /**
     * Super-admin or school-admin can create/edit/approve general (public) banks.
     */
    private function canManageGeneralBanks(): bool
    {
        $user = auth()->user();
        return $user && ($user->isSuperAdmin() || $user->isSchoolAdmin());
    }

    private function creatorsForSchool(?int $schoolId): \Illuminate\Support\Collection
    {
        $bankQuery = QuestionBank::query()
            ->select('created_by')
            ->visibleToSchool($schoolId, includeOwner: true)
            ->where('is_library', false)
            ->whereNotNull('created_by');

        $ids = $bankQuery->distinct()->pluck('created_by');
        if ($ids->isEmpty()) {
            return collect();
        }

        return User::query()
            ->select('id', 'name', 'username')
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get();
    }

    private function vocabulary(): array
    {
        return [
            'visibilities' => [
                QuestionBank::VISIBILITY_PUBLIC => __('question_banks.visibility_public'),
                QuestionBank::VISIBILITY_PRIVATE => __('question_banks.visibility_private'),
                'owner' => __('question_banks.tab_owner'),
            ],
            'statuses' => [
                QuestionBank::STATUS_ACTIVE => __('question_banks.status_active'),
                QuestionBank::STATUS_INACTIVE => __('question_banks.status_inactive'),
                QuestionBank::STATUS_UNDER_REVIEW => __('question_banks.status_under_review'),
                QuestionBank::STATUS_ARCHIVED => __('question_banks.status_archived'),
            ],
            'sources' => [
                QuestionBank::SOURCE_MANUAL    => __('question_banks.source_manual'),
                QuestionBank::SOURCE_AL_AWWAL  => __('question_banks.source_al_awwal'),
                QuestionBank::SOURCE_LIBRARY   => __('question_banks.source_library'),
                QuestionBank::SOURCE_IMPORT    => __('question_banks.source_import'),
                // Keep for display of legacy records only:
                QuestionBank::SOURCE_ANA_QUDURAT => __('question_banks.source_ana_qudurat'),
            ],
            'grades' => __('question_banks.grades'),
            'categories' => [
                QuestionBank::CATEGORY_SCHOOL => __('question_banks.category_school'),
                QuestionBank::CATEGORY_QUDURAT => __('question_banks.category_qudurat'),
                QuestionBank::CATEGORY_VERBAL => __('question_banks.category_verbal'),
                QuestionBank::CATEGORY_QUANTITATIVE => __('question_banks.category_quantitative'),
                QuestionBank::CATEGORY_SPEED_READING => __('question_banks.category_speed_reading'),
            ],
        ];
    }
}
