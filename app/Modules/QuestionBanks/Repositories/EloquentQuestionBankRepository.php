<?php

namespace App\Modules\QuestionBanks\Repositories;

use App\Models\AcademicTerm;
use App\Models\BankQuestion;
use App\Models\QuestionBank;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Modules\Promotion\Support\StandardGrades;
use App\Modules\QuestionBankCore\Services\QbScopeService;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use App\Modules\QuestionBanks\Support\QuestionBankClassification;
use App\Support\FixedTermWeek;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class EloquentQuestionBankRepository implements QuestionBankRepository
{
    public function paginate(?int $schoolId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = $this->baseQuery($schoolId)
            ->with([
                'subjects:id,name,name_en',
                'school:id,name,name_en',
                'creator:id,name,username',
                'members:id',
            ])
            ->when(! FixedTermWeek::enabled(), fn (Builder $query) => $query->with([
                'term:id,name,academic_year_id',
                'term.academicYear:id,name',
            ]))
            ->withCount('questions');

        $this->applyCommonFilters($query, $filters);

        // Owner («منصة الأول») tier is separated out: the owner tab shows only
        // owner banks; every other tab excludes them.
        $query->where('is_owner_bank', ! empty($filters['is_owner_bank']));

        if (! empty($filters['visibility'])) {
            // «الأول بلس» banks are stored as public + is_owner_bank; filter on the flag.
            if ($filters['visibility'] === 'owner') {
                $query->where('is_owner_bank', true);
            } else {
                $query->where('visibility', $filters['visibility'])->where('is_owner_bank', false);
            }
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage)->withQueryString();
    }

    /**
     * Filters shared by the list and the tab counts (everything except the tab's own condition).
     */
    private function applyCommonFilters(Builder $query, array $filters): Builder
    {
        $search = $filters['q'] ?? null;
        if ($search !== null && $search !== '') {
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle) {
                $q->where('name_ar', 'like', $needle)->orWhere('name_en', 'like', $needle);
            });
        }

        foreach (['status', 'source'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        if (! empty($filters['school_id'])) {
            $query->where('school_id', (int) $filters['school_id']);
        }

        $termField = FixedTermWeek::enabled() ? 'term_number' : 'semester_id';
        if (! empty($filters[$termField])) {
            $query->where($termField, (int) $filters[$termField]);
        }

        if (! empty($filters['grade_level'])) {
            $query->where('grade_level', (int) $filters['grade_level']);
        }

        if (isset($filters['stage_grades'])) {
            $query->where(fn (Builder $banks) => $banks->where('is_owner_bank', false)
                ->orWhereNull('grade_level')->orWhereIn('grade_level', $filters['stage_grades']));
        }

        if (! empty($filters['subject_id'])) {
            $subjects = Subject::whereKey((int) $filters['subject_id'])->get(['id', 'name', 'template_subject_id']);
            $subjectIds = app(QbScopeService::class)->skillSubjectIds($subjects);
            $query->whereHas('subjects', fn (Builder $subjects) => $subjects->whereIn('subjects.id', $subjectIds));
        }

        if (! empty($filters['creator_id'])) {
            $query->where('created_by', (int) $filters['creator_id']);
        }

        return $query;
    }

    public function stats(?int $schoolId, array $filters = []): array
    {
        $po = QuestionBank::VISIBILITY_PUBLIC;
        $pr = QuestionBank::VISIBILITY_PRIVATE;
        $row = $this->applyCommonFilters($this->baseQuery($schoolId), $filters)
            ->selectRaw('sum(is_owner_bank = 0) as total')
            ->selectRaw('sum(is_owner_bank = 0 and visibility = ?) as public_count', [$po])
            ->selectRaw('sum(is_owner_bank = 0 and visibility = ?) as private_count', [$pr])
            ->selectRaw('sum(is_owner_bank = 1) as owner_count')
            ->selectRaw('sum(status = ?) as active_count', [QuestionBank::STATUS_ACTIVE])
            ->toBase()->first();

        // The under-review tab replaces the status filter, so its count ignores it too.
        $underReview = $this->applyCommonFilters($this->baseQuery($schoolId), array_merge($filters, ['status' => null]))
            ->where('is_owner_bank', false)->where('status', 'under_review')->count();

        return [
            'total' => (int) $row->total,
            'public' => (int) $row->public_count,
            'private' => (int) $row->private_count,
            'owner' => (int) $row->owner_count,
            'active' => (int) $row->active_count,
            'under_review' => $underReview,
        ];
    }

    public function findScoped(int $id, ?int $schoolId): ?QuestionBank
    {
        $query = QuestionBank::query()
            ->with(['subjects', 'members', 'sharedSchools:id,name,name_en', 'school:id,name,name_en', 'creator:id,name,username'])
            ->whereKey($id);

        return $query->visibleToSchool($schoolId, includeOwner: true, includeLibrary: true)->accessibleTo(auth()->user())->first();
    }

    public function create(array $payload, array $subjectIds, array $memberRoles, array $schoolIds = []): QuestionBank
    {
        return DB::transaction(function () use ($payload, $subjectIds, $memberRoles, $schoolIds) {
            $bank = QuestionBank::create($this->withoutNulls($payload));

            if (! empty($subjectIds)) {
                $bank->subjects()->sync($subjectIds);
            }

            if (! empty($memberRoles)) {
                $bank->members()->sync($this->normalizeMemberRoles($memberRoles));
            }

            $bank->sharedSchools()->sync($this->normalizeSchoolIds($bank, $schoolIds));

            return $bank->load(['subjects', 'members', 'sharedSchools']);
        });
    }

    public function update(QuestionBank $bank, array $payload, ?array $subjectIds, ?array $memberRoles, ?array $schoolIds = null): QuestionBank
    {
        return DB::transaction(function () use ($bank, $payload, $subjectIds, $memberRoles, $schoolIds) {
            $bank->fill($this->withoutNulls($payload));
            $bank->save();

            if ($subjectIds !== null) {
                $bank->subjects()->sync($subjectIds);
            }

            if ($memberRoles !== null) {
                $bank->members()->sync($this->normalizeMemberRoles($memberRoles));
            }

            if ($schoolIds !== null) {
                $bank->sharedSchools()->sync($this->normalizeSchoolIds($bank, $schoolIds));
            }

            return $bank->refresh()->load(['subjects', 'members', 'sharedSchools']);
        });
    }

    public function delete(QuestionBank $bank): void
    {
        $bank->delete();
    }

    public function library(): LengthAwarePaginator
    {
        return QuestionBank::query()
            ->with(['subjects:id,name,name_en'])
            ->withCount('questions')
            ->where('is_library', true)
            ->orderBy('name_ar')
            ->paginate(25)
            ->withQueryString();
    }

    public function clone(QuestionBank $template, ?int $schoolId, ?int $createdBy): QuestionBank
    {
        return DB::transaction(function () use ($template, $schoolId, $createdBy) {
            $copy = QuestionBank::create([
                'school_id' => $schoolId,
                'name_ar' => $template->name_ar,
                'name_en' => $template->name_en,
                'description' => $template->description,
                'is_library' => false,
                'visibility' => QuestionBank::VISIBILITY_PRIVATE,
                'status' => QuestionBank::STATUS_ACTIVE,
                'source' => QuestionBank::SOURCE_LIBRARY,
                'grade_level' => $template->grade_level,
                'category_type' => $template->category_type,
                'is_ana_qudurat_linkable' => $template->is_ana_qudurat_linkable ?? false,
                'created_by' => $createdBy,
            ]);

            $copy->subjects()->sync($template->subjects->pluck('id')->all());

            foreach ($template->questions as $q) {
                $copy->questions()->create([
                    'type' => $q->type,
                    'body_ar' => $q->body_ar,
                    'body_en' => $q->body_en,
                    'answer_data' => $q->answer_data,
                    'difficulty' => $q->difficulty,
                ]);
            }

            return $copy->load(['subjects', 'members']);
        });
    }

    public function approve(QuestionBank $bank): QuestionBank
    {
        $bank->status = QuestionBank::STATUS_ACTIVE;
        $bank->save();
        return $bank;
    }

    public function promote(QuestionBank $bank, array $schoolIds = []): QuestionBank
    {
        return DB::transaction(function () use ($bank, $schoolIds) {
            $bank->visibility = QuestionBank::VISIBILITY_PUBLIC;
            $bank->status = QuestionBank::STATUS_ACTIVE;
            $bank->save();

            // Set the sharing list; empty means platform-wide.
            $bank->sharedSchools()->sync($this->normalizeSchoolIds($bank, $schoolIds));

            return $bank->refresh()->load(['subjects', 'sharedSchools']);
        });
    }

    public function copyToSchool(QuestionBank $generalBank, int $targetSchoolId, int $createdBy): QuestionBank
    {
        return DB::transaction(function () use ($generalBank, $targetSchoolId, $createdBy) {
            $termField = FixedTermWeek::enabled() ? 'term_number' : 'semester_id';
            $copy = QuestionBank::create([
                'school_id'              => $targetSchoolId,
                'name_ar'                => $generalBank->name_ar . ' — نسخة',
                'name_en'                => $generalBank->name_en ? $generalBank->name_en . ' — copy' : null,
                'description'            => $generalBank->description,
                'is_library'             => false,
                'visibility'             => QuestionBank::VISIBILITY_PRIVATE,
                'status'                 => QuestionBank::STATUS_ACTIVE,
                'source'                 => QuestionBank::SOURCE_MANUAL,
                'grade_level'            => $generalBank->grade_level,
                $termField               => $generalBank->{$termField},
                'category_type'          => $generalBank->category_type,
                'is_ana_qudurat_linkable' => $generalBank->is_ana_qudurat_linkable ?? false,
                'created_by'             => $createdBy,
            ]);

            $copy->subjects()->sync($generalBank->subjects->pluck('id')->all());

            $classification = new QuestionBankClassification($copy, $copy->school_id);
            $subjectIds = app(QbScopeService::class)->skillSubjectIds($copy->subjects);
            $questions = $generalBank->questions()->where('status', BankQuestion::STATUS_APPROVED)->with('answers');
            foreach ($questions->lazyById(200) as $question) {
                $this->copyQuestionInto($question, $copy, $classification, $subjectIds, ['created_by' => $createdBy]);
            }

            return $copy;
        });
    }

    /**
     * IDs of active banks a school may draw questions from: own + company general/shared.
     */
    public function visibleBankIds(?int $schoolId): array
    {
        return $this->baseQuery($schoolId)
            ->where('status', QuestionBank::STATUS_ACTIVE)
            // Special-program banks (#368) are hidden from the legacy exam picker: the legacy copy is text-only.
            ->where(fn ($q) => $q->whereNull('category_type')->orWhere('category_type', '!=', QuestionBank::CATEGORY_SPECIAL_PROGRAM))
            ->pluck('id')
            ->all();
    }

    private function baseQuery(?int $schoolId): Builder
    {
        return QuestionBank::query()->where('is_library', false)->visibleToSchool($schoolId, includeOwner: true)->accessibleTo(auth()->user());
    }

    /**
     * Convert flat ['user_id' => 'role'] array into sync format.
     */
    private function normalizeMemberRoles(array $memberRoles): array
    {
        $sync = [];
        foreach ($memberRoles as $userId => $role) {
            if ($role === '' || $role === null) {
                continue;
            }
            $sync[(int) $userId] = ['role' => in_array($role, ['viewer', 'editor'], true) ? $role : 'viewer'];
        }
        return $sync;
    }

    /**
     * Shared-school targeting only makes sense for public (general) banks.
     * For a private bank we always clear the pivot so it stays school-scoped.
     */
    private function normalizeSchoolIds(QuestionBank $bank, array $schoolIds): array
    {
        if ($bank->visibility !== QuestionBank::VISIBILITY_PUBLIC) {
            return [];
        }

        return collect($schoolIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    public function reviewQuestions(array $filters): LengthAwarePaginator
    {
        $query = $this->reviewableQuestions()->with(['bank.school', 'bank.subjects', 'creator', 'subject'])
            ->when(! FixedTermWeek::enabled(), fn (Builder $query) => $query->with(['semester', 'bank.term']));

        if (! empty($filters['school_id'])) {
            $query->whereHas('bank', fn (Builder $bank) => $bank->where('school_id', $filters['school_id']));
        }

        if (! empty($filters['subject_id'])) {
            $subjectId = $filters['subject_id'];
            $name = Subject::whereKey($subjectId)->value('name');
            $subjectIds = $name === null ? [$subjectId] : Subject::pluck('name', 'id')
                ->filter(fn ($subjectName) => trim($subjectName) === trim($name))->keys()->all();
            $query->where(fn (Builder $questions) => $questions->whereIn('subject_id', $subjectIds)
                ->orWhereHas('bank.subjects', fn (Builder $subjects) => $subjects->whereKey($subjectIds)));
        }

        $grade = $filters['grade'] ?? null;
        $stage = $grade && ! empty($filters['school_id'])
            ? School::whereKey($filters['school_id'])->value('stage')
            : null;

        if ($grade && ($stage === null || $stage === StandardGrades::level((int) $grade))) {
            $query->where(function (Builder $questions) use ($grade) {
                $questions->whereHas('bank', fn (Builder $bank) => $bank->where('grade_level', $grade));
                if (Schema::hasColumn('grades', 'number')) {
                    $questions->orWhereIn('grade_id', DB::table('grades')->select('id')->where('number', $grade));
                } else {
                    $questions->orWhere('grade_id', $grade);
                }
            });
        }

        if (isset($filters['term']) && $filters['term'] !== '') {
            $termField = FixedTermWeek::enabled() ? 'term_number' : 'semester_id';
            $termValues = FixedTermWeek::enabled()
                ? [(int) $filters['term']]
                : AcademicTerm::pluck('name', 'id')->filter(fn ($name) => trim($name) === $filters['term'])->keys();

            $query->where(fn (Builder $questions) => $questions->whereIn($termField, $termValues)
                ->orWhere(fn (Builder $questions) => $questions->whereNull($termField)
                    ->whereHas('bank', fn (Builder $bank) => $bank->whereIn($termField, $termValues))));
        }

        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['visibility'])) {
            $query->whereHas('bank', fn (Builder $bank) => $bank->where('visibility', $filters['visibility']));
        }

        if (isset($filters['q']) && $filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(fn (Builder $questions) => $questions->where('body_ar', 'like', $term)
                ->orWhere('body_en', 'like', $term)
                ->orWhere('question_code', 'like', $term));
        }

        if (($filters['copied'] ?? null) === 'not_copied') {
            $query->whereNotIn('id', $this->ownerCopies()->select('copied_from_question_id'));
        }

        return $query->latest('id')->paginate(25)->withQueryString();
    }

    public function findReviewQuestion(int $questionId): ?BankQuestion
    {
        return $this->reviewableQuestions()->with(['bank', 'lesson', 'passage'])->find($questionId);
    }

    private function reviewableQuestions(): Builder
    {
        return BankQuestion::query()->whereHas('bank', fn (Builder $bank) => $bank
            ->where('is_owner_bank', false)
            ->where('is_library', false)
            ->whereIn('visibility', [QuestionBank::VISIBILITY_PRIVATE, QuestionBank::VISIBILITY_PUBLIC]));
    }

    public function copiedReviewQuestionIds(array $questionIds): array
    {
        return $this->ownerCopies()->whereIn('copied_from_question_id', $questionIds)
            ->distinct()->pluck('copied_from_question_id')->all();
    }

    private function ownerCopies(): Builder
    {
        return BankQuestion::query()->whereNotNull('copied_from_question_id')
            ->whereHas('bank', fn (Builder $bank) => $bank->where('is_owner_bank', true));
    }

    public function reviewDestinations(): Collection
    {
        return $this->reviewDestinationQuery()->orderBy('name_ar')->get();
    }

    public function findReviewDestination(int $bankId): ?QuestionBank
    {
        return $this->reviewDestinationQuery()->find($bankId);
    }

    public function reviewDestinationIdsFor(BankQuestion $question): array
    {
        return $this->reviewDestinationQuery()->matchingClassification(
            collect([$question->effectiveSubject()])->filter(),
            $question->effectiveGrade(),
            FixedTermWeek::enabled() ? $question->effectiveTermNumber() : $question->effectiveTermName(),
        )->pluck('id')->all();
    }

    public function copyDestinations(QuestionBank $source): Builder
    {
        return QuestionBank::query()
            ->where('is_library', false)
            ->whereKeyNot($source->id)
            ->where(fn (Builder $banks) => $banks->where('is_owner_bank', true)
                ->orWhere('visibility', QuestionBank::VISIBILITY_PUBLIC))
            ->matchingClassification(
                $source->subjects,
                $source->grade_level,
                FixedTermWeek::enabled() ? $source->term_number : $source->term?->name,
            );
    }

    private function reviewDestinationQuery(): Builder
    {
        return QuestionBank::query()->where('is_owner_bank', true)->where('is_library', false)
            ->when(config('awwal_plus.sync'), fn (Builder $bank) => $bank
                ->where('external_platform', QuestionBank::SOURCE_AWWAL_PLUS)->whereNotNull('external_id'))
            ->where(fn (Builder $bank) => $bank->whereNull('category_type')
                ->orWhere('category_type', '!=', QuestionBank::CATEGORY_SPECIAL_PROGRAM));
    }

    public function awwalPlusQuestionCounts(): array
    {
        $counts = ['status' => [], 'reason' => [], 'issue' => []];
        $groups = DB::table('awwal_plus_questions')->groupBy('status', 'reason', 'issues')
            ->selectRaw('status, reason, issues, COUNT(*) as questions')->get();
        foreach ($groups as $group) {
            $counts['status'][$group->status] = ($counts['status'][$group->status] ?? 0) + $group->questions;
            if ($group->status === 'excluded' && $group->reason !== null) {
                $counts['reason'][$group->reason] = ($counts['reason'][$group->reason] ?? 0) + $group->questions;
            }
            foreach ($this->decodeIssues($group->issues) as $issue) {
                $counts['issue'][$issue] = ($counts['issue'][$issue] ?? 0) + $group->questions;
            }
        }

        return $counts;
    }

    /** The one definition behind the report's row counts and the bank page's filtered list. */
    public function awwalPlusProblemQuestions(?string $issue, ?string $status): Builder
    {
        $status ??= 'linked';

        return BankQuestion::query()->whereHas('bank')
            ->join('awwal_plus_questions as plus_links', fn ($join) => $join
                ->on('plus_links.plus_id', '=', DB::raw('CAST(bank_questions.external_id AS UNSIGNED)'))
                ->where('bank_questions.external_platform', QuestionBank::SOURCE_AWWAL_PLUS))
            ->where('plus_links.status', $status)
            // A linked question's archived copies are not the ones to correct.
            ->when($status === 'linked', fn (Builder $copies) => $copies->where(fn (Builder $copy) => $copy
                ->whereNull('bank_questions.sync_status')
                ->orWhereNotIn('bank_questions.sync_status', ['moved', 'deleted_here', 'deleted_in_plus'])))
            ->when($issue, fn (Builder $copies) => $copies->whereJsonContains('plus_links.issues', $issue));
    }

    /** One row per bank and problem, then the questions that have no copy in any bank. */
    public function paginateAwwalPlusProblems(array $filters): LengthAwarePaginator
    {
        $issue = $filters['issue'] ?? null;
        $reason = $filters['reason'] ?? null;
        $status = $filters['status'] ?? null;
        $excluded = in_array($status, [null, 'excluded'], true);

        $rows = [];
        if ($reason === null && $status !== 'excluded') {
            $linked = in_array($status, [null, 'linked'], true);
            $groups = $this->awwalPlusProblemQuestions($issue, $status)
                ->when($linked, fn (Builder $copies) => $copies->whereNotNull('plus_links.issues'))
                ->groupBy('bank_questions.question_bank_id', 'plus_links.issues')
                ->toBase()->selectRaw('bank_questions.question_bank_id as bank_id, plus_links.issues, COUNT(*) as questions, MAX(plus_links.synced_at) as synced_at')
                ->get();
            foreach ($groups as $group) {
                $problems = match (true) {
                    $issue !== null => [$issue],
                    $linked => $this->decodeIssues($group->issues),
                    default => [null],
                };
                foreach ($problems as $problem) {
                    $row = $rows[$group->bank_id.$problem] ??= (object) [
                        'bank_id' => $group->bank_id, 'issue' => $problem, 'status' => $linked ? null : $status,
                        'questions' => 0, 'synced_at' => null,
                    ];
                    $row->questions += $group->questions;
                    $row->synced_at = max($row->synced_at, $group->synced_at);
                }
            }
        }
        $banks = QuestionBank::with('term:id,name')->findMany(array_column($rows, 'bank_id'))->keyBy('id');
        $rows = collect($rows)->each(fn ($row) => $row->bank = $banks[$row->bank_id])->sortBy([
            fn ($a, $b) => $a->bank->display_name <=> $b->bank->display_name,
            fn ($a, $b) => ($a->bank->grade_level ?? 99) <=> ($b->bank->grade_level ?? 99),
            fn ($a, $b) => [$a->bank->term_number, $a->bank_id] <=> [$b->bank->term_number, $b->bank_id],
            fn ($a, $b) => $b->questions <=> $a->questions,
        ])->values();

        if ($status !== 'linked') {
            $missing = DB::table('awwal_plus_questions')->where('status', $status ?? 'excluded')
                ->when($reason, fn ($links) => $excluded ? $links->where('reason', $reason) : $links->whereRaw('1 = 0'))
                ->when($issue, fn ($links) => $links->whereJsonContains('issues', $issue))
                ->when(! $excluded, fn ($links) => $links->whereNotIn('plus_id', $this->awwalPlusProblemQuestions($issue, $status)->select('plus_links.plus_id')))
                ->when($excluded, fn ($links) => $links->addSelect('reason')->groupBy('reason'))
                ->groupBy('status')->orderByDesc('questions')
                ->addSelect('status')->selectRaw('COUNT(*) as questions, MAX(synced_at) as synced_at')->get();
            $rows = $rows->concat($missing);
        }

        $page = Paginator::resolveCurrentPage();
        $shown = $rows->forPage($page, 50)->values();
        $banks->only($shown->pluck('bank_id')->filter()->all())->loadCount('questions');

        return (new Paginator($shown, $rows->count(), 50, $page, ['path' => Paginator::resolveCurrentPath()]))->withQueryString();
    }

    private function decodeIssues(?string $issues): array
    {
        return array_unique(json_decode($issues ?? '[]', true) ?? []);
    }

    public function settingsSchools(): Collection
    {
        return School::with(['educationalCompany', 'compounds'])->orderBy('name')->get();
    }

    public function reviewSchools(): Collection
    {
        $bankIds = $this->reviewableQuestions()->select('question_bank_id');

        return School::whereIn('id', QuestionBank::whereIn('id', $bankIds)->select('school_id'))
            ->orderBy('name')->get(['id', 'name', 'stage']);
    }

    public function reviewTerms(): Collection
    {
        if (FixedTermWeek::enabled()) {
            return collect(FixedTermWeek::terms());
        }

        $questionTerms = $this->reviewableQuestions()->select('semester_id');
        $fallbackBanks = $this->reviewableQuestions()->whereNull('semester_id')->select('question_bank_id');
        $bankTerms = QuestionBank::whereIn('id', $fallbackBanks)->select('semester_id');

        return AcademicTerm::whereIn('id', $questionTerms)->orWhereIn('id', $bankTerms)
            ->pluck('name')->map(fn ($name) => trim($name))
            ->filter(fn ($name) => $name !== '')->uniqueStrict()->sort()->values();
    }

    public function reviewSubjects(): Collection
    {
        $bankSubjects = DB::table('question_bank_subjects')->select('subject_id')
            ->whereIn('question_bank_id', $this->reviewableQuestions()->select('question_bank_id'));

        $reviewNames = Subject::where(fn (Builder $subjects) => $subjects
            ->whereIn('id', $this->reviewableQuestions()->select('subject_id'))
            ->orWhereIn('id', $bankSubjects))
            ->pluck('name')->map(fn ($name) => trim($name))->flip();

        return Subject::orderBy('id')->get(['id', 'name', 'school_id'])
            ->groupBy(fn (Subject $subject) => trim($subject->name))
            ->intersectByKeys($reviewNames)
            ->map(function (Collection $subjects) {
                $schoolIds = $subjects->pluck('school_id');
                $subject = $subjects->first();
                $subject->name = trim($subject->name);
                $subject->school_ids = $schoolIds->containsStrict(null) ? '' : $schoolIds->unique()->implode(',');

                return $subject;
            })
            ->sortBy('name')->values();
    }

    public function reviewerCandidates(): Collection
    {
        return User::with(['school', 'jobTitle', 'roles'])->whereHas('roles', fn (Builder $roles) => $roles
            ->whereIn('slug', ['super-admin', 'school-admin', 'teacher']))->orderBy('name')->get();
    }

    public function saveAllowedSchools(array $ids): void
    {
        School::withTrashed()->toBase()->update([
            'can_add_awwal_plus' => $this->selectedFlag('schools.id', $ids),
        ]);
    }

    public function saveReviewers(array $ids): void
    {
        User::withTrashed()->toBase()->update([
            'is_awwal_plus_reviewer' => $this->selectedFlag('users.id', $ids),
        ]);
    }

    private function selectedFlag(string $column, array $ids): \Illuminate\Contracts\Database\Query\Expression
    {
        $ids = implode(',', array_map('intval', $ids));

        return DB::raw($ids === '' ? '0' : "case when {$column} in ({$ids}) then 1 else 0 end");
    }

    public function copyQuestions(array $questionIds, QuestionBank $dest, int $userId, ?int $srcBankId = null): array
    {
        return DB::transaction(function () use ($srcBankId, $questionIds, $dest, $userId) {
            // Serialize copies targeting the same bank, including concurrent submissions.
            $destinations = $srcBankId === null ? $this->reviewDestinationQuery() : QuestionBank::query();
            $destination = $destinations->whereKey($dest->id)->lockForUpdate()->first();
            abort_if(! $destination, 422, __('question_banks.awwal_plus_review.invalid_destination'));
            $query = $srcBankId === null
                ? $this->reviewableQuestions()
                : BankQuestion::where('question_bank_id', $srcBankId);
            $questions = $query->with('answers')->whereKey($questionIds)->get();
            $alreadyCopied = $destination->questions()
                ->whereIn('copied_from_question_id', $questionIds)->pluck('copied_from_question_id')->flip();

            $result = ['copied' => 0, 'duplicates' => 0, 'passages' => 0];
            $classification = new QuestionBankClassification($destination, $destination->school_id);
            $subjectIds = app(QbScopeService::class)->skillSubjectIds($destination->subjects);

            foreach ($questions as $question) {
                if (isset($alreadyCopied[$question->id])) {
                    $result['duplicates']++;
                    continue;
                }

                if ($question->passage_id !== null) {
                    $result['passages']++;
                    continue;
                }

                $this->copyQuestionInto($question, $destination, $classification, $subjectIds, [
                    'source' => 'promoted',
                    'created_by' => $userId,
                ]);
                $result['copied']++;
            }

            return $result;
        });
    }

    private function copyQuestionInto(
        BankQuestion $question,
        QuestionBank $destination,
        QuestionBankClassification $classification,
        Collection $subjectIds,
        array $overrides,
    ): BankQuestion {
        $fixed = FixedTermWeek::enabled();
        $weekField = QuestionBankClassification::weekField();
        $week = $question->{$weekField};
        $week = $week !== null && $classification->weeks()->contains('id', $week) ? $week : null;

        $copy = $question->replicateWithoutExternalLink($fixed ? ['source'] : ['source', 'term_number', 'week_number']);
        $copy->fill($overrides + array_fill_keys([
            'passage_id', 'lesson_id', 'unit_id', 'standard_id', 'domain_id', 'class_id',
            'import_batch_id', 'imported_by', 'reviewed_by', 'reviewed_at', 'rejected_reason', 'archived_at',
        ], null) + [
            'question_bank_id' => $destination->id,
            'copied_from_question_id' => $question->id,
            'status' => BankQuestion::STATUS_APPROVED,
            'week_id' => null,
            'semester_id' => ! $fixed && $week !== null ? $question->semester_id : null,
            'skill_id' => $question->skill_id !== null && $classification->skillsForWeek($week)->contains('id', $question->skill_id)
                ? $question->skill_id : null,
            'subject_id' => $subjectIds->contains($question->subject_id) ? $question->subject_id : null,
        ]);
        $copy->{$weekField} = $week;
        // A keyed «الأول بلس» bank owns its term: another term would be pushed to Plus and moved out on the next pull.
        if ($fixed && $destination->isKeyedToAwwalPlus()) {
            $copy->term_number = $destination->term_number;
        }
        if ($copy->question_code !== null && $destination->questions()->where('question_code', $copy->question_code)->exists()) {
            $copy->question_code = null;
        }

        $directory = 'bank-questions/'.$destination->id;
        $copy->attachment_path = $this->copyPublicMedia($copy->attachment_path, $directory);
        $copy->save();

        foreach ($question->answers as $answer) {
            $row = $answer->replicate();
            $row->question_id = $copy->id;
            foreach (['answer_image', 'column_a_image', 'column_b_image'] as $column) {
                $row->{$column} = $this->copyPublicMedia($row->{$column}, $directory.'/answers');
            }
            $row->save();
        }

        return $copy;
    }

    private function copyPublicMedia(?string $value, string $directory): ?string
    {
        if (! $value) {
            return $value;
        }

        $urlPath = parse_url($value, PHP_URL_PATH);
        if (! is_string($urlPath)) {
            return $value;
        }

        $path = Str::chopStart(ltrim(rawurldecode($urlPath), '/'), 'storage/');
        $disk = Storage::disk('public');
        if (in_array('..', explode('/', $path), true) || preg_match('/\p{C}/u', $path) || ! $disk->fileExists($path)) {
            return $value;
        }

        $newPath = $directory.'/'.Str::random(8).'-'.basename($path);
        if (! $disk->copy($path, $newPath)) {
            throw new RuntimeException('Unable to copy bank question media.');
        }

        return $newPath;
    }

    private function withoutNulls(array $payload): array
    {
        return array_filter($payload, static fn ($v) => $v !== null && $v !== '');
    }
}
