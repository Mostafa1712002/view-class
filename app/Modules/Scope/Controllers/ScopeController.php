<?php

namespace App\Modules\Scope\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Scope\Actions\SetScopeAction;
use App\Modules\Scope\Repositories\Contracts\ScopeRepository;
use App\Support\ActiveSchool;
use App\Support\ApiResponse;
use App\Support\PlatformCalendar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ScopeController extends Controller
{
    public function options(Request $request, ScopeRepository $repo): JsonResponse
    {
        $user = $request->user();
        $companyId = $request->integer('company_id') ?: null;
        $schoolId = $request->integer('school_id') ?: null;
        $current = array_merge([
            'company_id' => optional($user->school)->educational_company_id,
            'academic_year_id' => null,
        ], (array) session('scope', []), ['school_id' => ActiveSchool::id()]);

        return ApiResponse::ok([
            'companies' => $repo->companiesFor($user),
            'schools' => $repo->schoolsFor($user, $companyId),
            'academic_years' => $repo->yearsFor($user, $schoolId),
            'current' => $current,
        ]);
    }

    public function set(Request $request, SetScopeAction $action): RedirectResponse
    {
        $fields = ['company_id', 'compound_id', 'school_id', 'academic_year_id'];
        if (PlatformCalendar::enabled()) {
            $fields[] = 'academic_term_id';
        }

        $action->execute($request->user(), $request->only($fields));

        return back();
    }
}
