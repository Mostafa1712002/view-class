@extends('layouts.app')

@section('title', __('evaluation.evaluators.page_title'))
@section('body_class','theme-light')

@push('styles')
<style>
    body.theme-light .ev-add-btn { background:linear-gradient(135deg,var(--gold-200),var(--gold-500))!important; color:#fff!important; border:none; padding:.55rem 1rem; border-radius:10px; font-weight:600; box-shadow:0 4px 14px rgba(207,160,70,.25); }
    body.theme-light .ev-add-btn:hover { transform:translateY(-1px); }
    body.theme-light .ev-empty { padding:2.5rem 1rem; text-align:center; color:#94a3b8; }
    body.theme-light .ev-target-pick { max-height:240px; overflow:auto; border:1px solid #e5e7eb; border-radius:10px; padding:.5rem; }
    /* Evaluator multi-picker: clean gold chips matching the admin theme. */
    #ev-evaluator-modal .select2-container--bootstrap4 .select2-selection { min-height:calc(1.5em + 1rem + 2px); border-color:#e5e7eb; border-radius:10px; }
    #ev-evaluator-modal .select2-container--bootstrap4 .select2-selection--multiple .select2-selection__choice {
        background:linear-gradient(135deg,var(--gold-200),var(--gold-500)); color:#fff; border:none;
        border-radius:999px; padding:.15rem .6rem; margin:.2rem .2rem 0; font-weight:600; font-size:.85rem;
    }
    #ev-evaluator-modal .select2-container--bootstrap4 .select2-selection--multiple .select2-selection__choice__remove {
        color:#fff; opacity:.85; margin-inline-end:.35rem; float:none; border:none; background:transparent;
    }
    #ev-evaluator-modal .select2-container--bootstrap4 .select2-selection--multiple .select2-selection__choice__remove:hover { opacity:1; color:#fff; }
    #ev-evaluator-modal .select2-container--bootstrap4.select2-container--disabled .select2-selection__choice__remove { display:none; }
</style>
@endpush

@section('content')
<div class="content-header row">
    <div class="content-header-left col-md-8 col-12 mb-2">
        <h2 class="content-header-title mb-0">@lang('evaluation.evaluators.page_title') — {{ $form->title }}</h2>
        <div class="breadcrumb-wrapper">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('common.home')</a></li>
                <li class="breadcrumb-item"><a href="{{ route('admin.evaluations.index') }}">@lang('evaluation.forms.page_title')</a></li>
                <li class="breadcrumb-item"><a href="{{ route('admin.evaluations.edit', $form->id) }}">{{ $form->title }}</a></li>
                <li class="breadcrumb-item active">@lang('evaluation.evaluators.page_title')</li>
            </ol>
        </div>
    </div>
    <div class="content-header-right col-md-4 col-12 text-end">
        <a href="{{ route('admin.evaluations.targets.index', $form->id) }}" class="btn btn-outline-secondary"><i class="la la-users"></i> @lang('evaluation.form.actions_menu.targets')</a>
        @if ($form->isEditable())
            <button type="button" class="btn ev-add-btn" id="ev-add-evaluator" @disabled($targets->isEmpty())><i class="la la-plus"></i> @lang('evaluation.evaluators.actions.add')</button>
        @endif
    </div>
</div>

<div class="content-body">
    @include('admin.evaluation._next_issue', ['form' => $form, 'currentRoute' => 'admin.evaluations.evaluators.index'])
    @if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
    @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
    @if ($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
    <p class="text-muted">@lang('evaluation.evaluators.subtitle')</p>

    @unless ($form->shared_mode)
        <div class="card mb-3">
            <div class="card-body">
                <form method="POST" action="{{ route('admin.evaluations.evaluators.split', $form->id) }}">
                    @csrf
                    <input type="hidden" name="split_evaluators" value="0">
                    <div class="form-check form-switch d-inline-block me-2">
                        <input type="checkbox" class="form-check-input" id="split-evaluators" name="split_evaluators" value="1" @checked($splitEnabled) @disabled($splitLocked)>
                        <label class="form-check-label" for="split-evaluators">@lang('evaluation.split.toggle')</label>
                    </div>
                    @if ($splitLocked)
                        <span class="text-muted small">@lang('evaluation.split.toggle_locked')</span>
                    @else
                        <button type="submit" class="btn btn-sm btn-outline-primary">@lang('evaluation.evaluators.actions.save')</button>
                    @endif
                </form>
            </div>
        </div>
    @endunless

    @if ($targets->isEmpty())
        <div class="alert alert-warning"><i class="la la-exclamation-triangle"></i> @lang('evaluation.evaluators.no_targets_warning')</div>
    @endif

    <div class="card">
        <div class="card-header fw-bold">@lang('evaluation.evaluators.current.title')</div>
        @if ($assignments->count() > 0)
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr>
                        <th>@lang('evaluation.evaluators.current.columns.name')</th>
                        <th>@lang('evaluation.evaluators.current.columns.targets')</th>
                        <th class="text-end" style="width:120px;">@lang('evaluation.evaluators.current.columns.actions')</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($assignments as $a)
                        <tr>
                            <td class="fw-bold">{{ $a['name'] }} <span class="text-muted small fw-normal">{{ $a['username'] }}</span></td>
                            <td><span class="badge bg-secondary">{{ $a['target_count'] }}</span></td>
                            <td class="text-end">
                                @if ($form->isEditable())
                                    <button type="button" class="btn btn-sm btn-outline-secondary ev-edit-evaluator"
                                        data-id="{{ $a['id'] }}"
                                        data-evaluator="{{ $a['evaluator_id'] }}"
                                        data-name="{{ $a['name'] }}"
                                        data-targets="{{ implode(',', $a['target_ids']) }}">
                                        <i class="la la-pen"></i> @lang('evaluation.evaluators.current.edit')
                                    </button>
                                    <form method="POST" action="{{ route('admin.evaluations.evaluators.destroy', [$form->id, $a['id']]) }}" class="d-inline" onsubmit="return confirm('@lang('evaluation.evaluators.current.remove_confirm')')">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="la la-trash"></i></button>
                                    </form>
                                @else
                                    <span class="text-muted small"><i class="la la-lock"></i></span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="ev-empty"><i class="la la-user-check la-2x d-block mb-2"></i>@lang('evaluation.evaluators.current.none')</div>
        @endif
    </div>
</div>

@if ($splitEnabled)
    @foreach ($targets as $target)
        @php
            $options = $assignments->filter(fn ($assignment) => in_array($target['target_id'], $assignment['target_ids']));
            $mapped = ($itemAssignments->get($target['user_id']) ?? collect())->keyBy('item_id');
        @endphp
        <div class="card mb-3">
            <div class="card-header"><strong>{{ $target['name'] }}</strong></div>
            @if ($options->isEmpty() || $splitItems->isEmpty())
                <div class="card-body text-muted">@lang($options->isEmpty() ? 'evaluation.split.no_evaluators' : 'evaluation.split.no_items')</div>
            @else
                <form method="POST" action="{{ route('admin.evaluations.evaluators.parts', [$form->id, $target['user_id']]) }}">
                    @csrf
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead><tr>
                                <th scope="col">@lang('evaluation.split.criterion')</th>
                                <th scope="col">@lang('evaluation.evaluators.fields.evaluator')</th>
                            </tr></thead>
                            <tbody>
                            @foreach ($splitItems as $item)
                                @php
                                    $row = $mapped->get($item->id);
                                    $selected = $row?->evaluator_id ?? $options->first()['evaluator_id'];
                                    $locked = $row?->submitted_at !== null;
                                    $selectId = 'split-'.$target['user_id'].'-'.$item->id;
                                @endphp
                                <tr>
                                    <th scope="row"><label for="{{ $selectId }}">{{ $item->name }}</label></th>
                                    <td>
                                        <input type="hidden" name="parts[{{ $loop->index }}][item_id]" value="{{ $item->id }}">
                                        @if ($locked)
                                            <input type="hidden" name="parts[{{ $loop->index }}][evaluator_id]" value="{{ $selected }}">
                                        @endif
                                        <select id="{{ $selectId }}" class="form-control" name="parts[{{ $loop->index }}][evaluator_id]" @disabled($locked) required>
                                            @foreach ($options as $option)
                                                <option value="{{ $option['evaluator_id'] }}" @selected($selected == $option['evaluator_id'])>{{ $option['name'] }}</option>
                                            @endforeach
                                        </select>
                                        @if ($locked)<span class="text-muted small">@lang('evaluation.split.status.submitted')</span>@endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="card-body">
                        <button type="submit" class="btn btn-sm btn-outline-primary">@lang('evaluation.split.save_parts')</button>
                    </div>
                </form>
            @endif
        </div>
    @endforeach
@endif

{{-- Add / Edit evaluator modal --}}
<div class="modal fade" id="ev-evaluator-modal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <form method="POST" id="ev-evaluator-form" action="{{ route('admin.evaluations.evaluators.store', $form->id) }}">
                @csrf
                <input type="hidden" name="_method" value="POST" id="ev-eval-method">
                <div class="modal-header">
                    <h5 class="modal-title" id="ev-eval-title">@lang('evaluation.evaluators.add_title')</h5>
                    <button type="button" class="close" data-dismiss="modal" data-bs-dismiss="modal"><span>&times;</span></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3" id="ev-evaluator-select-wrap">
                        <label class="form-label">@lang('evaluation.evaluators.fields.evaluator') <span class="text-danger">*</span></label>
                        <select name="evaluator_ids[]" id="f-evaluator" class="form-control ev-select2" multiple data-placeholder="@lang('evaluation.evaluators.fields.select_evaluator')">
                            @foreach ($evaluators as $e)<option value="{{ $e['id'] }}">{{ $e['label'] }}</option>@endforeach
                        </select>
                        <small class="form-text text-muted">@lang('evaluation.evaluators.fields.evaluator_multi_hint')</small>
                    </div>
                    <div>
                        <label class="form-label">@lang('evaluation.evaluators.fields.targets') <span class="text-danger">*</span></label>
                        <div class="ev-target-pick">
                            @foreach ($targets as $t)
                                <div class="form-check">
                                    <input type="checkbox" name="target_ids[]" value="{{ $t['target_id'] }}" id="ftgt-{{ $t['target_id'] }}" class="form-check-input ev-tgt" data-user="{{ $t['user_id'] }}">
                                    <label class="form-check-label" for="ftgt-{{ $t['target_id'] }}">{{ $t['name'] }}</label>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal" data-bs-dismiss="modal">@lang('evaluation.evaluators.actions.cancel')</button>
                    <button type="submit" class="btn ev-add-btn"><i class="la la-save"></i> @lang('evaluation.evaluators.actions.save')</button>
                </div>
            </form>
        </div>
    </div>
</div>

@push('scripts')
<script>
jQuery(function ($) {
    var storeUrl  = @json(route('admin.evaluations.evaluators.store', $form->id));
    var updateBase = @json(url('admin/evaluations/'.$form->id.'/evaluators'));
    var allowSelf = @json($allowSelf);

    function openModal() {
        if (window.bootstrap) { new bootstrap.Modal(document.getElementById('ev-evaluator-modal')).show(); }
        else { $('#ev-evaluator-modal').modal('show'); }
    }
    // Init the evaluator picker once as a bootstrap4-themed multi-select so the
    // selection renders as removable gold chips matching the admin theme.
    if ($.fn.select2) {
        $('#f-evaluator').select2({
            dropdownParent: $('#ev-evaluator-modal'),
            theme: 'bootstrap4',
            width: '100%',
            dir: (document.documentElement.getAttribute('dir') || 'rtl'),
            placeholder: @json(__('evaluation.evaluators.fields.select_evaluator')),
            closeOnSelect: false
        });
    }

    $('#ev-add-evaluator').on('click', function () {
        $('#ev-eval-title').text(@json(__('evaluation.evaluators.add_title')));
        $('#ev-evaluator-form')[0].reset();
        $('#ev-evaluator-form').attr('action', storeUrl);
        $('#ev-eval-method').val('POST');
        $('#ev-evaluator-select-wrap').show();
        $('.ev-tgt').prop('checked', false).prop('disabled', false);
        // Fresh add: enabled, empty picker.
        $('#f-evaluator').prop('disabled', false).val(null).trigger('change');
        openModal();
    });

    $('.ev-edit-evaluator').on('click', function () {
        var d = $(this).data();
        $('#ev-eval-title').text(@json(__('evaluation.evaluators.edit_title')) + ' — ' + d.name);
        $('#ev-evaluator-form').attr('action', updateBase + '/' + d.id);
        $('#ev-eval-method').val('PUT');
        // On edit the evaluator is fixed (server reads it from the assignment):
        // show it pre-selected as a locked chip for context, disabled so it can't change.
        $('#ev-evaluator-select-wrap').show();
        $('#f-evaluator').prop('disabled', false)
            .val([String(d.evaluator)]).trigger('change')
            .prop('disabled', true).trigger('change.select2');
        var ids = String(d.targets || '').split(',').filter(Boolean);
        $('.ev-tgt').prop('checked', false).prop('disabled', false);
        ids.forEach(function (id) { $('#ftgt-' + id).prop('checked', true); });
        openModal();
    });

    // Self-eval client guard (server is authoritative): disable targets whose
    // own user is among the selected evaluators.
    $('#f-evaluator').on('change', function () {
        if (allowSelf) { return; }
        var uids = ($(this).val() || []).map(String);
        $('.ev-tgt').each(function () {
            var own = uids.indexOf(String($(this).data('user'))) !== -1;
            $(this).prop('disabled', own);
            if (own) { $(this).prop('checked', false); }
        });
    });
});
</script>
@endpush
@endsection
