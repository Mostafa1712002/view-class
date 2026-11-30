@extends('layouts.app')

@section('title', __('schools.grade_levels'))

@section('content')
<div class="content-header row">
    <div class="content-header-left col-12 mb-2">
        <h2 class="content-header-title float-{{ app()->getLocale() === 'ar' ? 'right' : 'left' }} mb-0">
            @lang('schools.grade_levels') — {{ app()->getLocale() === 'en' ? ($school->name_en ?: $school->name_ar) : ($school->name_ar ?: $school->name) }}
        </h2>
        <div class="breadcrumb-wrapper">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('common.home')</a></li>
                <li class="breadcrumb-item"><a href="{{ route('admin.schools.index') }}">@lang('schools.title')</a></li>
                <li class="breadcrumb-item active">@lang('schools.grade_levels')</li>
            </ol>
        </div>
    </div>
</div>

<div class="content-body">
    @if($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif
    @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif

    @php $unmapped = $sections->whereNull('grade_number'); @endphp
    @if($unmapped->count())
        <div class="alert alert-warning d-flex justify-content-between align-items-center">
            <span><i class="la la-exclamation-triangle"></i> @lang('schools.needs_standardization', ['count' => $unmapped->count()])</span>
            <a href="{{ route('admin.schools.standardization.index', $school) }}" class="btn btn-sm btn-warning">
                @lang('schools.standardize_now')
            </a>
        </div>
    @endif

    @if(count($offStage))
        <div class="alert alert-warning">
            <div class="mb-1"><i class="la la-exclamation-triangle"></i> @lang('schools.off_stage_grades')</div>
            <ul class="mb-0">
                @foreach($offStage as $row)
                    <li>{{ $row['name'] }} — @lang('schools.off_stage_counts', ['classes' => $row['classes'], 'students' => $row['students']])</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-bordered table-striped align-middle">
                    <thead>
                        <tr>
                            <th>@lang('schools.migrate_grade')</th>
                            <th>@lang('schools.view_classes')</th>
                            <th>@lang('common.actions')</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($sections as $section)
                            <tr>
                                <td>{{ $section->name }}</td>
                                <td>{{ $section->classes->count() }}</td>
                                <td>
                                    <a href="{{ route('admin.schools.grade-levels.classes', [$school, $section]) }}" class="btn btn-sm btn-outline-primary">
                                        <i class="la la-th-large"></i> @lang('schools.view_classes')
                                    </a>
                                    <a href="{{ route('manage.books.grades', ['school' => $school->id]) }}" class="btn btn-sm btn-outline-secondary">
                                        <i class="la la-book"></i> @lang('schools.books')
                                    </a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="text-center text-muted">@lang('schools.no_grades_yet')</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
