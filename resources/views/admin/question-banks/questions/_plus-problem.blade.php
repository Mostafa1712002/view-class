{{-- Inside the filter form, so the other filters keep the problem. --}}
@php
    $problemLabels = __('question_banks.awwal_plus_sync.labels');
    $problemName = implode(' - ', array_filter([
        $problemLabels['issue'][$plusProblem['issue']] ?? null,
        $problemLabels['status'][$plusProblem['status']] ?? null,
    ]));
@endphp
@foreach(array_filter($plusProblem) as $field => $value)
    <input type="hidden" name="plus_{{ $field }}" value="{{ $value }}">
@endforeach
<div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between py-2" role="status" style="gap:.5rem;">
    <span>@lang('question_banks.awwal_plus_sync.problem_filter') <strong>{{ $problemName }}</strong></span>
    <span class="d-flex flex-wrap" style="gap:.5rem;">
        <a class="btn btn-sm btn-outline-primary" href="{{ request()->fullUrlWithoutQuery(['plus_issue', 'plus_status', 'page']) }}">@lang('question_banks.awwal_plus_sync.clear_problem')</a>
        @if(auth()->user()?->isSuperAdmin())
            <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.question-banks.awwal-plus-sync', array_filter($plusProblem)) }}">@lang('question_banks.awwal_plus_sync.back_to_report')</a>
        @endif
    </span>
</div>
