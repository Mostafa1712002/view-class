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
        <form action="{{ route('admin.subjects.ready.index') }}" method="GET" class="px-2 pb-2">
            <label for="ready-grade">@lang('sprint4.subjects.ready_grade_filter')</label>
            <select id="ready-grade" name="grade" class="form-control d-inline-block" style="max-width: 260px;" onchange="this.form.submit()">
                <option value="">@lang('sprint4.subjects.ready_all_grades')</option>
                @foreach($gradeOptions as $level => $label)
                    <option value="{{ $level }}" @selected($level === $grade)>{{ $label }}</option>
                @endforeach
            </select>
        </form>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th scope="col">@lang('sprint4.subjects.columns.name')</th>
                        <th scope="col">@lang('sprint4.subjects.ready_grades')</th>
                        @if($syncEnabled)
                            <th scope="col">@lang('sprint4.subjects.plus.title')</th>
                        @endif
                        <th scope="col">@lang('sprint4.subjects.columns.actions')</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($subjects as $subject)
                        <tr>
                            <td>
                                {{ $subject->name }}
                                @if($subject->name_en)
                                    <small class="d-block text-muted">{{ $subject->name_en }}</small>
                                @endif
                            </td>
                            <td>{{ collect($subject->grade_levels)->map(fn ($level) => \App\Modules\Promotion\Support\StandardGrades::label((int) $level) ?? $level)->implode('، ') }}</td>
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
                                <div class="dropdown position-static">
                                    <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-toggle="dropdown" data-bs-toggle="dropdown" aria-expanded="false" aria-label="{{ __('sprint4.subjects.columns.actions') }}">
                                        <x-svg-icon name="three-dots-vertical" :size="16" />
                                    </button>
                                    <div class="dropdown-menu dropdown-menu-right">
                                        <a class="dropdown-item" href="{{ route('admin.subjects.ready.edit', $subject->id) }}"><x-svg-icon name="pencil-square" :size="15" class="ic-gold" /> @lang('sprint4.subjects.edit')</a>
                                        <a class="dropdown-item" href="{{ route('admin.subjects.lesson-tree', $subject->id) }}"><x-svg-icon name="diagram-2-fill" :size="15" class="ic-info" /> @lang('sprint4.subjects.ready_lesson_tree')</a>
                                        <a class="dropdown-item" href="{{ route('admin.subjects.domains', $subject->id) }}"><x-svg-icon name="list-ul" :size="15" class="ic-navy" /> @lang('sprint4.subjects.standards')</a>
                                        <div class="dropdown-divider"></div>
                                        <form action="{{ route('admin.subjects.ready.destroy', $subject->id) }}" method="POST" onsubmit="return confirm('هل أنت متأكد؟')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="dropdown-item text-danger"><x-svg-icon name="trash3-fill" :size="15" class="ic-danger" /> @lang('sprint4.subjects.delete')</button>
                                        </form>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $syncEnabled ? 4 : 3 }}" class="text-center text-muted">@lang('sprint4.subjects.ready_empty')</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
