@extends('layouts.app')

@section('title', __('awwal_plus_ops.title'))

@section('content')
@php
    $statusLabels = __('question_banks.awwal_plus_sync.labels.status');
    $issueLabels = __('question_banks.awwal_plus_sync.labels.issue');
    $optionLabels = [
        'entity' => __('awwal_plus_ops.entities'),
        'status' => __('awwal_plus_ops.statuses'),
        'trigger' => __('awwal_plus_ops.triggers'),
    ];
    $entityRoutes = [
        'subjects' => 'admin.subjects.ready.index',
        'skills' => 'admin.qb.skills.index',
        'questions' => 'admin.question-banks.awwal-plus-sync',
    ];
@endphp

<div class="content-header row">
    <div class="content-header-left col-md-7 mb-2">
        <h2 class="content-header-title mb-0">@lang('awwal_plus_ops.title')</h2>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('dashboard.page_title')</a></li>
            <li class="breadcrumb-item active" aria-current="page">@lang('awwal_plus_ops.title')</li>
        </ol>
    </div>
    <form class="col-md-5 text-end mb-2" method="POST" action="{{ route('admin.awwal-plus.sync-log.run') }}">
        @csrf
        <a class="btn btn-outline-secondary" href="{{ route($entityRoutes['questions']) }}">@lang('question_banks.awwal_plus_sync.title')</a>
        <button type="submit" class="btn btn-outline-primary">@lang('sprint4.subjects.plus.sync_now')</button>
    </form>
</div>

