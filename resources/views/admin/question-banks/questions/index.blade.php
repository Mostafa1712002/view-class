@extends('layouts.app')

@section('title', __('questions.page_title') . ' — ' . $bank->name_ar)
@section('body_class', 'theme-light')

@php
    $isRtl = app()->getLocale() === 'ar';
    $typesList = ['true_false','mcq','essay','matching','fill_blank','short'];
    $contentTypes = ['text','image','mixed'];
@endphp

@push('styles')
<style>
    /* ── filters ── */
    .q-filters .form-label { font-size: 12px; font-weight: 600; color: #475569; }
    .q-filters .custom-select, .q-filters .form-control { font-size: 14px; }

    /* ── table ── */
    .q-table td { vertical-align: middle; }
    .q-body-preview { max-width: 340px; color: #1e293b; line-height: 1.55; font-size: 13px; }
    .q-body-preview small { color: #64748b; }

    /* ── badges ── */
    .badge-type {
        background: rgba(212,175,55,.13); color: #7a5d12; font-weight: 600;
        border: 1px solid rgba(212,175,55,.35); padding: 5px 10px; border-radius: 999px;
        font-size: 11px; white-space: nowrap;
    }
    .badge-ctype {
        background: #e0f2fe; color: #075985; font-size: 11px;
        padding: 3px 8px; border-radius: 999px; white-space: nowrap;
    }
    .badge-diff-1 { background:#dcfce7; color:#166534; padding:4px 9px; border-radius:999px; font-size:11px; }
    .badge-diff-2 { background:#fef3c7; color:#92400e; padding:4px 9px; border-radius:999px; font-size:11px; }
    .badge-diff-3 { background:#fee2e2; color:#991b1b; padding:4px 9px; border-radius:999px; font-size:11px; }
    .badge-status-draft          { background:#e2e8f0; color:#475569; padding:4px 9px; border-radius:999px; font-size:11px; }
    .badge-status-pending_review { background:#fef3c7; color:#92400e; padding:4px 9px; border-radius:999px; font-size:11px; }
    .badge-status-approved       { background:#dcfce7; color:#166534; padding:4px 9px; border-radius:999px; font-size:11px; }
    .badge-status-rejected       { background:#fee2e2; color:#991b1b; padding:4px 9px; border-radius:999px; font-size:11px; }
    .badge-status-archived       { background:#fde68a; color:#78350f; padding:4px 9px; border-radius:999px; font-size:11px; }
    .badge-status-published      { background:#dcfce7; color:#166534; padding:4px 9px; border-radius:999px; font-size:11px; }
    .badge-vis-public  { background:#f0fdf4; color:#166534; border:1px solid #bbf7d0; font-size:11px; padding:3px 9px; border-radius:999px; }
    .badge-vis-private { background:#eff6ff; color:#1e40af; border:1px solid #bfdbfe; font-size:11px; padding:3px 9px; border-radius:999px; }
    .badge-bank-status { font-size:11px; padding:3px 9px; border-radius:999px; }

    /* ── bank header ── */
    .bank-header-card { border:1px solid #e2e8f0; border-radius:12px; padding:18px 22px; background:#fff; }
    .bank-header-card .bank-title { font-size:18px; font-weight:700; color:#0f172a; margin:0; }
    .bank-header-card .bank-meta { display:flex; flex-wrap:wrap; gap:10px; margin-top:10px; font-size:13px; color:#475569; }
    .bank-header-card .bank-meta span { display:inline-flex; align-items:center; gap:4px; }
    .bank-header-card .bank-actions { display:flex; flex-wrap:wrap; gap:8px; margin-top:14px; }
    .type-stat-chip {
        background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px;
        padding:4px 11px; font-size:12px; color:#374151; font-weight:500;
    }
    .type-stat-chip span { color:#2563eb; font-weight:700; }

    /* ── add-type menu ── */
    .add-type-menu .dropdown-item { padding: 10px 16px; font-size: 14px; }
    .q-actions .btn { padding: 4px 8px; }

    /* ── title row ── */
    .q-bank-title-row { display:flex; align-items:center; gap:14px; flex-wrap:wrap; }
    .q-bank-title-row .subj-chip {
        background:#f1f5f9; color:#0f172a; font-size:12px; padding:4px 10px; border-radius:999px;
    }

    /* ── empty & preview ── */
    .q-empty { padding:48px 16px; text-align:center; color:#64748b; }
    .q-empty .icon { font-size:42px; color:#cbd5e1; }
    .modal-preview .modal-body { background:#f8fafc; }
    .preview-card { background:#fff; padding:18px; border-radius:10px; border:1px solid #e2e8f0; }
    .preview-card .row-meta { display:flex; gap:14px; flex-wrap:wrap; margin-bottom:14px; font-size:13px; color:#475569; }
    .preview-card .row-meta b { color:#0f172a; }
    .preview-card .ans-list { margin:0; padding-{{ $isRtl ? 'right' : 'left' }}:0; list-style:none; }
    .preview-card .ans-list li { padding:8px 12px; background:#f8fafc; border-radius:8px; margin-bottom:6px; }
    .preview-card .ans-list li.correct { background:#dcfce7; color:#166534; font-weight:600; }
    .preview-card .pair-row { display:flex; gap:8px; align-items:center; margin-bottom:6px; }
    .preview-card .pair-row .col-cell { flex:1; padding:8px 12px; background:#f8fafc; border-radius:8px; }
    .preview-card .pair-row .arrow { color:#94a3b8; }

    /* ── thumb ── */
    .q-thumb { max-height:60px; max-width:90px; object-fit:contain; border-radius:4px; border:1px solid #e2e8f0; cursor:pointer; }
    .code-pill { font-size:12px; font-family:monospace; background:#f1f5f9; padding:2px 7px; border-radius:4px; color:#1e40af; font-weight:700; }

    /* ── full-image lightbox overlay ── */
    #imgLightbox {
        display:none; position:fixed; inset:0; background:rgba(0,0,0,.75);
        z-index:99999; align-items:center; justify-content:center; cursor:zoom-out;
    }
    #imgLightbox.active { display:flex; }
    #imgLightbox img { max-width:90vw; max-height:90vh; object-fit:contain; border-radius:8px; }

    @media (max-width: 640px) {
        .q-body-preview { max-width: 100%; }
        .q-filters .col-md-2 { margin-bottom: 8px; }
    }
</style>
@endpush

@section('content')
<div class="content-header row">
    <div class="content-header-left col-12 mb-2">
        <div class="q-bank-title-row">
            <h2 class="content-header-title mb-0">{{ $bank->name_ar }}</h2>
            @foreach($bank->subjects->take(1) as $s)
                <span class="subj-chip">{{ $s->name }}</span>
            @endforeach
        </div>
        <div class="breadcrumb-wrapper">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('questions.breadcrumb.home')</a></li>
                <li class="breadcrumb-item"><a href="{{ route('admin.question-banks.index') }}">@lang('questions.breadcrumb.banks')</a></li>
                <li class="breadcrumb-item active">@lang('questions.breadcrumb.questions')</li>
            </ol>
        </div>
    </div>
</div>

<div class="content-body">
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($showPlusStatus && session('warning'))
        <div class="alert alert-warning" role="alert">{{ session('warning') }}</div>
    @endif

    {{-- ══ Bank Header Card ══ --}}
    <div class="bank-header-card mb-3">
        <div class="d-flex flex-wrap align-items-start justify-content-between">
            <div>
                <h3 class="bank-title">
                    {{ $bank->name_ar }}
                    @if($bank->name_en && $bank->name_en !== $bank->name_ar)
                        <small class="text-muted font-weight-normal" style="font-size:14px;margin-{{ $isRtl ? 'right' : 'left' }}:6px;">{{ $bank->name_en }}</small>
                    @endif
                </h3>
                <div class="bank-meta mt-2">
                    {{-- Visibility --}}
                    <span>
                        <x-svg-icon name="eye-fill" :size="16" class="ic-info" />
                        <span class="badge badge-vis-{{ $bank->visibility }}">
                            @if($bank->visibility === 'public') @lang('question_banks.visibility_public') @else @lang('question_banks.visibility_private') @endif
                        </span>
                    </span>
                    {{-- Status --}}
                    <span>
                        <x-svg-icon name="circle-fill" :size="10" class="ic-muted" />
                        <span class="badge badge-bank-status badge-status-{{ $bank->status }}">
                            @lang('question_banks.status_' . $bank->status)
                        </span>
                    </span>
                    {{-- Grade --}}
                    @if($gradeLabel = $bank->gradeLabel())
                    <span>
                        <x-svg-icon name="mortarboard-fill" :size="16" class="ic-info" />
                        {{ $gradeLabel }}
                    </span>
                    @endif
                    @if($termLabel = $bank->termLabel())
                    <span>
                        <x-svg-icon name="calendar3" :size="16" class="ic-info" />
                        {{ $termLabel }}
                    </span>
                    @endif
                    {{-- Total questions --}}
                    <span>
                        <x-svg-icon name="question-circle-fill" :size="16" class="ic-eval" />
                        <strong>{{ $questions->total() }}</strong>&nbsp;@lang('questions.index_title')
                    </span>
                </div>
                {{-- Per-type chips --}}
                @if($typeCounts->isNotEmpty())
                <div class="d-flex flex-wrap mt-2">
                    @foreach($typeCounts as $tKey => $tCount)
                    <span class="type-stat-chip mr-2 mb-1">@lang('questions.types.'.$tKey): <span>{{ $tCount }}</span></span>
                    @endforeach
                </div>
                @endif
            </div>
            <div class="bank-actions">
                @if($canWrite && ! auth()->user()?->isTeacher())
                {{-- Add question dropdown --}}
                <div class="dropdown">
                    <button class="btn btn-primary btn-sm dropdown-toggle" data-toggle="dropdown" type="button">
                        <x-svg-icon name="plus-lg" :size="16" /> @lang('questions.add_btn')
                    </button>
                    <ul class="dropdown-menu add-type-menu">
                        @foreach($typesList as $t)
                            <li>
                                <a class="dropdown-item" href="{{ route('admin.question-banks.questions.create', $bank->id) }}?type={{ $t }}">
                                    @lang('questions.types.'.$t)
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>
                {{-- Import Excel --}}
                <a href="{{ route('admin.question-banks.questions.import.form', $bank->id) }}"
                   class="btn btn-success btn-sm">
                    <x-svg-icon name="file-earmark-excel-fill" :size="16" /> @lang('question_import.page_title')
                </a>
                {{-- Download template --}}
                <a href="{{ route('admin.question-banks.questions.import.template', $bank->id) }}"
                   class="btn btn-outline-secondary btn-sm">
                    <x-svg-icon name="download" :size="16" /> @lang('question_import.download_template')
                </a>
                @endif
                {{-- Back to banks --}}
                <a href="{{ route('admin.question-banks.index') }}"
                   class="btn btn-outline-secondary btn-sm">
                    @if($isRtl)<x-svg-icon name="arrow-right" :size="16" />@else<x-svg-icon name="arrow-left" :size="16" />@endif @lang('questions.form.back')
                </a>
            </div>
        </div>
    </div>

    {{-- ══ Enhanced Filters Card ══ --}}
    <div class="card mb-2">
        <div class="card-body py-2">
            <form action="{{ route('admin.question-banks.questions.index', $bank->id) }}" method="GET" class="q-filters">
                <div class="form-row align-items-end">
                    {{-- Text search --}}
                    <div class="col-xl-3 col-md-4 col-6 mb-2">
                        <label class="form-label">@lang('questions.filters.search')</label>
                        <input type="search" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="@lang('questions.filters.search')">
                    </div>
                    {{-- Code search --}}
                    <div class="col-xl-3 col-md-4 col-6 mb-2">
                        <label class="form-label">@lang('questions.filters.code')</label>
                        <input type="search" name="code" value="{{ request('code') }}" class="form-control form-control-sm" placeholder="Q-001">
                    </div>
                    <div class="col-xl-3 col-md-4 col-12 mb-2">
                        <label class="form-label" for="filter-week">@lang('questions.filters.week')</label>
                        <select name="{{ $weekField }}" id="filter-week" class="custom-select custom-select-sm">
                            <option value="">@lang('questions.filters.all')</option>
                            @foreach($weeks as $item)
                                <option value="{{ $item->id }}" @selected((string) request($weekField) === (string) $item->id)>{{ $item->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if(config('awwal_plus.sync'))
                        <div class="col-xl-3 col-md-4 col-12 mb-2">
                            <label class="form-label" for="filter-skill">@lang('questions.filters.skill')</label>
                            <select name="skill_id" id="filter-skill" class="custom-select custom-select-sm">
                                <option value="">@lang('questions.filters.all')</option>
                                @foreach($skills as $skill)
                                    <option value="{{ $skill->id }}" @selected((string) request('skill_id') === (string) $skill->id)>{{ $skill->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @else
                        @include('admin.question-banks.questions._skill_select', [
                            'weekId' => 'filter-week',
                            'skillId' => 'filter-skill',
                            'selectedWeek' => request($weekField),
                            'selectedSkill' => request('skill_id'),
                            'columnClass' => 'col-xl-3 col-md-4 col-12 mb-2',
                            'selectClass' => 'custom-select-sm',
                            'label' => __('questions.filters.skill'),
                            'placeholder' => __('questions.filters.all'),
                        ])
                    @endif
                    {{-- Difficulty --}}
                    <div class="col-xl-3 col-md-4 col-6 mb-2">
                        <label class="form-label">@lang('questions.filters.difficulty')</label>
                        <select name="difficulty" class="custom-select custom-select-sm">
                            <option value="">@lang('questions.filters.all')</option>
                            @foreach([1,2,3] as $d)
                                <option value="{{ $d }}" {{ (string)request('difficulty') === (string)$d ? 'selected' : '' }}>@lang('questions.difficulty.'.$d)</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- Type --}}
                    <div class="col-xl-3 col-md-4 col-6 mb-2">
                        <label class="form-label">@lang('questions.filters.type')</label>
                        <select name="type" class="custom-select custom-select-sm">
                            <option value="">@lang('questions.filters.all')</option>
                            @foreach($typesList as $t)
                                <option value="{{ $t }}" {{ request('type') === $t ? 'selected' : '' }}>@lang('questions.types.'.$t)</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- Content type --}}
                    <div class="col-xl-3 col-md-4 col-6 mb-2">
                        <label class="form-label">@lang('questions.filters.content_type')</label>
                        <select name="content_type" class="custom-select custom-select-sm">
                            <option value="">@lang('questions.filters.all')</option>
                            @foreach($contentTypes as $ct)
                                <option value="{{ $ct }}" {{ request('content_type') === $ct ? 'selected' : '' }}>@lang('questions.content_type.'.$ct)</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- Status --}}
                    <div class="col-xl-3 col-md-4 col-6 mb-2">
                        <label class="form-label">@lang('questions.filters.status')</label>
                        <select name="status" class="custom-select custom-select-sm">
                            <option value="">@lang('questions.filters.all')</option>
                            @foreach(\App\Models\BankQuestion::STATUSES as $s)
                                <option value="{{ $s }}" {{ request('status') === $s ? 'selected' : '' }}>@lang('questions.status.'.$s)</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-xl-3 col-md-4 col-6 mb-2">
                        <label class="form-label" for="filter-created_by">@lang('questions.filters.creator')</label>
                        <select name="created_by" id="filter-created_by" class="custom-select custom-select-sm">
                            <option value="">@lang('questions.filters.all')</option>
                            @foreach($creators as $item)
                                <option value="{{ $item->id }}" @selected((string) request('created_by') === (string) $item->id)>{{ $item->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- Buttons --}}
                    <div class="col-xl-3 col-md-4 col-6 d-flex mb-2">
                        <button class="btn btn-primary btn-sm flex-fill mr-1"><x-svg-icon name="funnel-fill" :size="16" /> @lang('questions.filters.title')</button>
                        <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.question-banks.questions.index', $bank->id) }}" title="@lang('questions.filters.reset')"><x-svg-icon name="x-circle-fill" :size="16" /></a>
                    </div>
                </div>
            </form>
        </div>
    </div>

    {{-- ══ Questions Table Card ══ --}}
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap">
            <div class="text-muted small">
                {{ $questions->total() }} @lang('questions.index_title')
            </div>
        </div>

        @if(auth()->user()?->isSuperAdmin() && $promotionTargets->isEmpty())
            <p class="text-muted small px-3">@lang('question_banks.promote_no_dest')</p>
        @elseif(auth()->user()?->isSuperAdmin())
        <div class="d-flex align-items-center mb-2 flex-wrap" style="gap:.5rem;">
            <select id="qbPromoteDest" class="form-control" style="max-width:420px;" aria-label="@lang('question_banks.promote_pick_dest')">
                <option value="">@lang('question_banks.promote_pick_dest')</option>
                @foreach($promotionTargets as $t)
                    <option value="{{ $t->id }}">{{ implode(' - ', array_filter([
                        $t->name_ar,
                        $t->tier === 'owner' ? __('question_banks.scope_owner') : __('question_banks.visibility_'.$t->tier),
                        $t->tier === 'owner' ? null : $t->school?->name,
                        // Only needed when this bank has no grade or term to match on.
                        $bank->grade_level ? null : $t->gradeLabel(),
                        $bank->termLabel() ? null : $t->termLabel(),
                    ])) }}</option>
                @endforeach
            </select>
            <button type="button" class="btn btn-primary" onclick="qbPromoteSelected()">
                <i class="la la-arrow-up"></i> @lang('question_banks.promote_selected')
            </button>
        </div>
        <form id="qbPromoteForm" method="POST" action="{{ route('admin.question-banks.questions.copy', $bank->id) }}" style="display:none;">@csrf</form>
        <script>
        function qbPromoteSelected(){
            var dest=document.getElementById('qbPromoteDest').value;
            if(!dest){alert(@json(__('question_banks.promote_pick_dest')));return;}
            var ids=Array.prototype.slice.call(document.querySelectorAll('.q-row-check:checked')).map(function(c){return c.value;});
            if(!ids.length){alert(@json(__('question_banks.promote_none_selected')));return;}
            var f=document.getElementById('qbPromoteForm');
            f.querySelectorAll('input[name="question_ids[]"],input[name="destination_bank_id"]').forEach(function(e){e.remove();});
            ids.forEach(function(id){var i=document.createElement('input');i.type='hidden';i.name='question_ids[]';i.value=id;f.appendChild(i);});
            var d=document.createElement('input');d.type='hidden';d.name='destination_bank_id';d.value=dest;f.appendChild(d);
            f.submit();
        }
        </script>
        @endif
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 q-table">
                <thead class="thead-light">
                    <tr>
                        <th scope="col">@lang('questions.columns.select')</th>
                        <th scope="col">@lang('questions.columns.code')</th>
                        <th scope="col">@lang('questions.columns.body')</th>
                        <th scope="col">@lang('questions.columns.skill')</th>
                        <th scope="col">@lang('questions.columns.week')</th>
                        <th scope="col">@lang('questions.columns.difficulty')</th>
                        <th scope="col">@lang('questions.columns.points')</th>
                        <th scope="col">@lang('questions.columns.type')</th>
                        <th scope="col">@lang('questions.columns.content_type')</th>
                        <th scope="col">@lang('questions.columns.status')</th>
                        @if($showPlusStatus)
                            <th scope="col">@lang('question_banks.awwal_plus_sync.column')</th>
                        @endif
                        <th scope="col">@lang('questions.columns.creator')</th>
                        <th scope="col">@lang('questions.columns.created_at')</th>
                        <th scope="col">@lang('questions.columns.actions')</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($questions as $q)
                        @php
                            $ctype = $q->question_content_type ?? 'text';
                        @endphp
                        <tr>
                            {{-- Checkbox --}}
                            <td><input type="checkbox" class="q-row-check" aria-label="@lang('questions.columns.select')" value="{{ $q->id }}"></td>

                            {{-- Code --}}
                            <td>
                                @if($q->question_code)
                                    <span class="code-pill">{{ $q->question_code }}</span>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>

                            <td>
                                <div class="q-body-preview">
                                    @if($ctype !== 'text' && $q->attachment_path)
                                        <img src="{{ asset('storage/' . $q->attachment_path) }}" loading="lazy"
                                             class="q-thumb d-block mb-1" alt="" onclick="showImgLightbox(this.src)">
                                    @endif
                                    @if($ctype !== 'image')
                                        {{ \Illuminate\Support\Str::limit(strip_tags($q->body_ar ?? $q->body_en ?? ''), 140) }}
                                    @endif
                                </div>
                            </td>
                            <td>{{ $q->skill?->name ?? '—' }}</td>
                            <td>{{ $q->weekLabel() ?? '—' }}</td>

                            {{-- Difficulty --}}
                            <td>
                                @if($q->difficulty)
                                    <span class="badge badge-diff-{{ $q->difficulty }}">@lang('questions.difficulty.'.$q->difficulty)</span>
                                @else
                                    —
                                @endif
                            </td>

                            <td>{{ rtrim(rtrim(number_format((float)$q->points, 2), '0'), '.') }}</td>
                            <td><span class="badge badge-type">@lang('questions.types.'.$q->type)</span></td>
                            <td><span class="badge badge-ctype">@lang('questions.content_type.'.$ctype)</span></td>
                            <td><span class="badge badge-status-{{ $q->status }}">@lang('questions.status.'.$q->status)</span></td>
                            @if($showPlusStatus)
                                @php
                                    $plusBadge = match ($q->sync_status) {
                                        'linked', 'failed', 'deleted_in_plus', 'moved', 'deleted_here' => $q->sync_status,
                                        default => $q->status === \App\Models\BankQuestion::STATUS_ARCHIVED ? 'archived' : match (\App\Support\AwwalPlus\AwwalPlusQuestionSync::localOnlyReason($q)) {
                                            'unsupported_type', 'passage', 'answer_image' => 'unsupported_type',
                                            'not_approved' => 'not_approved',
                                            default => 'pending',
                                        },
                                    };
                                    $plusColor = match ($plusBadge) {
                                        'linked' => 'success',
                                        'failed' => 'danger',
                                        default => 'secondary',
                                    };
                                @endphp
                                <td><span class="badge badge-{{ $plusColor }}" @if($plusBadge === 'failed') title="{{ $q->sync_error }}" @endif>@lang('question_banks.awwal_plus_sync.badges.'.$plusBadge)</span></td>
                            @endif

                            {{-- Creator --}}
                            <td>
                                <small class="text-muted">{{ optional($q->creator)->name ?? '—' }}</small>
                            </td>

                            {{-- Date --}}
                            <td>
                                <small>{{ $q->created_at?->format('Y-m-d') }}</small>
                            </td>

                            {{-- Actions --}}
                            <td class="q-actions">
                                <button type="button" class="btn btn-sm btn-outline-info preview-btn"
                                        title="@lang('questions.view_actions.preview')"
                                        data-toggle="modal" data-target="#previewModal"
                                        data-url="{{ route('admin.question-banks.questions.preview', [$bank->id, $q->id]) }}">
                                    <x-svg-icon name="eye-fill" :size="16" />
                                </button>
                                @if(! auth()->user()?->isTeacher() && $canModify($q))
                                <a class="btn btn-sm btn-outline-secondary"
                                   href="{{ route('admin.question-banks.questions.edit', [$bank->id, $q->id]) }}"
                                   title="@lang('questions.view_actions.edit')">
                                    <x-svg-icon name="pencil-square" :size="16" />
                                </a>
                                <form action="{{ route('admin.question-banks.questions.duplicate', [$bank->id, $q->id]) }}" method="POST" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-outline-primary" title="@lang('questions.view_actions.duplicate')">
                                        <x-svg-icon name="files" :size="16" />
                                    </button>
                                </form>
                                <form action="{{ route('admin.question-banks.questions.destroy', [$bank->id, $q->id]) }}" method="POST" class="d-inline js-delete-form">
                                    @csrf @method('DELETE')
                                    <button type="button" class="btn btn-sm btn-outline-danger js-delete-btn" title="@lang('questions.view_actions.delete')"
                                            data-confirm="@lang('questions.confirm.delete')">
                                        <x-svg-icon name="trash3-fill" :size="16" />
                                    </button>
                                </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $showPlusStatus ? 14 : 13 }}" class="q-empty">
                            <div class="icon"><x-svg-icon name="question-circle-fill" :size="48" class="ic-eval" /></div>
                            <div>@lang('questions.empty')</div>
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer">{{ $questions->links() }}</div>
    </div>
</div>

{{-- Full-image lightbox --}}
<div id="imgLightbox" onclick="this.classList.remove('active')">
    <img id="imgLightboxImg" src="" alt="">
</div>

<!-- Preview modal -->
<div class="modal fade modal-preview" id="previewModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">@lang('questions.preview_title')</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body" id="previewBody">
                <div class="text-center py-4 text-muted"><x-svg-icon name="arrow-repeat" :size="24" class="ic-muted" /></div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-outline-secondary btn-sm" data-dismiss="modal">@lang('questions.preview.close')</button>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
/* ── lightbox ── */
function showImgLightbox(src) {
    var lb = document.getElementById('imgLightbox');
    var img = document.getElementById('imgLightboxImg');
    if (!lb || !img) return;
    img.src = src;
    lb.classList.add('active');
}

/* ── preview modal ── */
document.addEventListener('DOMContentLoaded', function () {
    var modalEl = document.getElementById('previewModal');
    var body    = document.getElementById('previewBody');
    if (!modalEl || !body) return;

    function showLoader() {
        body.replaceChildren();
        var loader = document.createElement('div');
        loader.className = 'text-center py-4 text-muted';
        loader.innerHTML = '<div class="spinner-border spinner-border-sm" role="status" style="width:1.5rem;height:1.5rem;"><span class="sr-only">Loading...</span></div>';
        body.appendChild(loader);
    }

    function showError() {
        body.replaceChildren();
        var err = document.createElement('div');
        err.className = 'text-center text-danger py-4';
        err.textContent = '!';
        body.appendChild(err);
    }

    function loadPreview(url) {
        showLoader();
        fetch(url, { headers: { 'Accept': 'text/html' }, credentials: 'same-origin' })
            .then(function (r) { return r.text(); })
            .then(function (html) {
                var parser = new DOMParser();
                var doc = parser.parseFromString('<div>' + html + '</div>', 'text/html');
                var wrapper = doc.body.firstChild;
                body.replaceChildren();
                if (wrapper) {
                    while (wrapper.firstChild) { body.appendChild(wrapper.firstChild); }
                }
            })
            .catch(showError);
    }

    function openModal() {
        if (window.jQuery && jQuery(modalEl).modal) {
            jQuery(modalEl).modal('show');
        } else if (window.bootstrap && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        } else {
            modalEl.style.display = 'block';
            modalEl.classList.add('show');
        }
    }

    document.querySelectorAll('.preview-btn').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var url = btn.getAttribute('data-url');
            if (!url) return;
            loadPreview(url);
            openModal();
        });
    });

    /* ── SweetAlert delete confirms ── */
    document.querySelectorAll('.js-delete-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var msg  = btn.getAttribute('data-confirm') || 'تأكيد الحذف؟';
            var form = btn.closest('.js-delete-form');
            if (!form) return;
            if (window.vcConfirm) {
                window.vcConfirm({ title: msg }).then(function (r) {
                    if (r.isConfirmed) { form.submit(); }
                });
            } else if (confirm(msg)) {
                form.submit();
            }
        });
    });
});
</script>
@endpush
@endsection
