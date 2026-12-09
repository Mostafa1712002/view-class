@extends('layouts.app')

@section('title', __('sprint4.subjects.ready_title'))
@section('body_class','theme-light')

@section('content')
<div class="content-header row">
    <div class="content-header-left col-md-12 col-12 mb-2">
        <h2 class="content-header-title mb-0">@lang('sprint4.subjects.ready_title')</h2>
        <div class="breadcrumb-wrapper">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('common.home')</a></li>
                <li class="breadcrumb-item"><a href="{{ route('admin.subjects.index') }}">@lang('sprint4.subjects.plural')</a></li>
                <li class="breadcrumb-item active">@lang('sprint4.subjects.ready_title')</li>
            </ol>
        </div>
    </div>
</div>

<div class="content-body">
    @if($syncEnabled && session('warning'))
        <div class="alert alert-warning" role="alert">{{ session('warning') }}</div>
    @endif

    <div class="card">
        <div class="card-header{{ $syncEnabled ? ' d-block' : '' }}">
            <a href="{{ route('admin.subjects.ready.create') }}" class="btn btn-primary">
                <x-svg-icon name="plus-lg" :size="16" /> @lang('sprint4.subjects.ready_create')
            </a>
            @if($syncEnabled)
                <form action="{{ route('admin.subjects.ready.sync') }}" method="POST" class="d-inline-block">
                    @csrf
                    <button type="submit" class="btn btn-outline-primary">@lang('sprint4.subjects.plus.sync_now')</button>
                </form>
                <small class="d-block mt-2 text-muted">
                    {{ __('sprint4.subjects.plus.last_sync', ['time' => $lastSync['time'] ?? __('sprint4.subjects.plus.never')]) }}
                </small>
            @endif
        </div>
        <div class="table-responsive">
            @php($gradeLabels = \App\Modules\Promotion\Support\StandardGrades::options())
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th scope="col">@lang('common.name')</th>
                        <th scope="col">@lang('sprint4.subjects.ready_name_en')</th>
                        <th scope="col">@lang('sprint4.subjects.columns.code')</th>
                        <th scope="col">@lang('sprint4.subjects.ready_grades')</th>
                        @if($syncEnabled)
                            <th scope="col">@lang('sprint4.subjects.plus.title')</th>
                        @endif
                        <th scope="col">@lang('sprint4.subjects.delete')</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($subjects as $subject)
                        <tr>
                            <td>{{ $subject->name }}</td>
                            <td>{{ $subject->name_en }}</td>
                            <td>{{ $subject->code }}</td>
                            <td>{{ collect($subject->grade_levels)->map(fn ($level) => $gradeLabels[$level] ?? $level)->implode('، ') }}</td>
                            @if($syncEnabled)
                                <td>
                                    @if($subject->sync_status === 'failed')
                                        <span class="badge bg-danger">@lang('sprint4.subjects.plus.failed')</span>
                                        <small class="d-block text-muted">{{ $subject->sync_error }}</small>
                                    @elseif($subject->external_platform === 'awwal_plus' && $subject->external_id !== null)
                                        <span class="badge bg-success">@lang('sprint4.subjects.plus.linked')</span>
                                    @else
                                        <span class="badge bg-secondary">@lang('sprint4.subjects.plus.unsent')</span>
                                    @endif
                                </td>
                            @endif
                            <td>
                                <form action="{{ route('admin.subjects.ready.destroy', $subject->id) }}" method="POST" onsubmit="return confirm('هل أنت متأكد؟')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-outline-danger btn-sm">@lang('sprint4.subjects.delete')</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $syncEnabled ? 6 : 5 }}" class="text-center text-muted">@lang('sprint4.subjects.ready_empty')</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
