@php
    $f = $form ?? null;
    $s = fn (string $key, $default = false) => old('settings.'.$key, $f?->setting($key, $default));
    $val = fn (string $key, $default = null) => old($key, $f?->{$key} ?? $default);
    $typeVal = old('type', $f?->type?->value ?? 'rating_scale');
    $domainVal = old('usage_domain', $f?->usage_domain?->value ?? 'teacher');
    $levels = $levels ?? collect();
    $levelLabels = (array) old('level_labels', $levels->pluck('label')->all());
    $levelPercentages = (array) old('level_percentages', $levels->map(
        fn ($level, $i) => $level->percentage ?? round(($i + 1) / $levels->count() * 100, 2)
    )->all());
    $levelCount = (int) filter_var($val('levels_count', $levels->count() ?: 4), FILTER_VALIDATE_INT) ?: 4;
    $usesLevels = in_array($typeVal, ['rubric', 'rating_scale'], true);
    $toggles = [
        'allow_edit', 'allow_subject_view_results', 'allow_subject_comment', 'show_total_avg',
        'hide_percentages', 'class_visit_only', 'require_all_indicators', 'allow_general_notes',
        'allow_item_notes', 'require_evidence_per_flagged_item',
        'average_on_multiple', 'links_to_job_performance', 'notify_on_publish', 'notify_on_submit',
        'notify_on_result_available',
    ];
@endphp

@if ($errors->any())
    <div class="alert alert-danger"><ul class="mb-0">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
@endif

