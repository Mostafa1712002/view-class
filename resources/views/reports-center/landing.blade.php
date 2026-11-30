@extends('layouts.app')

@section('title', __('reports_center.'.$audience))
@section('body_class', 'theme-light')
@include('reports-center.partials.assets')

@section('content')
<div class="rc rc-landing" data-reports-center dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <nav class="rc-breadcrumb" aria-label="{{ __('reports_center.center') }}">
        <a href="{{ route('dashboard') }}"><x-svg-icon name="house" :size="15" /> @lang('reports_center.home')</a>
        <span aria-hidden="true">/</span> <span>@lang('reports_center.center')</span>
        <span aria-hidden="true">/</span> <span aria-current="page">{{ __('reports_center.'.$audience) }}</span>
    </nav>
    <h1>{{ __('reports_center.'.$audience) }}</h1>
    <p class="rc-muted">{{ __('reports_center.landing_description', ['count' => $count, 'groups' => count($groups)]) }}</p>
    <nav class="rc-segments rc-audiences" aria-label="{{ __('reports_center.center') }}">
        @foreach(['students', 'teachers'] as $tab)
            <a href="{{ route('admin.reports-center.landing', $tab) }}" @if($tab === $audience) aria-current="page" @endif>{{ __('reports_center.'.$tab) }}</a>
        @endforeach
    </nav>
    <div class="rc-group-filters">
        <button type="button" class="rc-chip" data-group-filter="all" aria-pressed="true">@lang('reports_center.all') · {{ $count }}</button>
        @foreach($groups as $key => $group)
            <button type="button" class="rc-chip rc-accent-{{ $key }}" data-group-filter="{{ $key }}" aria-pressed="false">
                <span class="rc-dot"></span> {{ $group['label'] }} · {{ count($group['cards']) }}
            </button>
        @endforeach
    </div>
    <section class="rc-surface rc-pinned">
        <h2><x-svg-icon name="pin-angle" :size="16" /> @lang('reports_center.pinned')</h2>
        <p class="rc-muted" data-pins-empty>@lang('reports_center.pins_empty')</p>
        <div class="rc-card-grid" data-pinned-cards hidden></div>
    </section>
    <p class="rc-error" data-pin-error role="status" hidden></p>
    @foreach($groups as $key => $group)
        @php
            $cards = $group['cards'];
            $groupCount = isset($cards['certificates'])
                ? __('reports_center.'.(count($cards) === 2 ? 'one_tool' : 'two_and_tool'))
                : trans_choice('reports_center.group_count', count($cards));
        @endphp
        <section class="rc-report-group rc-accent-{{ $key }}" data-report-group="{{ $key }}">
            <h2>{{ $group['label'] }} <span>{{ $groupCount }}</span></h2>
            <div class="rc-card-grid">
                @foreach($cards as $card)
                    @include('reports-center.partials.card')
                @endforeach
            </div>
        </section>
    @endforeach
    @include('reports-center.partials.config', ['config' => []])
</div>
@endsection
