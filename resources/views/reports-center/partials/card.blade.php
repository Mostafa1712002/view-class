@php
    $chip = match ($card['group']) {
        'student-attendance', 'teacher-attendance' => 'info',
        'learning', 'preparation' => 'eval',
        'platform' => 'teal',
        default => 'gold',
    };
@endphp
<div data-report-card="{{ $card['key'] }}">
    <article class="card h-100 mb-0">
        <div class="card-body">
            <div class="d-flex {{ $card['coming_soon'] ? 'flex-wrap' : 'flex-nowrap' }} justify-content-between align-items-center rc-gap">
                <span class="ic-chip ic-chip-{{ $chip }}"><x-svg-icon :name="$card['icon']" :size="19" /></span>
                @if($card['coming_soon'])
                    <div class="d-flex flex-wrap rc-gap">
                        <span class="badge ds-badge-warning">@lang('reports_center.tool')</span>
                        <span class="badge ds-badge-info">@lang('reports_center.coming')</span>
                    </div>
                @else
                    @include('reports-center.partials.pin', ['showLabel' => false])
                @endif
            </div>
            <h6 class="mb-0">
                @if($card['coming_soon'])
                    {{ $card['title'] }}
                @else
                    <a class="stretched-link" href="{{ route('admin.reports-center.show', [$audience, $card['key']]) }}">{{ $card['title'] }}</a>
                @endif
            </h6>
            <p class="text-muted mb-0">{{ $card['description'] }}</p>
        </div>
    </article>
</div>
