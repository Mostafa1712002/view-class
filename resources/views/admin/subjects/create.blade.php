@extends('layouts.app')

@php($pageTitle = $pageTitle ?? __('sprint4.subjects.create_title'))

@section('title', $pageTitle)
@section('body_class','theme-light')

@section('content')
<div class="content-header row">
    <div class="content-header-left col-md-12 col-12 mb-2">
        <h2 class="content-header-title mb-0">{{ $pageTitle }}</h2>
        <div class="breadcrumb-wrapper">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('common.home')</a></li>
                <li class="breadcrumb-item"><a href="{{ route('admin.subjects.index') }}">@lang('sprint4.subjects.plural')</a></li>
                <li class="breadcrumb-item active">{{ $pageTitle }}</li>
            </ol>
        </div>
    </div>
</div>

<div class="content-body">
    <form action="{{ $formAction ?? route('admin.subjects.store') }}" method="POST">
        @isset($formMethod)
            @method($formMethod)
        @endisset
        @include('admin.subjects._form', ['isReady' => $isReady ?? false])
    </form>
</div>
@endsection
