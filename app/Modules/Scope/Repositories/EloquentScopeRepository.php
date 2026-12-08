<?php

namespace App\Modules\Scope\Repositories;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\EducationalCompany;
use App\Models\School;
use App\Models\User;
use App\Modules\QuestionBankCore\Models\Compound;
use App\Modules\Scope\Repositories\Contracts\ScopeRepository;

final class EloquentScopeRepository implements ScopeRepository
{
    public function companiesFor(User $user): array
    {
        // Super admin sees all active companies; other roles see only their school's company.
        if ($user->isSuperAdmin()) {
            return EducationalCompany::query()
                ->where('status', 'active')
                ->orderBy('name_ar')
                ->get(['id', 'name_ar', 'name_en'])
                ->toArray();
        }

        // Companies of every school the admin is linked to (card #307).
        $companyIds = School::query()
            ->whereIn('id', $user->managedSchoolIds())
            ->pluck('educational_company_id')
            ->filter()
            ->unique()
            ->all();
        if (empty($companyIds)) {
            return [];
        }

        return EducationalCompany::query()
            ->whereIn('id', $companyIds)
            ->orderBy('name_ar')
            ->get(['id', 'name_ar', 'name_en'])
            ->toArray();
    }

    public function schoolsFor(User $user, int|string|null $companyId, ?int $compoundId = null): array
    {
        $query = School::query()->orderBy('sort_order')->orderBy('name_ar');

        if ($companyId === 'none') {
            $query->whereNull('educational_company_id');
        } elseif ($companyId && ! ($user->isComplexManager() && $compoundId === (int) $user->compound_id)) {
            $query->where('educational_company_id', $companyId);
        }

        if ($compoundId) {
            $query->whereHas('compounds', fn ($q) => $q->where('compounds.id', $compoundId));
        }

        if (! $user->isSuperAdmin()) {
            // Own school plus any schools the admin is linked to (card #307).
            $query->whereIn('id', $user->managedSchoolIds());
        }

        return $query->get(['id', 'name', 'name_ar', 'name_en', 'educational_company_id'])->toArray();
    }

    /**
     * Complex selector cascades from company only (educational-companies-complexes
     * card, header Option A): no real company chosen → no complexes to offer.
     */
    public function complexesFor(int|string|null $companyId, ?User $user = null): array
    {
        if (! $companyId || $companyId === 'none') {
            return [];
        }

        return Compound::query()
            ->where('educational_company_id', $companyId)
            ->when($user && ! $user->isSuperAdmin(), fn ($q) => $q->whereHas('schools', fn ($s) => $s->whereIn('schools.id', $user->managedSchoolIds())))
            ->orderBy('sort_order')
            ->orderBy('name_ar')
            ->get(['id', 'name_ar', 'name_en'])
            ->toArray();
    }

    public function lockedSchoolFor(User $user): ?School
    {
        $ids = $user->isSuperAdmin() ? [] : $user->managedSchoolIds();

        return count($ids) === 1 ? School::with('compounds:compounds.id,name_ar,name_en')->find($ids[0]) : null;
    }

    public function yearsFor(User $user, ?int $schoolId): array
    {
        $schoolId = $this->resolveScopedSchoolId($user, $schoolId);
        if (! $schoolId) {
            return [];
        }

        return AcademicYear::query()
            ->ownedBySchoolOrPlatform($schoolId)
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'name', 'is_current'])
            ->toArray();
    }

    public function termsFor(User $user, ?int $yearId): array
    {
        if (! $yearId) {
            return [];
        }

        // Term ownership rides on the year's school ownership: only return terms
        // for a year the user is allowed to see (any school the admin manages,
        // not just the primary one — a multi-school admin switches schools).
        $yearQuery = AcademicYear::whereKey($yearId);
        if (! $user->isSuperAdmin()) {
            $yearQuery->ownedBySchoolOrPlatform($user->managedSchoolIds());
        }
        if (! $yearQuery->exists()) {
            return [];
        }

        return AcademicTerm::query()
            ->where('academic_year_id', $yearId)
            ->orderBy('sort_order')
            ->get(['id', 'name', 'is_current', 'academic_year_id'])
            ->toArray();
    }

    public function companyExistsFor(User $user, int $companyId): bool
    {
        if ($user->isSuperAdmin()) {
            return EducationalCompany::whereKey($companyId)->exists();
        }

        return in_array($companyId, array_map('intval', array_column($this->companiesFor($user), 'id')), true);
    }

    public function schoolExistsFor(User $user, int $schoolId): bool
    {
        if ($user->isSuperAdmin()) {
            return School::whereKey($schoolId)->exists();
        }

        return in_array((int) $schoolId, $user->managedSchoolIds(), true);
    }

    public function complexExistsFor(User $user, int $complexId): bool
    {
        if ($user->isSuperAdmin()) {
            return Compound::whereKey($complexId)->exists();
        }

        $companyIds = School::query()
            ->whereIn('id', $user->managedSchoolIds())
            ->pluck('educational_company_id')
            ->filter()
            ->unique();

        return Compound::whereKey($complexId)->whereIn('educational_company_id', $companyIds)->exists();
    }

    public function yearExistsFor(User $user, int $yearId): bool
    {
        $query = AcademicYear::whereKey($yearId);
        if (! $user->isSuperAdmin()) {
            $query->ownedBySchoolOrPlatform($user->managedSchoolIds());
        }

        return $query->exists();
    }

    public function termExistsFor(User $user, int $termId): bool
    {
        $query = AcademicTerm::whereKey($termId);
        if (! $user->isSuperAdmin()) {
            $query->whereHas('academicYear', fn ($q) => $q->ownedBySchoolOrPlatform($user->managedSchoolIds()));
        }

        return $query->exists();
    }

    /**
     * The school a scope query should target: super-admin gets whatever was
     * requested; a school-admin gets the requested school when it's one they
     * manage (card #307 multi-school), otherwise their primary school.
     */
    private function resolveScopedSchoolId(User $user, ?int $requested): ?int
    {
        if ($user->isSuperAdmin()) {
            return $requested;
        }

        if ($requested && in_array((int) $requested, $user->managedSchoolIds(), true)) {
            return (int) $requested;
        }

        return $user->school_id;
    }
}
