@extends('layouts.app')

@section('title', $card['title'])
@section('body_class', 'theme-light')
@include('reports-center.partials.assets')

@section('content')
<div class="rc rc-report" data-reports-center dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <div class="content-header row rc-report-header mb-3">
        <div class="content-header-left col-12 px-0">
            <div class="d-flex flex-wrap align-items-center rc-gap">
                <div class="d-flex flex-wrap align-items-center rc-gap">
                    <h2 class="content-header-title mb-0">{{ $card['title'] }}</h2>
                    @include('reports-center.partials.pin', ['showLabel' => true])
                </div>
                <a class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center rc-gap rc-back" href="{{ route('admin.reports-center.landing', $audience) }}"
                   title="{{ __('reports_center.back') }}" aria-label="{{ __('reports_center.back') }}">
                    <x-svg-icon :name="app()->getLocale() === 'ar' ? 'arrow-right' : 'arrow-left'" :size="18" />
                    @lang('reports_center.back')
                </a>
            </div>
            <nav aria-label="{{ __('reports_center.center') }}">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('reports_center.home')</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('admin.reports-center.landing', $audience) }}">@lang('reports_center.center')</a></li>
                    <li class="breadcrumb-item active" aria-current="page">{{ $card['title'] }}</li>
                </ol>
            </nav>
            <p class="text-muted mb-0">{{ $card['description'] }}</p>
        </div>
    </div>
    <div class="content-body">
        <nav aria-label="{{ $group['label'] }}" class="rc-siblings d-flex flex-wrap align-items-center rc-gap mb-3">
            <span class="small text-muted">{{ $group['label'] }}</span>
            <ul class="nav nav-pills rc-pills mb-0">
                @foreach($group['cards'] as $sibling)
                    <li class="nav-item">
                        @if($sibling['coming_soon'])
                            <span class="nav-link disabled" aria-disabled="true">{{ $sibling['title'] }} · @lang('reports_center.coming')</span>
                        @else
                            <a class="nav-link {{ $sibling['key'] === $report ? 'active' : '' }}"
                               @if($sibling['key'] === $report) aria-current="page" @endif
                               href="{{ route('admin.reports-center.show', [$audience, $sibling['key']]) }}">{{ $sibling['title'] }}</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </nav>
        <div class="text-danger"><small data-pin-error role="status" hidden></small></div>
        @if($card['ready'])
            @if($audience === 'students' && $report === 'absence-list')
                <p class="rc-note"><x-svg-icon name="info-circle" /> @lang('reports_center.absence_list_info')</p>
                <p class="rc-note mb-3"><x-svg-icon name="calendar-week" /> @lang('reports_center.absence_list_no_date')</p>
            @endif
            @if($audience === 'teachers' && $report === 'lesson-prep')
                @include('reports-center.partials.lesson-prep')
            @else
                @include('reports-center.partials.filters')
            @endif
            @foreach($filters as $field)
                @if($field['kind'] === 'rerun')
                    <button class="btn btn-primary mb-3" data-report-rerun type="submit" form="rc-filter-form">
                        {{ __('reports_center.'.$field['label']) }}
                    </button>
                @elseif($field['kind'] === 'picker')
                    <label class="d-flex align-items-center rc-gap mb-3">
                        <input type="checkbox" data-picker-toggle> {{ __('reports_center.'.$field['label']) }}
                    </label>
                    <div class="rc-picker" data-report-picker hidden></div>
                @endif
            @endforeach
            <div class="text-danger"><small data-report-error role="status" hidden></small></div>
            @include('reports-center.partials.empty', [
                'isStatus' => true,
                'icon' => 'clipboard-data',
                'title' => __('reports_center.before_run'),
                'description' => __('reports_center.before_run_description'),
            ])
            <div data-report-results></div>
            <div data-report-drills></div>
        @else
            @include('reports-center.partials.empty', [
                'icon' => 'clock',
                'title' => __('reports_center.pending'),
                'description' => $card['description'],
            ])
        @endif
    </div>
    @if($card['ready'] && ($audience === 'students' || $report === 'lesson-prep') && auth()->user()->canDo('attendance.notify_parent'))
        @include('reports-center.partials.message-dialog')
    @endif
    @include('reports-center.partials.config', ['config' => $card['ready'] ? [
        'report' => $report,
        'pickerField' => $audience === 'teachers' ? 'teacher_ids' : 'student_ids',
        'title' => $card['title'],
        'layoutKey' => 'rc.layout.'.$audience.'.'.$report,
        'dataUrl' => route('admin.reports-center.data', [$audience, $report]),
        'pickerUrl' => collect($filters)->contains(fn ($field) => $field['kind'] === 'picker')
            ? route('admin.reports-center.picker', [$audience, $report]) : null,
        'drillUrl' => route('admin.reports-center.drill', [$audience, $report, '__drill__']),
        'previewUrl' => route('admin.reports-center.messages.preview'),
        'sendUrl' => route('admin.reports-center.messages.send'),
        'csrf' => csrf_token(),
    ] : ['csrf' => csrf_token()]])
</div>
@endsection
