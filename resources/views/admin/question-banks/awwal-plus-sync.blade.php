@extends('layouts.app')

@section('title', __('question_banks.awwal_plus_sync.title'))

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
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="thead-light">
                    <tr>
                        @foreach(['plus_id', 'fields.status', 'reason', 'fields.issue', 'copies', 'synced_at'] as $column)
                            <th scope="col">@lang('question_banks.awwal_plus_sync.'.$column)</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse($links as $link)
                        <tr>
                            <td>{{ $link->plus_id }}</td>
                            <td>{{ $labels['status'][$link->status] ?? $link->status }}</td>
                            <td>{{ $labels['reason'][$link->reason] ?? $link->reason ?? '—' }}</td>
                            <td>
                                @forelse($link->issues as $issue)
                                    <span class="badge badge-secondary">{{ $labels['issue'][$issue] ?? $issue }}</span>
                                @empty
                                    —
                                @endforelse
                            </td>
                            <td>
                                @forelse($link->copies as $copy)
                                    @if($copy->bank)
                                        <a class="d-block" href="{{ route('admin.question-banks.questions.index', $copy->bank) }}">{{ $copy->bank->display_name }}</a>
                                    @else
                                        <span class="d-block">#{{ $copy->id }}</span>
                                    @endif
                                @empty
                                    —
                                @endforelse
                            </td>
                            <td>{{ $link->synced_at ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted">@lang('question_banks.awwal_plus_sync.empty')</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer">{{ $links->links() }}</div>
    </div>
</div>
@endsection
