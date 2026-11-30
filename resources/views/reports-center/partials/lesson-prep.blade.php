<form id="rc-filter-form" data-report-filters data-lesson-prep>
    <div class="card mb-3">
        <div class="card-body">
            <div class="form-row">
                @include('reports-center.partials.filter-field', ['key' => 'school_ids', 'field' => $filters['school_ids']])
            </div>
        </div>
    </div>
    <fieldset class="mb-3 rc-prep-tabs" aria-label="{{ __('reports_center.prep_tabs') }}">
        <ul class="nav nav-pills rc-pills">
            @foreach(['daily', 'weekly', 'totals'] as $tab)
                <li class="nav-item">
                    <label class="nav-link mb-0 {{ $loop->first ? 'active' : '' }}">
                        <input type="radio" name="tab" value="{{ $tab }}" @checked($loop->first)>
                        <span class="d-block">{{ __("reports_center.prep_tab_$tab") }}</span>
                        <small class="d-block">{{ __("reports_center.prep_desc_$tab") }}</small>
                    </label>
                </li>
            @endforeach
        </ul>
    </fieldset>
    <div class="card mb-3" data-prep-totals hidden>
        <div class="card-body">
            <div class="form-row align-items-end">
                @include('reports-center.partials.filter-field', ['key' => 'period', 'field' => $filters['period']])
                <div class="col-12 col-sm-auto mb-2 rc-submit">
                    <button class="btn btn-primary" type="submit"><x-svg-icon name="search" :size="16" /> @lang('reports_center.run')</button>
                </div>
            </div>
        </div>
    </div>
    <input type="hidden" name="date" value="{{ today()->toDateString() }}" data-prep-date>
</form>
