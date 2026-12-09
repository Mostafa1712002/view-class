@extends('layouts.app')

@php
    $title = __($school ? 'schools.academic_years' : 'shell.nav_terms_weeks');
    $calendarRoutes = $school ? 'admin.schools.academic-years.' : 'admin.terms-weeks.';
    $calendarParams = $school ? [$school] : [];
@endphp

@section('title', $title)

@section('content')
<div class="content-header row">
    <div class="content-header-left col-12 mb-2">
        <h2 class="content-header-title float-{{ app()->getLocale() === 'ar' ? 'right' : 'left' }} mb-0">
            {{ $title }}@if($school) — {{ app()->getLocale() === 'en' ? ($school->name_en ?: $school->name_ar) : ($school->name_ar ?: $school->name) }}@endif
        </h2>
        <div class="breadcrumb-wrapper">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('common.home')</a></li>
                @if($school)<li class="breadcrumb-item"><a href="{{ route('admin.schools.index') }}">@lang('schools.title')</a></li>@endif
                <li class="breadcrumb-item active">{{ $title }}</li>
            </ol>
        </div>
    </div>
</div>

<div class="content-body">
    @include('components.alerts')

    @if($termSwitch !== null)
        <div class="card mb-3">
            <div class="card-body">
                <h5 class="mb-1">@lang('schools.switch_term.title')</h5>
                <p class="text-muted mb-2">
                    @lang('schools.switch_term.summary', [
                        'schools' => $termSwitch['schools'],
                        'years' => $termSwitch['years'],
                        'first' => $termSwitch['current'][1],
                        'second' => $termSwitch['current'][2],
                        'unspecified' => $termSwitch['current']['unspecified'],
                    ])
                    @if($termSwitch['current']['other'] > 0)
                        | @lang('schools.switch_term.other', ['count' => $termSwitch['current']['other']])
                    @endif
                    | @lang('schools.switch_term.missing', ['first' => $termSwitch['missing'][1], 'second' => $termSwitch['missing'][2]])
                </p>
                <form action="{{ route('admin.terms-weeks.switch-term') }}" method="POST"
                    class="d-flex flex-wrap align-items-center"
                    onsubmit="return confirm(this.elements.term.selectedOptions[0].dataset.confirm)">
                    @csrf
                    <select class="form-control w-auto mb-1 mr-1" name="term" aria-label="@lang('schools.current_term')" required>
                        @foreach($termSwitch['missing'] as $target => $missing)
                            @php
                                $termName = __("schools.switch_term.names.{$target}");
                                $confirmation = __('schools.switch_term.confirm', [
                                    'term' => $termName,
                                    'schools' => $termSwitch['schools'],
                                    'creation' => $missing > 0
                                        ? __('schools.switch_term.confirm_creation', ['term' => $termName, 'years' => $missing])
                                        : '',
                                ]);
                            @endphp
                            <option value="{{ $target }}" data-confirm="{{ $confirmation }}">{{ $termName }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-sm btn-primary mb-1">@lang('schools.switch_term.button')</button>
                </form>
            </div>
        </div>
    @endif

    {{-- Current year summary --}}
    @if($current)
        <div class="card mb-3 border-success">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-center">
                    <div>
                        <small class="text-muted">@lang('schools.current_year')</small>
                        <h5 class="mb-0">{{ $current->name }}</h5>
                        <small>{{ optional($current->start_date)->format('Y-m-d') }} → {{ optional($current->end_date)->format('Y-m-d') }}</small>
                    </div>
                    @if($school)
                    <a href="{{ route('admin.schools.academic-years.migrate', $school) }}" class="btn btn-warning">
                        <i class="la la-share"></i> @lang('schools.promote_to_new_year')
                    </a>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Add academic year --}}
    <div class="card mb-3">
        <div class="card-header"><h5 class="mb-0">@lang('schools.add_academic_year')</h5></div>
        <div class="card-body">
            <form action="{{ route($calendarRoutes.'store', $calendarParams) }}" method="POST" class="row align-items-end">
                @csrf
                <div class="col-md-3">
                    <label>@lang('schools.academic_year')</label>
                    <input type="text" class="form-control" name="name" value="{{ old('name') }}" required>
                </div>
                <div class="col-md-3">
                    <label>@lang('schools.year_start')</label>
                    <input type="date" class="form-control" name="start_date" value="{{ old('start_date') }}" required>
                </div>
                <div class="col-md-3">
                    <label>@lang('schools.year_end')</label>
                    <input type="date" class="form-control" name="end_date" value="{{ old('end_date') }}" required>
                </div>
                <div class="col-md-2">
                    <div class="form-check mt-4">
                        <input type="checkbox" class="form-check-input" id="is_current_new" name="is_current" value="1">
                        <label class="form-check-label" for="is_current_new">@lang('schools.set_as_current')</label>
                    </div>
                </div>
                <div class="col-md-1">
                    <button type="submit" class="btn btn-primary w-100"><i class="la la-plus"></i></button>
                </div>
            </form>
        </div>
    </div>

    @forelse($years as $year)
        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <strong>{{ $year->name }}</strong>
                    <small class="text-muted mx-2">{{ optional($year->start_date)->format('Y-m-d') }} → {{ optional($year->end_date)->format('Y-m-d') }}</small>
                    @if($year->is_current)
                        <span class="badge badge-success mx-2">@lang('schools.current')</span>
                    @endif
                </div>
                @if($school)
                <a href="{{ route('manage.academic-years.edit', $year) }}" class="btn btn-sm btn-outline-warning"><i class="la la-pen"></i></a>
                @else
                    <div>
                        @unless($year->is_current)
                            <form action="{{ route('admin.terms-weeks.set-current', $year) }}" method="POST" class="d-inline">
                                @csrf
                                @method('PUT')
                                <button class="btn btn-sm btn-outline-success">@lang('schools.set_current')</button>
                            </form>
                        @endunless
                        <form action="{{ route('admin.terms-weeks.destroy', $year) }}" method="POST" class="d-inline" onsubmit="return confirm(@json(__('common.confirm_delete')))">
                            @csrf
                            @method('DELETE')
                            <button class="btn btn-sm btn-outline-danger">@lang('common.delete')</button>
                        </form>
                    </div>
                @endif
            </div>
            <div class="card-body">
                <h6 class="text-muted mb-2">@lang('schools.terms')</h6>
                <div class="table-responsive mb-3">
                    <table class="table table-sm table-bordered align-middle">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>@lang('schools.term_name')</th>
                                <th>@lang('schools.year_start')</th>
                                <th>@lang('schools.year_end')</th>
                                <th>@lang('schools.weeks_count')</th>
                                <th>@lang('common.status')</th>
                                <th>@lang('common.actions')</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($year->terms as $term)
                                <tr>
                                    <td>{{ $loop->iteration }}</td>
                                    <td>{{ $term->name }}
                                        @if($term->is_current_by_date)<span class="badge badge-success">@lang('schools.current_term')</span>@endif
                                    </td>
                                    <td>{{ optional($term->start_date)->format('Y-m-d') ?? '-' }}</td>
                                    <td>{{ optional($term->end_date)->format('Y-m-d') ?? '-' }}</td>
                                    <td>{{ $term->weeks->count() }}</td>
                                    <td>
                                        @if($term->is_current)
                                            <span class="badge badge-success">@lang('schools.current')</span>
                                        @else
                                            <form action="{{ route($calendarRoutes.'terms.set-current', [...$calendarParams, $year, $term]) }}" method="POST" class="d-inline">
                                                @csrf
                                                @method('PUT')
                                                <button class="btn btn-sm btn-outline-success">@lang('schools.set_current')</button>
                                            </form>
                                        @endif
                                    </td>
                                    <td>
                                        <button type="button" class="btn btn-sm btn-outline-info" data-toggle="collapse" data-target="#weeks-{{ $term->id }}"><i class="la la-calendar-week"></i></button>
                                        @if(Route::has('admin.qb.weeks.index'))<a href="{{ route('admin.qb.weeks.index', ['term_id' => $term->id]) }}" class="btn btn-sm btn-outline-secondary">@lang('schools.weeks_bulk')</a>@endif
                                        <form action="{{ route($calendarRoutes.'terms.destroy', [...$calendarParams, $year, $term]) }}" method="POST" class="d-inline" onsubmit="return confirm(@json(__('common.confirm_delete')))">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-outline-danger"><i class="la la-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                                <tr class="collapse" id="weeks-{{ $term->id }}">
                                    <td colspan="7">
                                        <strong>@lang('schools.study_weeks')</strong>
                                        <table class="table table-sm mt-2 mb-2">
                                            <thead>
                                                <tr>
                                                    <th>#</th>
                                                    <th>@lang('schools.week_name')</th>
                                                    <th>@lang('schools.year_start')</th>
                                                    <th>@lang('schools.year_end')</th>
                                                    <th></th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($term->weeks as $week)
                                                    <tr>
                                                        <td>{{ $loop->iteration }}</td>
                                                        <td>{{ $week->name }}
                                                            @if($week->isCurrent())<span class="badge badge-success">@lang('schools.current_week')</span>@endif
                                                        </td>
                                                        <td>{{ optional($week->start_date)->format('Y-m-d') }}</td>
                                                        <td>{{ optional($week->end_date)->format('Y-m-d') }}</td>
                                                        <td>
                                                            <form action="{{ route($calendarRoutes.'terms.weeks.destroy', [...$calendarParams, $year, $term, $week]) }}" method="POST" class="d-inline" onsubmit="return confirm(@json(__('common.confirm_delete')))">
                                                                @csrf
                                                                @method('DELETE')
                                                                <button class="btn btn-sm btn-outline-danger"><i class="la la-trash"></i></button>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                        <form action="{{ route($calendarRoutes.'terms.weeks.store', [...$calendarParams, $year, $term]) }}" method="POST" class="row align-items-end">
                                            @csrf
                                            <div class="col-md-4">
                                                <input type="text" class="form-control form-control-sm" name="name" placeholder="@lang('schools.week_name')" required>
                                            </div>
                                            <div class="col-md-3">
                                                <input type="date" class="form-control form-control-sm" name="start_date" required>
                                            </div>
                                            <div class="col-md-3">
                                                <input type="date" class="form-control form-control-sm" name="end_date" required>
                                            </div>
                                            <div class="col-md-2">
                                                <button class="btn btn-sm btn-primary w-100"><i class="la la-plus"></i> @lang('schools.add_week')</button>
                                            </div>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-center text-muted">@lang('schools.no_terms_yet')</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <form action="{{ route($calendarRoutes.'terms.store', [...$calendarParams, $year]) }}" method="POST" class="row align-items-end">
                    @csrf
                    <div class="col-md-4">
                        <input type="text" class="form-control form-control-sm" name="name" placeholder="@lang('schools.term_name')" required>
                    </div>
                    <div class="col-md-3">
                        <input type="date" class="form-control form-control-sm" name="start_date">
                    </div>
                    <div class="col-md-3">
                        <input type="date" class="form-control form-control-sm" name="end_date">
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-sm btn-primary w-100"><i class="la la-plus"></i> @lang('schools.add_term')</button>
                    </div>
                </form>
            </div>
        </div>
    @empty
        <div class="card"><div class="card-body text-center text-muted">@lang('schools.no_years_yet')</div></div>
    @endforelse
</div>
@endsection
