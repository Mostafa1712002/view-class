<button type="button" class="rc-button rc-pin" data-pin="{{ $card['key'] }}" aria-pressed="false"
        aria-label="{{ __('reports_center.pin').' '.$card['title'] }}" data-report-title="{{ $card['title'] }}"
        title="{{ __('reports_center.pin') }}">
    <x-svg-icon name="pin-angle" :size="15" />
    @if($showLabel)<span data-pin-label>@lang('reports_center.pin')</span>@endif
</button>
