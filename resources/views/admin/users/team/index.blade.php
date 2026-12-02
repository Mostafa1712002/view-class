@extends('layouts.app')

@section('title', __('users.team_title'))
@section('body_class', 'theme-light')

@php
    $tabLabels = [
        'teachers' => __('users.team_tab_teachers'),
        'admins' => __('users.team_tab_admins'),
        'job-titles' => __('users.team_tab_job_titles'),
        'roles' => __('users.team_tab_roles'),
    ];
@endphp

@push('styles')
<style>
    .team-tabs { display: flex; gap: .35rem; border-bottom: 1px solid #e5e7eb; margin-bottom: 1.25rem; flex-wrap: wrap; }
    .team-tabs a {
        padding: .6rem 1.1rem; font-weight: 600; font-size: .92rem; color: #64748b;
        border-bottom: 2px solid transparent; margin-bottom: -1px; text-decoration: none;
    }
    .team-tabs a:hover { color: #0f172a; }
    .team-tabs a.active { color: var(--gold-500); border-bottom-color: var(--gold-400); }
    .team-hint { color: #64748b; font-size: .85rem; margin-bottom: .85rem; }
</style>
@endpush

@section('content')
<div class="content-header">
    <h2 class="content-header-title">@lang('users.team_title')</h2>
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('common.home')</a></li>
        <li class="breadcrumb-item active">@lang('users.team_title')</li>
    </ol>
</div>

<div class="content-body">
    @if(session('status') && $tab !== 'job-titles')
        <div class="alert alert-success" role="alert">{{ session('status') }}</div>
    @endif

    <nav class="team-tabs">
        @foreach($tabs as $t)
            <a href="{{ route('admin.users.team.index', ['tab' => $t]) }}" @if($tab === $t) class="active" aria-current="page" @endif>{{ $tabLabels[$t] }}</a>
        @endforeach
    </nav>

    @if($tab === 'teachers')
        @include('admin.users.teachers._list')
    @elseif($tab === 'admins')
        @include('admin.users.admins._list')
    @elseif($tab === 'job-titles')
        @include('admin.users.job_titles._styles', ['isRtl' => app()->getLocale() === 'ar'])
        @include('admin.users.job_titles._panel')
    @else
        <div class="team-hint">@lang('users.team_roles_hint')</div>
        @include('admin.roles._list')
    @endif
</div>
@endsection
