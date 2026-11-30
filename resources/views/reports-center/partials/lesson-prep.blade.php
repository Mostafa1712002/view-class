<form id="rc-filter-form" data-report-filters data-lesson-prep>
    <div class="rc-surface rc-filter-card rc-filter-inner">
        @include('reports-center.partials.filter-field', ['key' => 'school_ids', 'field' => $filters['school_ids']])
    </div>
    <fieldset class="rc-prep-tabs" aria-label="{{ __('reports_center.prep_tabs') }}">
        @foreach(['daily', 'weekly', 'totals'] as $tab)
            <label>
                <input type="radio" name="tab" value="{{ $tab }}" @checked($loop->first)>
                <span><strong>{{ __("reports_center.prep_tab_$tab") }}</strong><small>{{ __("reports_center.prep_desc_$tab") }}</small></span>
            </label>
        @endforeach
    </fieldset>
    <div class="rc-surface rc-filter-card rc-filter-inner" data-prep-totals hidden>
        <div class="rc-filter-row">
            @include('reports-center.partials.filter-field', ['key' => 'period', 'field' => $filters['period']])
        </div>
        <button class="rc-button rc-primary rc-run" type="submit"><x-svg-icon name="search" :size="16" /> @lang('reports_center.run')</button>
    </div>
    <input type="hidden" name="date" value="{{ today()->toDateString() }}" data-prep-date>
</form>
