@extends('layouts.app')

@section('title', __('reports_center.'.$audience))
@section('body_class', 'theme-light')
@include('reports-center.partials.assets')

@section('content')
<div class="rc rc-landing" data-reports-center dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <div class="content-header row">
        <div class="content-header-left col-12 mb-2">
            <h2 class="content-header-title mb-0">{{ __('reports_center.'.$audience) }}</h2>
            <nav aria-label="{{ __('reports_center.center') }}">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('reports_center.home')</a></li>
                    <li class="breadcrumb-item">@lang('reports_center.center')</li>
                    <li class="breadcrumb-item active" aria-current="page">{{ __('reports_center.'.$audience) }}</li>
                </ol>
            </nav>
        </div>
    </div>
    <div class="content-body">
        <p class="text-muted">{{ __('reports_center.landing_description', ['count' => $count, 'groups' => count($groups)]) }}</p>
        <nav aria-label="{{ __('reports_center.center') }}">
            <ul class="nav nav-tabs mb-3">
                @foreach(['students', 'teachers'] as $tab)
                    <li class="nav-item">
                        <a class="nav-link {{ $tab === $audience ? 'active' : '' }}" href="{{ route('admin.reports-center.landing', $tab) }}"
                           @if($tab === $audience) aria-current="page" @endif>{{ __('reports_center.'.$tab) }}</a>
                    </li>
                @endforeach
            </ul>
        </nav>
        <ul class="nav nav-pills rc-pills mb-3">
            <li class="nav-item">
                <button type="button" class="btn nav-link active" data-group-filter="all" aria-pressed="true">@lang('reports_center.all') · {{ $count }}</button>
            </li>
            @foreach($groups as $key => $group)
                <li class="nav-item">
                    <button type="button" class="btn nav-link" data-group-filter="{{ $key }}" aria-pressed="false">
                        {{ $group['label'] }} · {{ count($group['cards']) }}
                    </button>
                </li>
            @endforeach
        </ul>
        <section class="card mb-3">
            <div class="card-header d-flex align-items-center rc-gap">
                <h5 class="mb-0"><x-svg-icon name="pin-angle" :size="16" /> @lang('reports_center.pinned')</h5>
                <span class="badge ds-badge-gold" data-pin-count>0</span>
            </div>
            <div class="card-body">
                <div class="ds-empty py-3" data-pins-empty>
                    <div class="ds-empty-icon"><x-svg-icon name="pin-angle" :size="32" /></div>
                    <div class="ds-empty-title">@lang('reports_center.pins_empty_title')</div>
                    <div class="ds-empty-desc mb-0">@lang('reports_center.pins_empty')</div>
                </div>
                <div class="rc-card-grid" data-pinned-cards hidden></div>
            </div>
        </section>
        <div class="text-danger"><small data-pin-error role="status" hidden></small></div>
        @foreach($groups as $key => $group)
            @php
                $cards = $group['cards'];
                $groupCount = isset($cards['certificates'])
                    ? __('reports_center.'.(count($cards) === 2 ? 'one_tool' : 'two_and_tool'))
                    : trans_choice('reports_center.group_count', count($cards));
            @endphp
            <section class="card mb-3" data-report-group="{{ $key }}">
                <div class="card-header d-flex align-items-center rc-gap">
                    <h5 class="mb-0">{{ $group['label'] }}</h5>
                    <span class="badge ds-badge-gold">{{ $groupCount }}</span>
                </div>
                <div class="card-body">
                    <div class="rc-card-grid">
                        @foreach($cards as $card)
                            @include('reports-center.partials.card')
                        @endforeach
                    </div>
                </div>
            </section>
        @endforeach
    </div>
    @include('reports-center.partials.config', ['config' => []])
</div>
@endsection
