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
    #ev-evaluator-modal .ev-split-toggle {
        display: flex;
        align-items: center;
        gap: .5rem;
        padding: 0;
    }
    #split-evaluators {
        appearance: none;
        position: relative;
        flex: none;
        width: 2.25rem;
        height: 1.25rem;
        margin: 0;
        border: 1px solid #64748b;
        border-radius: 1rem;
        background: #e2e8f0;
        cursor: pointer;
    }
    #split-evaluators::before {
        content: '';
        position: absolute;
        inset-block-start: .125rem;
        inset-inline-start: .125rem;
        width: .875rem;
        height: .875rem;
        border-radius: 50%;
        background: #475569;
    }
    #split-evaluators:checked {
        background: var(--gold-500);
    }
    #split-evaluators:checked::before {
        inset-inline-start: 1.125rem;
        background: #fff;
    }
    #split-evaluators:focus-visible {
        outline: 2px solid #334155;
        outline-offset: 2px;
    }
    #split-evaluators:disabled {
        opacity: .65;
        cursor: default;
    }
    #ev-evaluator-modal .ev-split-criteria { min-width: 13rem; width: 55%; }
    #ev-evaluator-modal .select2-selection__choice:has(.ev-locked-criterion) .select2-selection__choice__remove { display: none; }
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

