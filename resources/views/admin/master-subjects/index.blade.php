@extends('layouts.app')

@section('title', __('master_subjects.title'))

@section('content')
<div class="content-header row">
    <div class="content-header-left col-12 mb-2">
        <h2 class="content-header-title mb-0">@lang('master_subjects.title')</h2>
    </div>
</div>

<div class="content-body">
    <div class="card mb-3">
        <div class="card-body">
            <form method="POST" action="{{ route('admin.master-subjects.store') }}" class="row align-items-end">
                @csrf
                <div class="col-md-4 mb-2">
                    <label for="new-master-name-ar" class="form-label">@lang('master_subjects.name_ar')</label>
                    <input id="new-master-name-ar" name="name_ar" class="form-control" maxlength="255" required>
                </div>
                <div class="col-md-4 mb-2">
                    <label for="new-master-name-en" class="form-label">@lang('master_subjects.name_en')</label>
                    <input id="new-master-name-en" name="name_en" class="form-control" maxlength="255" dir="ltr">
                </div>
                <div class="col-md-4 mb-2">
                    <button class="btn btn-primary" type="submit">@lang('master_subjects.create')</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover">
                <thead><tr>
                    <th>@lang('master_subjects.name_ar')</th>
                    <th>@lang('master_subjects.name_en')</th>
                    <th>@lang('master_subjects.status')</th>
                    <th>@lang('master_subjects.mapped')</th>
                    <th>@lang('question_banks.col_actions')</th>
                </tr></thead>
                <tbody>
                    @forelse($masters as $master)
                        @php $form = 'edit-master-'.$master->id; @endphp
                        <tr>
                            <td><input name="name_ar" form="{{ $form }}" class="form-control" aria-label="@lang('master_subjects.name_ar')" value="{{ $master->name_ar }}" maxlength="255" required></td>
                            <td><input name="name_en" form="{{ $form }}" class="form-control" aria-label="@lang('master_subjects.name_en')" value="{{ $master->name_en }}" maxlength="255" dir="ltr"></td>
                            <td>
                                <select name="is_active" form="{{ $form }}" class="form-control" aria-label="@lang('master_subjects.status')">
                                    <option value="1" @selected($master->is_active)>@lang('master_subjects.active')</option>
                                    <option value="0" @selected(! $master->is_active)>@lang('master_subjects.inactive')</option>
                                </select>
                            </td>
                            <td>{{ $master->subjects_count }}</td>
                            <td>
                                <form id="{{ $form }}" method="POST" action="{{ route('admin.master-subjects.update', $master) }}" class="d-inline">
                                    @csrf
                                    @method('PUT')
                                    <button type="submit" class="btn btn-sm btn-primary">@lang('master_subjects.save')</button>
                                </form>
                                @if(! $master->subjects_count)
                                    <form method="POST" action="{{ route('admin.master-subjects.destroy', $master) }}" class="d-inline"
                                          onsubmit="return confirm(@js(__('master_subjects.delete_confirm')))">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger">@lang('master_subjects.delete')</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted">@lang('master_subjects.no_masters')</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
