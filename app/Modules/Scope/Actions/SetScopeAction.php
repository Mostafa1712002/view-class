<?php

namespace App\Modules\Scope\Actions;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Setting;
use App\Models\User;
use App\Modules\Scope\Repositories\Contracts\ScopeRepository;

final class SetScopeAction
{
    public function __construct(private ScopeRepository $repo) {}

    /**
     * @param array{company_id?:int|string|null,compound_id?:int|null,school_id?:int|string|null,academic_year_id?:int|null,academic_term_id?:int|null} $input
     * @return array{company_id:int|string|null,compound_id:int|null,school_id:int|null,academic_year_id:int|null,academic_term_id:int|null}
     */
    public function execute(User $user, array $input): array
    {
        $isCompanyManager = $user->isCompanyManager();
        $isComplexManager = $user->isComplexManager();
        // 'none' filters to companyless schools. Null leaves the company unfiltered.
        $companyRaw = $input['company_id'] ?? null;
        if ($isComplexManager) {
            $companyId = $user->compound?->educational_company_id;
        } elseif ($isCompanyManager) {
            $companyId = (int) $user->educational_company_id;
        } elseif ($companyRaw === 'none') {
            $companyId = 'none';
        } else {
            $companyId = $this->nullableInt($companyRaw);
            if ($companyId !== null && ! $this->repo->companyExistsFor($user, $companyId)) {
                $companyId = null;
            }
        }

        $compoundId = $this->nullableInt($input['compound_id'] ?? null);
        if ($isComplexManager) {
            $compoundId = (int) $user->compound_id;
        } elseif (! is_int($companyId) || ($compoundId !== null && ! $this->repo->complexExistsFor($user, $compoundId))) {
            $compoundId = null;
        }

        $schoolId = $this->nullableInt($input['school_id'] ?? null);
        $yearId = $this->nullableInt($input['academic_year_id'] ?? null);
        $termId = $this->nullableInt($input['academic_term_id'] ?? null);

        if ($yearId !== null && ! $this->repo->yearExistsFor($user, $yearId)) {
            $yearId = null;
        }
        if ($termId !== null && ! $this->repo->termExistsFor($user, $termId)) {
            $termId = null;
        }

        // ── Previous-period gate (students) ──────────────────────────────────
        // A student may only move OFF the current academic year/term when the
        // school setting `allow_previous_periods` is enabled. This is enforced
        // server-side so a hand-crafted POST cannot bypass a disabled UI control.
        if ($user->isStudent() && ! $this->previousPeriodsAllowed($user)) {
            $currentYearId = $this->currentYearId($user);
            $currentTermId = $this->currentTermId($currentYearId);

            // Force back to the current period regardless of what was submitted.
            $yearId = $currentYearId;
            $termId = $currentTermId;
        }

        // Keep term consistent with year: drop a term that doesn't belong to the
        // selected year.
        if ($termId !== null && $yearId !== null
            && ! AcademicTerm::whereKey($termId)->where('academic_year_id', $yearId)->exists()) {
            $termId = null;
        }

        // A non-super-admin tied to ONE school cannot change company/complex/school (server-side,
        // so a hand-crafted POST can't either): they always sit on their own school.
        if ($locked = $this->repo->lockedSchoolFor($user)) {
            $schoolId = $locked->id;
            if (! $isCompanyManager && ! $isComplexManager) {
                $companyId = $locked->educational_company_id ?: null;
            }
            if (! $isComplexManager && ! $locked->compounds->contains('id', $compoundId)) {
                $compoundId = null;
            }
        } else {
            if (! $isComplexManager && $compoundId !== null && ! in_array($compoundId, array_column($this->repo->complexesFor($companyId, $user), 'id'), true)) {
                $compoundId = null;
            }
            $schoolIds = array_column($this->repo->schoolsFor($user, $companyId, $compoundId), 'id');
            if (! in_array($schoolId, $schoolIds, true)) {
                $schoolId = $schoolIds[0] ?? null;
            }
        }

        $resolved = [
            'company_id' => $companyId,
            'compound_id' => $compoundId,
            'school_id' => $schoolId,
            'academic_year_id' => $yearId,
            'academic_term_id' => $termId,
        ];

        session()->put('scope', $resolved);

        return $resolved;
    }

    private function previousPeriodsAllowed(User $user): bool
    {
        return (bool) Setting::get('allow_previous_periods', false, $user->school_id);
    }

    private function currentYearId(User $user): ?int
    {
        return AcademicYear::where('school_id', $user->school_id)
            ->where('is_current', true)
            ->value('id');
    }

    private function currentTermId(?int $yearId): ?int
    {
        if (! $yearId) {
            return null;
        }

        return AcademicTerm::where('academic_year_id', $yearId)
            ->where('is_current', true)
            ->value('id');
    }

    private function nullableInt(mixed $v): ?int
    {
        if ($v === null || $v === '' || $v === 'all') return null;
        return (int) $v;
    }
}
