<?php

namespace App\Modules\QuestionBanks\Controllers;

use App\Http\Controllers\Controller;
use App\Models\EducationalCompany;
use App\Modules\QuestionBankCore\Models\Compound;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class AwwalPlusSettingsController extends Controller
{
    public function __construct(private QuestionBankRepository $banks) {}

    public function index(): View
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $staff = $this->banks->reviewerCandidates();

        return view('admin.question-banks.awwal-plus-settings', [
            'schools' => $this->banks->settingsSchools(),
            'companies' => EducationalCompany::orderBy('name_ar')->get(['id', 'name_ar', 'name_en']),
            'complexes' => Compound::orderBy('name_ar')->get(['id', 'name_ar', 'name_en']),
            'staff' => $staff,
            'jobTitles' => $staff->pluck('jobTitle')->filter()->unique('id')->sortBy('name_ar'),
        ]);
    }

    public function schools(Request $request): RedirectResponse
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $data = $request->validate([
            'school_ids' => ['sometimes', 'array', Rule::exists('schools', 'id')->withoutTrashed()],
            'school_ids.*' => ['integer'],
        ]);
        $this->banks->saveAllowedSchools($data['school_ids'] ?? []);

        return redirect()->route('admin.question-banks.awwal-plus-settings')
            ->with('success', __('question_banks.awwal_plus_settings.schools_saved'));
    }

    public function reviewers(Request $request): RedirectResponse
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $data = $request->validate([
            'reviewer_ids' => ['sometimes', 'array', Rule::in($this->banks->reviewerCandidates()->modelKeys())],
            'reviewer_ids.*' => ['integer'],
        ]);
        $this->banks->saveReviewers($data['reviewer_ids'] ?? []);

        return redirect()->route('admin.question-banks.awwal-plus-settings')
            ->with('success', __('question_banks.awwal_plus_settings.reviewers_saved'));
    }
}
