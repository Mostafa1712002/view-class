<div class="card mb-3">
    <div class="card-body">
        <form id="rc-filter-form" class="form-row align-items-end" data-report-filters>
            @foreach($filters as $key => $field)
                @unless(($field['advanced'] ?? false) || ($field['disclosure'] ?? false))
                    @include('reports-center.partials.filter-field')
                @endunless
            @endforeach
            <div class="col-12 col-sm-auto mb-2 rc-submit">
                <button class="btn btn-primary" type="submit"><x-svg-icon name="search" :size="16" /> @lang('reports_center.run')</button>
            </div>
            @foreach($filters as $key => $field)
                @if(($field['disclosure'] ?? false) && count($options[$key] ?? []) > 1)
                    <details class="col-12 rc-advanced" data-except='@json($field["except"] ?? [])'>
                        <summary class="btn btn-link px-0">{{ __('reports_center.'.$key) }}</summary>
                        <div class="form-row">
                            @include('reports-center.partials.filter-field')
                        </div>
                    </details>
                @endif
            @endforeach
            @if(collect($filters)->contains(fn ($field) => $field['advanced'] ?? false))
                <details class="col-12 rc-advanced">
                    <summary class="btn btn-link px-0">{{ __('reports_center.advanced_'.$audience) }}</summary>
                    <div class="form-row align-items-end">
                        @foreach($filters as $key => $field)
                            @if($field['advanced'] ?? false)
                                @include('reports-center.partials.filter-field')
                            @endif
                        @endforeach
                    </div>
                </details>
            @endif
        </form>
    </div>
</div>