<div class="content-body">
    @if(session('warning'))
        <div class="alert alert-warning" role="alert">{{ session('warning') }}</div>
    @endif

    <div class="card mb-3">
        <div class="card-header">
            <h3 class="card-title">@lang('awwal_plus_ops.health_title')</h3>
            <span class="small text-muted">{{ __('awwal_plus_ops.checked_at', ['time' => $health['checked_at']]) }}</span>
        </div>
        <div class="table-responsive">
            <table class="table mb-0" aria-label="{{ __('awwal_plus_ops.health_title') }}">
                <tbody>
                    @foreach($health['items'] as ['key' => $key, 'level' => $level, 'detail' => $detail])
                        <tr>
                            <th scope="row">@lang('awwal_plus_ops.health_items.'.$key)</th>
                            <td>
                                <span class="badge badge-{{ ['ok' => 'success', 'warning' => 'warning', 'error' => 'danger'][$level] }}">
                                    @lang('awwal_plus_ops.levels.'.$level)
                                </span>
                            </td>
                            <td>
                                @if($key === 'last_runs' && is_array($detail))
                                    <ul class="list-unstyled mb-0">
                                        @foreach($detail as $entity => $run)
                                            <li>{{ $optionLabels['entity'][$entity] }}: {{ $run['last_ok_at'] ?? __('sprint4.subjects.plus.never') }}</li>
                                        @endforeach
                                    </ul>
                                @elseif(is_array($detail))
                                    <span>@lang('awwal_plus_ops.health_details.'.($key === 'grants' ? 'grants_missing' : 'subject_usage_warning'))</span>
                                    <ul class="mb-0">
                                        @foreach($detail as $table)
                                            <li><bdi>{{ $table }}</bdi></li>
                                        @endforeach
                                    </ul>
                                @else
                                    {{ match (true) {
                                        $key === 'connection' && $level === 'error' => __('awwal_plus_ops.alerts.plus_unreachable'),
                                        $key === 'import' && $detail === 'Import marker missing for existing question links' => __('awwal_plus_ops.alerts.import_marker_lost'),
                                        $level === 'error' => __('awwal_plus_ops.health_details.check_error', ['error' => $detail]),
                                        $key === 'images_path' && $level === 'warning' => __('awwal_plus_ops.health_details.'.($detail === 'Questions path is unset or unreadable' ? 'images_path_unreadable' : 'images_path_unwritable')),
                                        default => __('awwal_plus_ops.health_details.'.$key.'_'.$level, ['path' => $detail]),
                                    } }}
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header">
            <h3 class="card-title">@lang('awwal_plus_ops.current_title')</h3>
        </div>
        <div class="table-responsive">
            <table class="table mb-0" aria-label="{{ __('awwal_plus_ops.current_title') }}">
                <thead class="thead-light">
                    <tr>
                        <th scope="col">{{ $fields['entity'] }}</th>
                        @foreach($blockedStatuses as $status)
                            <th scope="col">{{ $statusLabels[$status] }}</th>
                        @endforeach
                        <th scope="col">@lang('awwal_plus_ops.total')</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($currentCounts as $entity => $counts)
                        <tr>
                            <th scope="row"><a href="{{ route($entityRoutes[$entity]) }}">{{ $optionLabels['entity'][$entity] }}</a></th>
                            @foreach($blockedStatuses as $status)
                                <td>
                                    @if($entity === 'questions')
                                        <a href="{{ route($entityRoutes[$entity], ['status' => $status]) }}">{{ $counts[$status] ?? 0 }}</a>
                                        @if($status === 'failed')
                                            <small class="d-block">{{ __('awwal_plus_ops.failed_copies', ['count' => $failedQuestionCopies]) }}</small>
                                        @endif
                                    @elseif($entity === 'skills' && $status !== 'failed')
                                        <a href="{{ route($entityRoutes[$entity], ['plus_deletions' => 1]) }}">{{ $counts[$status] ?? 0 }}</a>
                                    @else
                                        {{ $counts[$status] ?? 0 }}
                                    @endif
                                </td>
                            @endforeach
                            <td>{{ array_sum($counts) + ($entity === 'questions' ? $failedQuestionCopies : 0) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header">
            <h3 class="card-title">@lang('awwal_plus_ops.issues_title')</h3>
        </div>
        <div class="card-body row">
            <div class="col-md-6">
                <h4 class="h6">{{ $optionLabels['entity']['skills'] }}</h4>
                @if($skillIssues)
                    <dl class="small mb-0">
                        @foreach($skillIssues as $issue => $count)
                            <div class="d-flex justify-content-between">
                                <dt class="font-weight-normal">@lang('awwal_plus_ops.skill_issues.'.$issue)</dt>
                                <dd class="mb-1">{{ $count }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @else
                    <p class="text-muted mb-0">—</p>
                @endif
            </div>
            <div class="col-md-6">
                <h4 class="h6">{{ $optionLabels['entity']['questions'] }}</h4>
                <dl class="small mb-0">
                    @foreach($questionIssues as $issue => $count)
                        <div class="d-flex justify-content-between {{ $issue === 'image_missing' ? 'alert alert-warning py-1 px-2 mb-1' : '' }}">
                            <dt class="font-weight-normal">
                                <a class="{{ $issue === 'image_missing' ? 'alert-link' : '' }}" href="{{ route($entityRoutes['questions'], ['issue' => $issue]) }}">
                                    {{ $issue === 'image_missing' ? __('awwal_plus_ops.image_missing') : ($issueLabels[$issue] ?? $issue) }}
                                </a>
                            </dt>
                            <dd class="mb-1">{{ $count }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h3 class="card-title">@lang('awwal_plus_ops.runs_title')</h3>
        </div>
        <div class="card-body">
            <form method="GET" action="{{ route('admin.awwal-plus.sync-log') }}" class="row align-items-end">
                @foreach($options as $field => $values)
                    <div class="col-md-4 col-lg-2 mb-2">
                        <label for="plus-{{ $field }}" class="form-label">{{ $fields[$field] }}</label>
                        <select id="plus-{{ $field }}" name="{{ $field }}" class="form-control">
                            <option value="">@lang('question_banks.filter_all')</option>
                            @foreach($values as $value)
                                <option value="{{ $value }}" @selected(($filters[$field] ?? null) === $value)>{{ $optionLabels[$field][$value] }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
                @foreach(['date_from', 'date_to'] as $field)
                    <div class="col-md-4 col-lg-2 mb-2">
                        <label for="plus-{{ $field }}" class="form-label">{{ $fields[$field] }}</label>
                        <input type="date" id="plus-{{ $field }}" name="{{ $field }}" value="{{ $filters[$field] ?? '' }}" class="form-control">
                    </div>
                @endforeach
                <div class="col-md-4 col-lg-2 mb-2">
                    <button type="submit" class="btn btn-primary">@lang('question_banks.awwal_plus_review.filter')</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.awwal-plus.sync-log') }}">@lang('question_banks.reset')</a>
                </div>
            </form>
        </div>
        <div class="table-responsive">
            <table class="table table-hover mb-0" aria-label="{{ __('awwal_plus_ops.runs_title') }}">
                <thead class="thead-light">
                    <tr>
                        @foreach(['time', 'entity', 'trigger', 'status', 'pulled', 'pushed', 'conflicts', 'seconds', 'error'] as $column)
                            <th scope="col">{{ $fields[$column] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse($runs as $run)
                        <tr>
                            <td><bdi>{{ $run->started_at->toDateTimeString() }}</bdi></td>
                            <td>{{ $optionLabels['entity'][$run->entity] }}</td>
                            <td>{{ $optionLabels['trigger'][$run->trigger] }}</td>
                            <td><span class="badge badge-{{ $run->status === 'ok' ? 'success' : 'danger' }}">{{ $optionLabels['status'][$run->status] }}</span></td>
                            <td>{{ $run->pulled }}</td>
                            <td>{{ $run->pushed }}</td>
                            <td>{{ $run->conflicts }}</td>
                            <td>{{ $run->seconds ?? '—' }}</td>
                            <td title="{{ $run->error }}">{{ $run->error ? \Illuminate\Support\Str::limit($run->error, 80) : '—' }}</td>
                        </tr>
                        @if($run->details || $run->counts !== null)
                            <tr>
                                <td colspan="9">
                                    <details>
                                        <summary>@lang('awwal_plus_ops.details')</summary>
                                        @foreach($run->details['conflicts'] ?? [] as $conflict)
                                            <div class="small mt-2">
                                                @if(isset($conflict['plus_id']))
                                                    <strong>@lang('question_banks.awwal_plus_sync.plus_id')</strong> {{ $conflict['plus_id'] }}
                                                @endif
                                                @if(isset($conflict['winner']))
                                                    <strong>@lang('awwal_plus_ops.winner')</strong> @lang('awwal_plus_ops.'.$conflict['winner'])
                                                @endif
                                                @if(!empty($conflict['losing_values']))
                                                    <div>@lang('awwal_plus_ops.losing_values')</div>
                                                    <dl class="row mb-0">
                                                        @foreach($conflict['losing_values'] as $field => $value)
                                                            <dt class="col-sm-3"><bdi>{{ $field }}</bdi></dt>
                                                            <dd class="col-sm-9 text-break"><bdi>{{ json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</bdi></dd>
                                                        @endforeach
                                                    </dl>
                                                @endif
                                            </div>
                                        @endforeach
                                        @if($run->counts !== null)
                                            <div class="small mt-2">@lang('awwal_plus_ops.counts')</div>
                                            <pre dir="ltr" class="mb-0">{{ json_encode($run->counts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                                        @endif
                                    </details>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="9" class="text-center text-muted">@lang('awwal_plus_ops.empty')</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer">{{ $runs->links() }}</div>
    </div>
</div>
@endsection