<div class="row">
    <div class="col-md-8 col-12 mb-3">
        <label class="form-label">@lang('evaluation.form.fields.title') <span class="text-danger">*</span></label>
        <input type="text" name="title" value="{{ $val('title') }}" class="form-control" required maxlength="255">
    </div>
    <div class="col-md-4 col-12 mb-3">
        <label class="form-label">@lang('evaluation.form.fields.status')</label>
        <input type="text" class="form-control" value="{{ $f?->status?->label() ?? __('evaluation.form_status.draft') }}" disabled>
    </div>
    <div class="col-12 mb-3">
        <label class="form-label">@lang('evaluation.form.fields.description')</label>
        <textarea name="description" rows="2" class="form-control">{{ $val('description') }}</textarea>
    </div>

    <div class="col-md-4 col-12 mb-3">
        <label class="form-label">@lang('evaluation.form.fields.type') <span class="text-danger">*</span></label>
        <select name="type" id="ev-type" class="form-control select2">
            @foreach ($types as $tv => $tl)<option value="{{ $tv }}" {{ $typeVal === $tv ? 'selected' : '' }}>{{ $tl }}</option>@endforeach
        </select>
    </div>
    <div class="col-md-4 col-12 mb-3">
        <label class="form-label">@lang('evaluation.form.fields.usage_domain') <span class="text-danger">*</span></label>
        <select name="usage_domain" class="form-control select2">
            @foreach ($domains as $dv => $dl)<option value="{{ $dv }}" {{ $domainVal === $dv ? 'selected' : '' }}>{{ $dl }}</option>@endforeach
        </select>
    </div>
    <div class="col-md-4 col-12 mb-3" id="ev-levels-count-wrap">
        <label class="form-label">@lang('evaluation.form.fields.levels_count')</label>
        <input type="number" name="levels_count" id="ev-levels-count" value="{{ $levelCount }}" class="form-control" min="2" max="10" required @disabled(!$usesLevels)>
    </div>

    {{-- Card #335: optional quick-fill. Picking أسبوع/شهر/سنة auto-computes the
         close date (سنة links to the school's academic year); pickers stay editable. --}}
    <div class="col-md-4 col-12 mb-3">
        <label class="form-label">@lang('evaluation.form.fields.duration')</label>
        <select id="ev-duration" class="form-control"
                data-ay-start="{{ $ayStart ?? '' }}" data-ay-end="{{ $ayEnd ?? '' }}">
            <option value="">@lang('evaluation.form.fields.duration_custom')</option>
            <option value="week">@lang('evaluation.form.fields.duration_week')</option>
            <option value="month">@lang('evaluation.form.fields.duration_month')</option>
            <option value="year">@lang('evaluation.form.fields.duration_year')</option>
        </select>
        <small class="text-muted">@lang('evaluation.form.fields.duration_help')</small>
    </div>
    <div class="col-md-4 col-12 mb-3">
        <label class="form-label">@lang('evaluation.form.fields.start_date')</label>
        <input type="date" name="start_date" id="ev-start-date" value="{{ $f?->start_date?->format('Y-m-d') ?? old('start_date') }}" class="form-control">
    </div>
    <div class="col-md-4 col-12 mb-3">
        <label class="form-label">@lang('evaluation.form.fields.close_date')</label>
        <input type="date" name="close_date" id="ev-close-date" value="{{ $f?->close_date?->format('Y-m-d') ?? old('close_date') }}" class="form-control">
    </div>
</div>

{{-- Levels (rubric / rating scale) --}}
<div id="ev-levels-block" class="card p-3 mb-3" style="background:#fffdf8;border:1px solid #ece6d8;border-radius:12px;">
    <label class="form-label mb-2"><i class="la la-layer-group"></i> @lang('evaluation.form.fields.level_names')</label>
    <div class="row" id="ev-levels-list">
        @for ($i = 0; $i < max(2, min(10, $levelCount)); $i++)
            @php
                $label = $levelLabels[$i] ?? '';
                $percentage = $levelPercentages[$i] ?? '';
            @endphp
            <div class="col-md-3 col-6 mb-2">
                <input type="text" name="level_labels[]" value="{{ is_scalar($label) ? $label : '' }}" class="form-control" placeholder="{{ __('evaluation.form.fields.level_n', ['n' => $i + 1]) }}" required @disabled(!$usesLevels)>
                <label class="form-label mt-1 w-100">
                    @lang('evaluation.form.fields.level_percentage')
                    <input type="number" name="level_percentages[]" value="{{ is_numeric($percentage) ? $percentage : '' }}" class="form-control" min="0" max="100" step="0.01" required @disabled(!$usesLevels)>
                </label>
            </div>
        @endfor
    </div>
    <small class="text-muted">@lang('evaluation.form.fields.levels_help')</small>
</div>
<div id="ev-checklist-note" class="alert alert-info" style="display:none;">@lang('evaluation.form.fields.checklist_note')</div>
<div id="ev-percentage-note" class="alert alert-info" style="display:none;">@lang('evaluation.form.fields.percentage_note')</div>

{{-- Settings toggles --}}
<h6 class="mt-2 mb-2" style="font-weight:700;color:var(--gold-500);"><i class="la la-cog"></i> @lang('evaluation.form.settings_title')</h6>
<div class="row">
    @foreach ($toggles as $key)
        <div class="col-md-4 col-12 mb-2">
            <div class="form-check">
                <input type="hidden" name="settings[{{ $key }}]" value="0">
                <input type="checkbox" name="settings[{{ $key }}]" value="1" id="set-{{ $key }}" class="form-check-input" {{ $s($key) ? 'checked' : '' }}>
                <label class="form-check-label" for="set-{{ $key }}">@lang('evaluation.form.toggles.'.$key)</label>
            </div>
        </div>
    @endforeach
    {{-- Multi-evaluator setting: drives the shared_mode column (one shared evaluation
         per subject, items split by role) — the real "multiple evaluators per person" feature. --}}
    <div class="col-md-4 col-12 mb-2">
        <div class="form-check">
            <input type="hidden" name="shared_mode" value="0">
            <input type="checkbox" name="shared_mode" value="1" id="set-shared_mode" class="form-check-input" {{ old('shared_mode', $f?->shared_mode ?? false) ? 'checked' : '' }}>
            <label class="form-check-label" for="set-shared_mode">@lang('evaluation.form.toggles.allow_multiple_evaluators')</label>
        </div>
    </div>
</div>

{{-- Job-performance settings (shown only when links_to_job_performance is checked) --}}
<div id="job-perf-settings" class="card p-3 mb-3" style="background:#fffdf8;border:1px solid #ece6d8;border-radius:12px;display:none;">
    <h6 class="mb-3" style="color:var(--gold-500);"><i class="la la-briefcase"></i> @lang('evaluation.form.fields.job_perf_settings_title')</h6>
    <div class="row">
        <div class="col-md-4 col-12 mb-3">
            <label class="form-label">@lang('evaluation.form.fields.job_perf_aggregation')</label>
            <select name="settings[job_perf_aggregation]" class="form-control">
                <option value="average" {{ old('settings.job_perf_aggregation', $f?->job_perf_settings['aggregation'] ?? 'average') === 'average' ? 'selected' : '' }}>@lang('evaluation.form.fields.job_perf_aggregation_average')</option>
                <option value="last"    {{ old('settings.job_perf_aggregation', $f?->job_perf_settings['aggregation'] ?? 'average') === 'last'    ? 'selected' : '' }}>@lang('evaluation.form.fields.job_perf_aggregation_last')</option>
            </select>
        </div>
        <div class="col-md-4 col-12 mb-3">
            <label class="form-label">@lang('evaluation.form.fields.job_perf_count_on')</label>
            <select name="settings[job_perf_count_on]" class="form-control">
                <option value="submit"  {{ old('settings.job_perf_count_on', $f?->job_perf_settings['count_on'] ?? 'submit') === 'submit'  ? 'selected' : '' }}>@lang('evaluation.form.fields.job_perf_count_on_submit')</option>
                <option value="approve" {{ old('settings.job_perf_count_on', $f?->job_perf_settings['count_on'] ?? 'submit') === 'approve' ? 'selected' : '' }}>@lang('evaluation.form.fields.job_perf_count_on_approve')</option>
            </select>
        </div>
        <div class="col-md-4 col-12 mb-3">
            <label class="form-label">@lang('evaluation.form.fields.job_perf_weight')</label>
            <input type="number" name="settings[job_perf_weight]" class="form-control"
                   value="{{ old('settings.job_perf_weight', $f?->job_perf_settings['weight'] ?? '') }}"
                   min="0" max="100" step="0.01" placeholder="1–100">
        </div>
    </div>
</div>

<div class="col-12 mb-3 mt-2">
    <label class="form-label">@lang('evaluation.form.fields.internal_notes')</label>
    <textarea name="internal_notes" rows="2" class="form-control">{{ $val('internal_notes') }}</textarea>
</div>

<div class="d-flex gap-2 flex-wrap mt-2">
    <button type="submit" name="after" value="stay" class="btn btn-primary"><i class="la la-save"></i> @lang('evaluation.form.actions.save')</button>
    <button type="submit" name="after" value="items" class="btn btn-outline-primary"><i class="la la-list-ol"></i> @lang('evaluation.form.actions.save_continue')</button>
    <a href="{{ route('admin.evaluations.index') }}" class="btn btn-outline-secondary">@lang('evaluation.form.actions.back')</a>
</div>

@push('scripts')
<script>
jQuery(function ($) {
    var T = { levelN: @json(__('evaluation.form.fields.level_n', ['n' => '__N__'])) };
    var $type = $('#ev-type'), $countWrap = $('#ev-levels-count-wrap'), $count = $('#ev-levels-count');
    var $block = $('#ev-levels-block'), $list = $('#ev-levels-list'), $note = $('#ev-checklist-note');
    var $pctNote = $('#ev-percentage-note');

    // Only rubric & rating_scale use a levels configuration. Checklist and
    // percentage have no levels (percentage: the evaluator types a 0–100 value).
    function usesLevels() { var t = $type.val(); return t === 'rubric' || t === 'rating_scale'; }

    function renderLevels() {
        var n = Math.max(2, Math.min(10, parseInt($count.val(), 10) || 4));
        var $rows = $list.children();
        $rows.slice(n).remove();
        for (var i = $rows.length; i < n; i++) {
            var $row = $rows.first().clone();
            $row.find('input').val('');
            $row.find('input[type="text"]').attr('placeholder', T.levelN.replace('__N__', i + 1));
            $list.append($row);
        }
    }

    function applyType() {
        var t = $type.val();
        $count.add($list.find('input')).prop('disabled', !usesLevels());
        if (usesLevels()) {
            $block.show(); $countWrap.show(); $note.hide(); $pctNote.hide();
            renderLevels();
        } else {
            $block.hide(); $countWrap.hide();
            $note.toggle(t === 'checklist');
            $pctNote.toggle(t === 'percentage');
        }
    }

    $type.on('change', applyType);
    $count.on('input change', function () { if (usesLevels()) renderLevels(); });
    applyType();

    // Job-performance settings panel toggle.
    var $jpCheck  = $('#set-links_to_job_performance');
    var $jpPanel  = $('#job-perf-settings');
    function applyJobPerf() { $jpPanel.toggle($jpCheck.is(':checked')); }
    $jpCheck.on('change', applyJobPerf);
    applyJobPerf();

    // Quick-fill dates from a chosen duration. Additive: admin can still edit
    // either picker afterwards; "مخصّص" (empty) leaves both untouched.
    var $dur = $('#ev-duration'), $start = $('#ev-start-date'), $close = $('#ev-close-date');
    // Local Y-m-d — avoid toISOString()'s UTC shift (would land a day early in +TZ).
    function iso(d) {
        var m = String(d.getMonth() + 1).padStart(2, '0'), day = String(d.getDate()).padStart(2, '0');
        return d.getFullYear() + '-' + m + '-' + day;
    }
    $dur.on('change', function () {
        var mode = $dur.val();
        if (!mode) return; // مخصّص — leave dates as-is
        if (mode === 'year') {
            var ays = $dur.data('ay-start'), aye = $dur.data('ay-end');
            if (ays && aye) { $start.val(ays); $close.val(aye); return; }
        }
        var base = $start.val() ? new Date($start.val() + 'T00:00:00') : new Date();
        if (!$start.val()) $start.val(iso(base));
        var end = new Date(base);
        if (mode === 'week') end.setDate(end.getDate() + 7);
        else if (mode === 'month') end.setMonth(end.getMonth() + 1);
        else end.setFullYear(end.getFullYear() + 1); // year fallback
        $close.val(iso(end));
    });
});
</script>
@endpush