{{-- Add / Edit evaluator modal --}}
<div class="modal fade" id="ev-evaluator-modal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <form method="POST" id="ev-evaluator-form" action="{{ route('admin.evaluations.evaluators.store', $form->id) }}">
                @csrf
                <input type="hidden" name="_method" value="POST" id="ev-eval-method">
                <input type="hidden" name="_assignment" id="ev-eval-assignment">
                <div class="modal-header">
                    <h5 class="modal-title" id="ev-eval-title">@lang('evaluation.evaluators.add_title')</h5>
                    <button type="button" class="close" data-dismiss="modal" data-bs-dismiss="modal"><span>&times;</span></button>
                </div>
                <div class="modal-body">
                    @if ($errors->any() && in_array(old('_method'), ['POST', 'PUT'], true))
                        <div class="alert alert-danger" role="alert">
                            <ul class="mb-0">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    <div class="mb-3">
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
                    @unless ($form->shared_mode)
                        <div class="mt-3">
                            <input type="hidden" name="split_evaluators" value="{{ $splitLocked && $splitEnabled ? 1 : 0 }}">
                            <div class="form-check ev-split-toggle">
                                <input type="checkbox" role="switch" class="form-check-input" id="split-evaluators" name="split_evaluators" value="1"
                                    @checked($splitEnabled) @disabled($splitLocked)
                                    @if ($splitLocked) aria-describedby="ev-split-locked" @endif>
                                <label class="form-check-label" for="split-evaluators">@lang('evaluation.split.toggle')</label>
                            </div>
                            @if ($splitLocked)
                                <small class="form-text text-muted" id="ev-split-locked">@lang('evaluation.split.toggle_locked')</small>
                            @endif
                            <div id="ev-split-panel" class="mt-2" hidden>
                                <p class="small text-muted mb-2" id="ev-split-hint">@lang('evaluation.split.criteria_hint')</p>
                                <div class="table-responsive">
                                    <table id="ev-split-table" class="table table-sm" aria-describedby="ev-split-hint">
                                        <thead>
                                            <tr>
                                                <th scope="col">@lang('evaluation.split.evaluator_name')</th>
                                                <th scope="col">@lang('evaluation.split.target_name')</th>
                                                <th scope="col" class="ev-split-criteria">@lang('evaluation.split.criteria')</th>
                                            </tr>
                                        </thead>
                                        <tbody></tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    @endunless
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
    var $modal = $('#ev-evaluator-modal');
    var $evaluator = $('#f-evaluator');
    var $split = $('#split-evaluators');
    var $splitPanel = $('#ev-split-panel');
    var $splitRows = $('#ev-split-table tbody');
    var pickerOptions = {
        dropdownParent: $modal,
        theme: 'bootstrap4',
        width: '100%',
        dir: document.documentElement.getAttribute('dir') || 'rtl',
        closeOnSelect: false
    };
    var activeItems = {{ Js::from($splitItems) }};
    var storedParts = {{ Js::from($itemAssignments) }};
    var targets = {{ Js::from($targets->keyBy('target_id')) }};
    var evaluatorNames = {{ Js::from($evaluatorNames) }};
    var assignedEvaluators = {{ Js::from($assignments->map(fn ($assignment) => Arr::only($assignment, ['evaluator_id', 'target_ids']))) }};
    var criteriaLabel = @json(__('evaluation.split.criteria'));
    var submittedLabel = @json(__('evaluation.split.status.submitted'));
    var oldInput = {{ Js::from($errors->any() ? Arr::only(session()->getOldInput(), ['_method', '_assignment', 'evaluator_ids', 'target_ids', 'split_evaluators', 'split_rows', 'split_items']) : []) }};
    var selections = new Map();

    if ($.fn.select2) {
        $evaluator.select2($.extend({}, pickerOptions, {
            placeholder: @json(__('evaluation.evaluators.fields.select_evaluator'))
        }));
    }

    function selectedEvaluators() {
        // Unlike jQuery's value for a disabled select, selectedOptions includes the fixed evaluator on edit.
        return Array.from($evaluator[0].selectedOptions, function (option) { return option.value; });
    }

    function renderSplitRows() {
        if (!$split.length) { return; }

        if ($.fn.select2) {
            $splitRows.find('.select2-hidden-accessible').select2('destroy');
        }
        $splitRows.empty();
        $splitPanel.prop('hidden', !$split.prop('checked'));
        if (!$split.prop('checked')) { return; }

        $('.ev-tgt:checked').each(function () {
            var targetId = this.value;
            var target = targets[targetId];
            var evaluatorIds = new Set(selectedEvaluators());
            assignedEvaluators.forEach(function (assignment) {
                if (assignment.target_ids.map(String).includes(targetId)) {
                    evaluatorIds.add(String(assignment.evaluator_id));
                }
            });

            evaluatorIds.forEach(function (evaluatorId) {
                appendSplitRow(target, evaluatorId);
            });
        });
    }

    function appendSplitRow(target, evaluatorId) {
        var key = '[' + target.user_id + '][' + evaluatorId + ']';
        var parts = storedParts[target.user_id] || {};
        var mine = activeItems.filter(function (item) {
            return parts[item.id] && String(parts[item.id].evaluator_id) === evaluatorId;
        });
        var lockedIds = mine.filter(function (item) {
            return parts[item.id].submitted;
        }).map(function (item) { return String(item.id); });
        var all = mine.length === activeItems.length;
        if (!selections.has(key)) {
            selections.set(key, {
                ids: all ? lockedIds.slice() : mine.map(function (item) { return String(item.id); }),
                all: all
            });
        }
        var selection = selections.get(key);

        var name = evaluatorNames[evaluatorId];
        var $row = $('<tr>').appendTo($splitRows);
        $('<th>', { scope: 'row' }).text(name).appendTo($row);
        $('<td>').text(target.name).appendTo($row);
        var $cell = $('<td>', { class: 'ev-split-criteria' }).appendTo($row);
        $('<input>', { type: 'hidden', name: 'split_rows' + key, value: '1' }).appendTo($cell);
        var fieldName = 'split_items' + key + '[]';
        var $picker = $('<select>', {
            name: fieldName,
            multiple: true,
            class: 'form-control',
            'aria-label': [criteriaLabel, name, target.name].join(' — ')
        }).appendTo($cell);
        var $implicitInputs = $('<div>', { hidden: true }).appendTo($cell);

        activeItems.forEach(function (item) {
            var id = String(item.id);
            var locked = lockedIds.includes(id);
            $('<option>', {
                value: id,
                text: locked ? item.name + ' (' + submittedLabel + ')' : item.name,
                selected: locked || selection.ids.includes(id),
                disabled: locked
            }).appendTo($picker);
            if (locked) {
                $('<input>', { type: 'hidden', name: fieldName, value: id }).appendTo($cell);
            } else if (selection.all && lockedIds.length) {
                // Locked values are posted explicitly, so include the remaining criteria for an implicit all.
                $('<input>', { type: 'hidden', name: fieldName, value: id }).appendTo($implicitInputs);
            }
        });

        if ($.fn.select2) {
            $picker.select2($.extend({}, pickerOptions, {
                templateSelection: function (option) {
                    return lockedIds.includes(option.id)
                        ? $('<span>', { class: 'ev-locked-criterion', text: option.text })
                        : option.text;
                }
            })).on('select2:unselecting', function (event) {
                if (lockedIds.includes(event.params.args.data.id)) {
                    event.preventDefault();
                }
            });
        }
        $picker.on('change', function () {
            $implicitInputs.empty();
            selections.set(key, { ids: $picker.val() || [], all: false });
        });
    }

    function refreshTargets() {
        var evaluatorIds = selectedEvaluators();
        $('.ev-tgt').each(function () {
            var own = !allowSelf && evaluatorIds.includes(String($(this).data('user')));
            $(this).prop('disabled', own);
            if (own) { $(this).prop('checked', false); }
        });
        renderSplitRows();
    }

    function showAssignment(assignment, input) {
        var $form = $('#ev-evaluator-form');
        $form[0].reset();
        $evaluator.find('option[data-assigned-evaluator]').remove();
        selections.clear();
        if (input && Object.hasOwn(input, 'split_evaluators') && !$split.prop('disabled')) {
            $split.prop('checked', String(input.split_evaluators) === '1');
        }

        var evaluatorIds = Array.isArray(input?.evaluator_ids) ? input.evaluator_ids : [];
        if (assignment) {
            var evaluatorId = String(assignment.evaluator);
            if (!$evaluator.find('option[value="' + evaluatorId + '"]').length) {
                $('<option>', {
                    value: evaluatorId,
                    text: assignment.name,
                    'data-assigned-evaluator': 'true'
                }).appendTo($evaluator);
            }
            evaluatorIds = [evaluatorId];
        }
        var targetIds = assignment ? String(assignment.targets || '').split(',') : [];
        if (Array.isArray(input?.target_ids)) {
            targetIds = input.target_ids;
        }
        var title = assignment
            ? @json(__('evaluation.evaluators.edit_title')) + ' — ' + assignment.name
            : @json(__('evaluation.evaluators.add_title'));
        $('#ev-eval-title').text(title);
        $form.attr('action', assignment ? updateBase + '/' + assignment.id : storeUrl);
        $('#ev-eval-method').val(assignment ? 'PUT' : 'POST');
        $('#ev-eval-assignment').val(assignment ? assignment.id : '');
        $evaluator.prop('disabled', Boolean(assignment)).val(evaluatorIds).trigger('change.select2');
        $('.ev-tgt').val(targetIds.map(String));

        if (input && input.split_rows) {
            Object.entries(input.split_rows).forEach(function ([subjectId, rows]) {
                Object.keys(rows).forEach(function (evaluatorId) {
                    var subjectItems = (input.split_items || {})[subjectId] || {};
                    var selected = subjectItems[evaluatorId];
                    var ids = Array.isArray(selected) ? selected.map(String) : [];
                    selections.set('[' + subjectId + '][' + evaluatorId + ']', { ids: ids, all: ids.length === 0 });
                });
            });
        }
        refreshTargets();
        openModal();
    }

    $('#ev-add-evaluator').on('click', function () { showAssignment(null); });
    $('.ev-edit-evaluator').on('click', function () { showAssignment($(this).data()); });
    $evaluator.on('change', refreshTargets);
    $('.ev-tgt, #split-evaluators').on('change', renderSplitRows);

    if (oldInput._method === 'PUT') {
        var $edit = $('.ev-edit-evaluator').filter(function () {
            return String($(this).data('id')) === String(oldInput._assignment);
        });
        if ($edit.length) { showAssignment($edit.data(), oldInput); }
    } else if (oldInput._method === 'POST' && $('#ev-add-evaluator').is(':enabled')) {
        showAssignment(null, oldInput);
    }
});
</script>
@endpush
@endsection
