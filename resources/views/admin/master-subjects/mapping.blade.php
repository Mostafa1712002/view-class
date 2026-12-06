@extends('layouts.app')

@section('title', __('master_subjects.mapping'))

@section('content')
<div class="content-header row">
    <div class="content-header-left col-12 mb-2">
        <h2 class="content-header-title mb-0">@lang('master_subjects.mapping')</h2>
    </div>
</div>

<div class="content-body">
    <div class="card mb-3">
        <div class="card-body">
            <div class="row mb-2">
                <div class="col-sm-6 col-lg-3">@lang('master_subjects.total') <strong>{{ $total }}</strong></div>
                <div class="col-sm-6 col-lg-3">@lang('master_subjects.mapped') <strong>{{ $mapped }}</strong></div>
                <div class="col-sm-6 col-lg-3">@lang('master_subjects.unmapped') <strong>{{ $total - $mapped }}</strong></div>
                <div class="col-sm-6 col-lg-3">@lang('master_subjects.suggested_count') <strong>{{ $suggestions->count() }}</strong></div>
            </div>
            <form method="GET" action="{{ route('admin.master-subjects.mapping') }}" class="row align-items-end">
                <div class="col-md-4 mb-2">
                    <label for="mapping-school" class="form-label">@lang('master_subjects.school')</label>
                    <select id="mapping-school" name="school_id" class="form-control">
                        <option value="">@lang('master_subjects.all_schools')</option>
                        @foreach($schools as $school)
                            <option value="{{ $school->id }}" @selected(($filters['school_id'] ?? null) == $school->id)>{{ $school->name_ar ?: $school->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4 mb-2">
                    <label for="mapping-search" class="form-label">@lang('master_subjects.search')</label>
                    <input id="mapping-search" name="q" type="search" class="form-control" value="{{ $filters['q'] ?? '' }}" maxlength="255">
                </div>
                <div class="col-md-4 mb-2">
                    <label class="me-2"><input type="checkbox" name="unmapped" value="1" @checked($filters['unmapped'] ?? false)> @lang('master_subjects.unmapped_only')</label>
                    <button type="submit" class="btn btn-primary">@lang('master_subjects.filter')</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            @if($subjects->count() && $masters->isNotEmpty())
                <form id="bulk-subject-mapping" method="POST" action="{{ route('admin.master-subjects.save-mapping') }}" class="row align-items-end mb-2">
                    @csrf
                    @method('PUT')
                    <div class="col-sm-6 mb-2">
                        <label for="bulk-master" class="form-label">@lang('master_subjects.bulk_subject')</label>
                        <select id="bulk-master" name="bulk_master_id" class="form-control" required>
                            <option value="">@lang('master_subjects.subject')</option>
                            @foreach($masters as $master)
                                <option value="{{ $master->id }}" @selected(old('bulk_master_id') == $master->id)>{{ $master->name_ar }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-6 mb-2">
                        <button type="submit" class="btn btn-outline-primary">@lang('master_subjects.bulk')</button>
                    </div>
                </form>
            @endif

            <form method="POST" action="{{ route('admin.master-subjects.save-mapping') }}">
                @csrf
                @method('PUT')
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr>
                            <th></th>
                            <th>@lang('master_subjects.school')</th>
                            <th>@lang('master_subjects.school_subject')</th>
                            <th>@lang('master_subjects.questions')</th>
                            <th>@lang('master_subjects.subject')</th>
                        </tr></thead>
                        <tbody>
                            @forelse($subjects as $subject)
                                @php
                                    $suggestion = $suggestions->get($subject->id);
                                    $selected = old('map.'.$subject->id, $subject->master_subject_id ?? $suggestion);
                                @endphp
                                <tr>
                                    <td>
                                        @if($masters->isNotEmpty())
                                            <input type="checkbox" name="bulk_ids[]" form="bulk-subject-mapping" value="{{ $subject->id }}"
                                                   aria-label="{{ $subject->name }}" @checked(in_array($subject->id, (array) old('bulk_ids', [])))>
                                        @endif
                                    </td>
                                    <td>{{ $subject->school?->name_ar ?: ($subject->school?->name ?? '—') }}</td>
                                    <td>{{ $subject->name }}</td>
                                    <td>{{ $subject->bank_questions_count }}</td>
                                    <td>
                                        <select name="map[{{ $subject->id }}]" class="form-control" aria-label="@lang('master_subjects.subject')">
                                            <option value="">@lang('master_subjects.unmapped')</option>
                                            @if($subject->masterSubject && ! $subject->masterSubject->is_active)
                                                <option value="{{ $subject->master_subject_id }}" @selected($selected == $subject->master_subject_id)>
                                                    {{ $subject->masterSubject->name_ar }} (@lang('master_subjects.inactive'))
                                                </option>
                                            @endif
                                            @foreach($masters as $master)
                                                <option value="{{ $master->id }}" @selected($selected == $master->id)>{{ $master->name_ar }}</option>
                                            @endforeach
                                        </select>
                                        @if($suggestion && $selected == $suggestion)
                                            <span class="badge badge-info mt-1">@lang('master_subjects.suggested')</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center text-muted">@lang('master_subjects.no_subjects')</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if($subjects->count())
                    <button type="submit" class="btn btn-primary mt-2">@lang('master_subjects.save_mapping')</button>
                @endif
            </form>
            @if($subjects->hasPages())
                <div class="mt-2">{{ $subjects->links() }}</div>
            @endif
        </div>
    </div>
</div>
@endsection
