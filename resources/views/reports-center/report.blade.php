@extends('layouts.app')

@section('title', $card['title'])
@section('body_class', 'theme-light')
@include('reports-center.partials.assets')

@section('content')
<div class="rc rc-report" data-reports-center dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <header class="rc-surface rc-report-header">
        <div class="rc-report-heading">
            <a class="rc-button rc-back" href="{{ route('admin.reports-center.landing', $audience) }}"
               title="{{ __('reports_center.back') }}" aria-label="{{ __('reports_center.back') }}">
                <x-svg-icon :name="app()->getLocale() === 'ar' ? 'arrow-right' : 'arrow-left'" :size="18" />
            </a>
            <div>
                <div class="rc-title-line">
                    <h1>{{ $card['title'] }}</h1>
                    @include('reports-center.partials.pin', ['showLabel' => true])
                </div>
                <p class="rc-muted">{{ $card['description'] }}</p>
            </div>
        </div>
        <div class="rc-siblings">
            <span class="rc-muted">{{ $group['label'] }}</span>
            <nav aria-label="{{ $group['label'] }}">
                @foreach($group['cards'] as $sibling)
                    @if($sibling['coming_soon'])
                        <span class="rc-chip" aria-disabled="true">{{ $sibling['title'] }} · @lang('reports_center.coming')</span>
                    @else
                        <a class="rc-chip" @if($sibling['key'] === $report) aria-current="page" @endif
                           href="{{ route('admin.reports-center.show', [$audience, $sibling['key']]) }}">{{ $sibling['title'] }}</a>
                    @endif
                @endforeach
            </nav>
        </div>
    </header>
    <p class="rc-error" data-pin-error role="status" hidden></p>
    @if($card['ready'])
        @if($audience === 'students' && $report === 'absence-list')
            <p class="rc-note"><x-svg-icon name="info-circle" /> @lang('reports_center.absence_list_info')</p>
            <p class="rc-note"><x-svg-icon name="calendar-week" /> @lang('reports_center.absence_list_no_date')</p>
        @endif
        @if($audience === 'teachers' && $report === 'lesson-prep')
            @include('reports-center.partials.lesson-prep')
        @else
            @include('reports-center.partials.filters')
        @endif
        @foreach($filters as $field)
            @if($field['kind'] === 'rerun')
                <button class="rc-button rc-rerun" data-report-rerun type="submit" form="rc-filter-form">
                    {{ __('reports_center.'.$field['label']) }}
                </button>
            @elseif($field['kind'] === 'picker')
                <label class="rc-check">
                    <input type="checkbox" data-picker-toggle> {{ __('reports_center.'.$field['label']) }}
                </label>
                <div class="rc-surface rc-picker" data-report-picker hidden></div>
            @endif
        @endforeach
        <p class="rc-error" data-report-error role="status" hidden></p>
        <p class="rc-surface rc-empty" data-report-status role="status">@lang('reports_center.before_run')</p>
        <div data-report-results></div>
        <div data-report-drills></div>
        @if(($audience === 'students' || $report === 'lesson-prep') && auth()->user()->canDo('attendance.notify_parent'))
            @include('reports-center.partials.message-dialog')
        @endif
    @else
        <p class="rc-surface rc-empty">@lang('reports_center.pending')</p>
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
