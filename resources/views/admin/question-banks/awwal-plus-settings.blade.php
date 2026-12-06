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

    <div class="card mb-3">
        <div class="card-body">
            <h4 class="card-title">@lang('question_banks.awwal_plus_settings.schools')</h4>
            <p class="text-muted">@lang('question_banks.awwal_plus_settings.schools_hint')</p>
            <label for="awwal-school-search" class="form-label">@lang('question_banks.awwal_plus_settings.school_search')</label>
            <input type="search" class="form-control mb-2" id="awwal-school-search">
            <form method="POST" action="{{ route('admin.question-banks.awwal-plus-settings.schools') }}">
                @csrf
                @method('PUT')
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr>
                            <th>@lang('question_banks.col_school')</th>
                            <th>@lang('question_banks.awwal_plus_settings.company')</th>
                            <th>@lang('question_banks.awwal_plus_settings.allowed')</th>
                        </tr></thead>
                        <tbody id="awwal-school-rows">
                            @foreach($schools as $school)
                                <tr>
                                    <td>{{ $school->name_ar ?: $school->name }}</td>
                                    <td>{{ $school->educationalCompany?->name_ar ?? '—' }}</td>
                                    <td>
                                        <input type="checkbox" name="school_ids[]" value="{{ $school->id }}"
                                               aria-label="{{ $school->name_ar ?: $school->name }}"
                                               @checked($school->can_add_awwal_plus)>
                                    </td>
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
document.getElementById('awwal-school-search').addEventListener('input', function () {
    const term = this.value.trim().toLocaleLowerCase();
    document.querySelectorAll('#awwal-school-rows tr').forEach(function (row) {
        row.hidden = !row.textContent.toLocaleLowerCase().includes(term);
    });
});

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
