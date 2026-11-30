<article class="rc-report-card rc-accent-{{ $card['group'] }}{{ $card['coming_soon'] ? ' rc-coming' : '' }}" data-report-card="{{ $card['key'] }}">
    <div class="rc-card-tools">
        <span class="rc-card-icon"><x-svg-icon :name="$card['icon']" :size="19" /></span>
        @if($card['coming_soon'])
            <span class="rc-card-tags"><span>@lang('reports_center.tool')</span><span>@lang('reports_center.coming')</span></span>
        @else
            @include('reports-center.partials.pin', ['showLabel' => false])
        @endif
    </div>
    <h3>
        @if($card['coming_soon'])
            {{ $card['title'] }}
        @else
            <a href="{{ route('admin.reports-center.show', [$audience, $card['key']]) }}">{{ $card['title'] }}</a>
        @endif
    </h3>
    <p>{{ $card['description'] }}</p>
</article>
