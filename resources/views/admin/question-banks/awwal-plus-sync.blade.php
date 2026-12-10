@extends('layouts.app')

@section('title', __('question_banks.awwal_plus_sync.title'))

@push('styles')
<style>
    /* Phones: one card per line, so the view button needs no sideways scrolling. */
    @media (max-width: 767.98px) {
        .plus-problems thead { display: none; }
        .plus-problems, .plus-problems tbody, .plus-problems tr { display: block; }
        .plus-problems tr { padding: .75rem 0; border-bottom: 1px solid #e2e8f0; }
        .plus-problems td { display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding: .25rem 1rem; border: 0; }
        .plus-problems td[data-label]::before { content: attr(data-label); color: #64748b; font-size: 13px; white-space: nowrap; }
        .plus-problems td > .cell { text-align: end; }
    }
</style>
@endpush

@section('content')
<div class="content-header row">
    <div class="content-header-left col-md-8 mb-2">
        <h2 class="content-header-title mb-0">@lang('question_banks.awwal_plus_sync.title')</h2>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="{{ route('admin.question-banks.index', ['tab' => 'owner']) }}">@lang('question_banks.page_title')</a></li>
            <li class="breadcrumb-item active">@lang('question_banks.awwal_plus_sync.title')</li>
        </ol>
    </div>
    <form class="col-md-4 text-end mb-2" method="POST" action="{{ route('admin.question-banks.awwal-plus-sync.run') }}">
        @csrf
        <a class="btn btn-outline-secondary" href="{{ route('admin.awwal-plus.sync-log') }}">@lang('awwal_plus_ops.open_log')</a>
        <button type="submit" class="btn btn-outline-primary">@lang('sprint4.subjects.plus.sync_now')</button>
    </form>
</div>

<div class="content-body">
    @if(session('warning'))
        <div class="alert alert-warning" role="alert">{{ session('warning') }}</div>
    @endif

    <p class="small text-muted mb-2">
        {{ __('sprint4.subjects.plus.last_sync', ['time' => $lastRun ? ($lastRunTime ?? '—') : __('sprint4.subjects.plus.never')]) }}
        @if(isset($lastRun['checked']))
            <span class="d-block">{{ __('sprint4.questions.plus.summary', $lastRun) }}</span>
        @elseif(isset($lastRun['imported']))
            <span class="d-block">
                @foreach(__('sprint4.questions.plus.counts') as $key => $label)
                    @if(isset($lastRun[$key]))
                        <span class="d-inline-block me-2">{{ $label }} ({{ is_array($lastRun[$key]) ? array_sum($lastRun[$key]) : $lastRun[$key] }})</span>
                    @endif
                @endforeach
            </span>
        @endif
        <span class="d-block">{{ __('question_banks.awwal_plus_sync.imported_at', ['time' => $importedAt ?? __('sprint4.subjects.plus.never')]) }}</span>
    </p>

    <div class="card mb-3">
        <div class="card-body row">
            @foreach($labels as $field => $options)
                <div class="col-md-4">
                    <h3 class="h6">@lang('question_banks.awwal_plus_sync.fields.'.$field)</h3>
                    <dl class="small">
                        @foreach($options as $key => $label)
                            <div class="d-flex justify-content-between">
                                <dt class="font-weight-normal">{{ $label }}</dt>
                                <dd class="mb-1">{{ $counts[$field][$key] ?? 0 }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            @endforeach
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="GET" action="{{ route('admin.question-banks.awwal-plus-sync') }}" class="row align-items-end">
                @foreach($labels as $field => $options)
                    <div class="col-md-3 mb-2">
                        <label for="plus-{{ $field }}" class="form-label">@lang('question_banks.awwal_plus_sync.fields.'.$field)</label>
                        <select id="plus-{{ $field }}" name="{{ $field }}" class="form-control">
                            <option value="">@lang('question_banks.filter_all')</option>
                            @foreach($options as $key => $label)
                                <option value="{{ $key }}" @selected(($filters[$field] ?? null) === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
                <div class="col-md-3 mb-2">
                    <button type="submit" class="btn btn-primary">@lang('question_banks.awwal_plus_review.filter')</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.question-banks.awwal-plus-sync') }}">@lang('question_banks.reset')</a>
                </div>
            </form>
        </div>
        <p class="small text-muted px-3 mb-2">@lang('question_banks.awwal_plus_sync.groups_note')</p>
        <div class="table-responsive">
            <table class="table table-hover mb-0 plus-problems">
                <thead class="thead-light">
                    <tr>
                        @foreach(['subject', 'grade', 'term', 'problem', 'questions', 'synced_at', 'view'] as $column)
                            <th scope="col">@lang('question_banks.awwal_plus_sync.'.$column)</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        @php
                            $bank = $row->bank ?? null;
                            $problem = $labels['issue'][$row->issue ?? ''] ?? implode(': ', array_filter([
                                $labels['status'][$row->status] ?? $row->status,
                                isset($row->reason) ? $labels['reason'][$row->reason] ?? $row->reason : null,
                            ]));
                        @endphp
                        <tr>
                            @if($bank)
                                <td data-label="@lang('question_banks.awwal_plus_sync.subject')"><span class="cell">{{ $bank->display_name }}</span></td>
                                <td data-label="@lang('question_banks.awwal_plus_sync.grade')"><span class="cell">{{ __('question_banks.grades')[$bank->grade_level] ?? __('question_banks.grade_any') }}</span></td>
                                <td data-label="@lang('question_banks.awwal_plus_sync.term')"><span class="cell">{{ $bank->termLabel() ?? __('question_banks.grade_any') }}</span></td>
                            @else
                                <td colspan="3" class="text-muted">@lang('question_banks.awwal_plus_sync.not_in_banks')</td>
                            @endif
                            <td data-label="@lang('question_banks.awwal_plus_sync.problem')"><span class="cell">{{ $problem }}</span></td>
                            <td data-label="@lang('question_banks.awwal_plus_sync.questions')">
                                <span class="cell"><strong>{{ $row->questions }}</strong>
                                @if($bank)
                                    <small class="text-muted text-nowrap">{{ __('question_banks.awwal_plus_sync.of_total', ['total' => $bank->questions_count]) }}</small>
                                @endif
                                </span>
                            </td>
                            <td class="text-nowrap" data-label="@lang('question_banks.awwal_plus_sync.synced_at')">{{ $row->synced_at ?? '—' }}</td>
                            <td>
                                @if($bank)
                                    <a class="btn btn-sm btn-outline-primary" aria-label="{{ __('question_banks.awwal_plus_sync.view') }}: {{ $bank->display_name }} - {{ $problem }}"
                                       href="{{ route('admin.question-banks.questions.index', ['bankId' => $bank->id, 'plus_issue' => $row->issue, 'plus_status' => $row->status]) }}">@lang('question_banks.awwal_plus_sync.view')</a>
                                @else
                                    <small class="text-muted">@lang('question_banks.awwal_plus_sync.nothing_to_view')</small>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted">@lang('question_banks.awwal_plus_sync.empty')</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer">{{ $rows->links() }}</div>
    </div>
</div>
@endsection
