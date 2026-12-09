@extends('layouts.app')

@section('title', __('question_banks.awwal_plus_settings.title'))

@section('content')
<div class="content-header row">
    <div class="content-header-left col-12 mb-2">
        <h2 class="content-header-title mb-0">@lang('question_banks.awwal_plus_settings.title')</h2>
        <div class="breadcrumb-wrapper">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('common.home')</a></li>
                <li class="breadcrumb-item"><a href="{{ route('admin.question-banks.index') }}">@lang('question_banks.page_title')</a></li>
                <li class="breadcrumb-item active">@lang('question_banks.awwal_plus_settings.title')</li>
            </ol>
        </div>
    </div>
</div>

<div class="content-body">

    @if(config('awwal_plus.sync'))
        <a class="btn btn-outline-primary mb-3" href="{{ route('admin.question-banks.awwal-plus-sync') }}">@lang('question_banks.awwal_plus_sync.title')</a>
    @endif

    <div class="card mb-3">
        <div class="card-body">
            <h4 class="card-title">@lang('question_banks.awwal_plus_settings.schools')</h4>
            <p class="text-muted">@lang('question_banks.awwal_plus_settings.schools_hint')</p>
            <label for="awwal-school-search" class="form-label">@lang('question_banks.awwal_plus_settings.school_search')</label>
            <input type="search" class="form-control mb-2" id="awwal-school-search">
            <div class="d-flex flex-wrap gap-1 mb-2">
                <select id="awwal-school-company" class="form-control form-control-sm" style="max-width:200px" aria-label="@lang('question_banks.awwal_plus_settings.company')">
                    <option value="">@lang('schools.filter_all_companies')</option>
                    <option value="__none__">@lang('schools.filter_no_company')</option>
                    @foreach($companies as $company)
                        <option value="{{ $company->id }}">{{ $company->name_ar ?: $company->name_en }}</option>
                    @endforeach
                </select>
                <select id="awwal-school-complex" class="form-control form-control-sm" style="max-width:200px" aria-label="@lang('question_banks.awwal_plus_settings.complex')">
                    <option value="">@lang('schools.filter_all_complexes')</option>
                    @foreach($complexes as $complex)
                        <option value="{{ $complex->id }}">{{ $complex->name_ar ?: $complex->name_en }}</option>
                    @endforeach
                </select>
            </div>
            <form method="POST" action="{{ route('admin.question-banks.awwal-plus-settings.schools') }}">
                @csrf
                @method('PUT')
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr>
                            <th>@lang('question_banks.awwal_plus_settings.select')</th>
                            <th>@lang('question_banks.col_school')</th>
                            <th>@lang('question_banks.awwal_plus_settings.company')</th>
                            <th>@lang('question_banks.awwal_plus_settings.complex')</th>
                        </tr></thead>
                        <tbody id="awwal-school-rows">
                            @foreach($schools as $school)
                                <tr data-company="{{ $school->educational_company_id }}" data-compounds="{{ $school->compounds->implode('id', ',') }}">
                                    <td>
                                        <input type="checkbox" name="school_ids[]" value="{{ $school->id }}"
                                               aria-label="{{ $school->name_ar ?: $school->name }}"
                                               @checked($school->can_add_awwal_plus)>
                                    </td>
                                    <td>{{ $school->name_ar ?: $school->name }}</td>
                                    <td>{{ $school->educationalCompany?->name_ar ?: $school->educationalCompany?->name_en ?: '—' }}</td>
                                    <td>{{ $school->compounds->implode(fn ($compound) => $compound->name_ar ?: $compound->name_en, '، ') ?: '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <button type="submit" class="btn btn-primary mt-2">@lang('question_banks.awwal_plus_settings.save')</button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <h4 class="card-title"><label for="awwal-reviewers">@lang('question_banks.awwal_plus_settings.reviewers')</label></h4>
            <p class="text-muted" id="awwal-reviewers-hint">@lang('question_banks.awwal_plus_settings.reviewers_hint')</p>
            <form method="POST" action="{{ route('admin.question-banks.awwal-plus-settings.reviewers') }}">
                @csrf
                @method('PUT')
                <label for="awwal-job-title-filter" class="form-label">@lang('question_banks.awwal_plus_settings.job_title')</label>
                <select class="form-control mb-2" id="awwal-job-title-filter">
                    <option value="">@lang('question_banks.awwal_plus_settings.all_job_titles')</option>
                    <option value="teacher">@lang('question_banks.awwal_plus_settings.teacher')</option>
                    @foreach($jobTitles as $jobTitle)
                        <option value="{{ $jobTitle->id }}">{{ $jobTitle->name_ar }}</option>
                    @endforeach
                </select>
                <select class="form-control select2" id="awwal-reviewers" name="reviewer_ids[]" aria-describedby="awwal-reviewers-hint" multiple>
                    @foreach($staff as $member)
                        <option value="{{ $member->id }}" data-job-title="{{ $member->job_title_id }}" data-teacher="{{ $member->isTeacher() ? 1 : 0 }}" @selected($member->is_awwal_plus_reviewer)>
                            {{ $member->name ?: $member->username }} — {{ $member->school?->name_ar ?: ($member->school?->name ?? '—') }}
                            @if($member->jobTitle?->name_ar)
                                — {{ $member->jobTitle->name_ar }}
                            @elseif($member->isTeacher())
                                — @lang('question_banks.awwal_plus_settings.teacher')
                            @endif
                        </option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-primary mt-2">@lang('question_banks.awwal_plus_settings.save')</button>
            </form>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
const schoolSearch = document.getElementById('awwal-school-search');
const schoolCompany = document.getElementById('awwal-school-company');
const schoolComplex = document.getElementById('awwal-school-complex');

function filterSchools() {
    const term = schoolSearch.value.trim().toLocaleLowerCase();
    const company = schoolCompany.value;
    const complex = schoolComplex.value;

    document.querySelectorAll('#awwal-school-rows tr').forEach(function (row) {
        const matchesCompany = !company || (row.dataset.company || '__none__') === company;
        const matchesComplex = !complex || row.dataset.compounds.split(',').includes(complex);
        const matchesSearch = row.textContent.toLocaleLowerCase().includes(term);
        row.hidden = !(matchesCompany && matchesComplex && matchesSearch);
    });
}

schoolSearch.addEventListener('input', filterSchools);
schoolCompany.addEventListener('change', filterSchools);
schoolComplex.addEventListener('change', filterSchools);

jQuery(function ($) {
    const reviewers = $('#awwal-reviewers');
    const allOptions = reviewers.find('option').clone();

    $('#awwal-job-title-filter').on('change', function () {
        const jobTitle = this.value;
        const selected = new Set(reviewers.val());
        const options = allOptions.filter(function () {
            const match = jobTitle === 'teacher' ? this.dataset.teacher === '1' : this.dataset.jobTitle === jobTitle;
            return !jobTitle || match || selected.has(this.value);
        }).clone().each(function () {
            this.selected = selected.has(this.value);
        });

        reviewers.empty().append(options).trigger('change');
    });
});
</script>
@endpush
