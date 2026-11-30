<form id="rc-filter-form" class="rc-surface rc-filter-card" data-report-filters>
    <div class="rc-filter-inner">
        <div class="rc-filter-row">
            @foreach($filters as $key => $field)
                @unless(($field['advanced'] ?? false) || ($field['disclosure'] ?? false))
                    @include('reports-center.partials.filter-field')
                @endunless
            @endforeach
        </div>
        <button class="rc-button rc-primary rc-run" type="submit"><x-svg-icon name="search" :size="16" /> @lang('reports_center.run')</button>
        @foreach($filters as $key => $field)
            @if(($field['disclosure'] ?? false) && count($options[$key] ?? []) > 1)
                <details class="rc-advanced" data-except='@json($field["except"] ?? [])'>
                    <summary>{{ __('reports_center.'.$key) }}</summary>
                    @include('reports-center.partials.filter-field')
                </details>
            @endif
        @endforeach
        @if(collect($filters)->contains(fn ($field) => $field['advanced'] ?? false))
            <details class="rc-advanced">
                <summary>{{ __('reports_center.advanced_'.$audience) }}</summary>
                <div class="rc-filter-row">
                    @foreach($filters as $key => $field)
                        @if($field['advanced'] ?? false)
                            @include('reports-center.partials.filter-field')
                        @endif
                    @endforeach
                </div>
            </details>
        @endif
    </div>
</form>
