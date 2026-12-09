@extends('layouts.app')

@section('title', 'المهارات')
@section('body_class', 'theme-light')

@php
    $user = auth()->user();
    $platform = (bool) config('awwal_plus.sync');
    $canManage = $platform && $user->isSuperAdmin();
    $canCreate = $platform ? $canManage : $user->canDo('skills.create');
    $canEdit   = $platform ? $canManage : $user->canDo('skills.edit');
    $canDelete = $platform ? $canManage : $user->canDo('skills.delete');
    $canImport = $platform ? $canManage : $user->canDo('skills.import');
    $showDeletions = $filters['plus_deletions'] ?? false;
    $fixed = $platform || \App\Support\FixedTermWeek::enabled();
@endphp

@section('content')
<div class="content-header row">
    <div class="content-header-left col-12 mb-2">
        <h2 class="content-header-title mb-0">المهارات</h2>
        <div class="breadcrumb-wrapper"><ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">الرئيسية</a></li>
            <li class="breadcrumb-item active">المهارات</li>
        </ol></div>
    </div>
</div>

<div class="content-body">
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert alert-warning">{{ session('error') }}</div>@endif
    @if($platform && session('warning'))
        <div class="alert alert-warning" role="alert">{{ session('warning') }}</div>
    @endif

    @if($platform && ! $canManage)
        <p class="small text-muted mb-2">المهارات تُدار من إدارة المنصة وتظهر هنا للاطلاع فقط</p>
    @else
    <div class="card mb-2"><div class="card-body py-2 d-flex flex-wrap">
        @if($canCreate)
            <a href="{{ route('admin.qb.skills.create') }}" class="btn btn-warning btn-sm mr-2"><x-svg-icon name="plus-circle-fill" :size="15" /> إضافة مهارة</a>
        @endif
        @if($canImport)
            <a href="{{ route('admin.qb.skills.import.index') }}" class="btn btn-outline-success btn-sm"><x-svg-icon name="file-earmark-excel-fill" :size="15" /> استيراد Excel</a>
        @endif
        @if($canManage)
            <form method="POST" action="{{ route('admin.qb.skills.sync') }}" class="ml-2">
                @csrf
                <button type="submit" class="btn btn-outline-primary btn-sm">@lang('sprint4.subjects.plus.sync_now')</button>
            </form>
        @endif
    </div></div>
    @endif

    @if($platform)
        <p class="small text-muted mb-2">
            {{ __('sprint4.subjects.plus.last_sync', ['time' => $lastSync['time'] ?? __('sprint4.subjects.plus.never')]) }}
            @if($lastSync)
                <span class="d-block">{{ __('sprint4.skills.plus.summary', \Illuminate\Support\Arr::except($lastSync, 'issues')) }}</span>
                <span class="d-block">{{ __('sprint4.skills.plus.issues', $lastSync['issues']) }}</span>
            @endif
        </p>
    @endif

    <div class="card mb-2"><div class="card-body py-3">
        <form method="GET" class="form-row">
            <div class="col-md-2 mb-2">
                <label class="form-label" style="font-size:12px;font-weight:600;color:#475569;">بحث باسم المهارة</label>
                <input type="text" name="q" value="{{ $filters['q'] }}" class="form-control form-control-sm">
            </div>
            <div class="col-md-2 mb-2">
                <label for="skill-filter-subject" class="form-label" style="font-size:12px;font-weight:600;color:#475569;">المادة</label>
                <select name="subject_id" id="skill-filter-subject" class="form-control form-control-sm">
                    <option value="">الكل</option>
                    @foreach($subjects as $s)<option value="{{ $s->id }}" @selected((string)$filters['subject_id'] === (string)$s->id)>{{ $s->name }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2 mb-2">
                <label for="skill-filter-grade" class="form-label" style="font-size:12px;font-weight:600;color:#475569;">الصف الدراسي</label>
                <select name="grade_level" id="skill-filter-grade" class="form-control form-control-sm">
                    <option value="">الكل</option>
                    @foreach(($subjectGrades[$filters['subject_id'] ?? ''] ?? $grades) as $level => $label)
                        <option value="{{ $level }}" @selected((string)$filters['grade_level'] === (string)$level)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2 mb-2">
                <label class="form-label" style="font-size:12px;font-weight:600;color:#475569;">الفصل الدراسي</label>
                @if($fixed)
                    <select name="term_number" id="skill-filter-term" class="form-control form-control-sm">
                        <option value="">الكل</option>
                        @foreach($semesters as $number => $label)
                            <option value="{{ $number }}" @selected((string) $filters['term_number'] === (string) $number)>{{ $label }}</option>
                        @endforeach
                    </select>
                @else
                <select name="semester_id" id="skill-filter-term" class="form-control form-control-sm" data-weeks-url="{{ url('admin/qb/skills/terms/__ID__/weeks') }}">
                    <option value="">الكل</option>
                    @foreach($semesters as $t)<option value="{{ $t->id }}" @selected((string)$filters['semester_id'] === (string)$t->id)>{{ $t->name }}</option>@endforeach
                </select>
                @endif
            </div>
            <div class="col-md-2 mb-2">
                <label class="form-label" style="font-size:12px;font-weight:600;color:#475569;">الأسبوع</label>
                @if($fixed)
                    <select name="week_number" id="skill-filter-week" class="form-control form-control-sm">
                        <option value="">الكل</option>
                        @foreach($weeks as $number => $label)
                            <option value="{{ $number }}" @selected((string) $filters['week_number'] === (string) $number)>{{ $label }}</option>
                        @endforeach
                    </select>
                @else
                <select name="week_id" id="skill-filter-week" class="form-control form-control-sm">
                    <option value="">الكل</option>
                    @foreach($weeks as $w)<option value="{{ $w->id }}" @selected((string)$filters['week_id'] === (string)$w->id)>{{ $w->name }}</option>@endforeach
                </select>
                @endif
            </div>
            <div class="col-md-2 mb-2 d-flex align-items-end">
                <button type="submit" class="btn btn-primary btn-sm mr-2">تطبيق</button>
                <a href="{{ route('admin.qb.skills.index') }}" class="btn btn-outline-secondary btn-sm">تفريغ</a>
            </div>
            @if($canManage)
                <div class="col-12">
                    <label class="mb-0">
                        <input type="checkbox" name="plus_deletions" value="1" @checked($showDeletions)>
                        @lang('sprint4.skills.plus.show_deletions')
                    </label>
                </div>
            @endif
        </form>
    </div></div>

    <div class="card"><div class="card-body p-0">
        @if($skills->total() === 0)
            <div class="ds-empty">
                <div class="ds-empty-icon"><x-svg-icon name="inbox-fill" :size="34" /></div>
                <div class="ds-empty-title">لا توجد مهارات</div>
                @if(! $platform || $canManage)
                    <div class="ds-empty-desc">ابدأ بإضافة مهارة أو استيرادها من Excel.</div>
                @endif
            </div>
        @else
            <div class="table-responsive">
                <table class="table mb-0" style="font-size:13px;">
                    <thead><tr>
                        <th>#</th><th>اسم المهارة</th><th>المادة</th><th>الصف الدراسي</th><th>الفصل الدراسي</th>
                        <th>الأسبوع</th><th>الحالة</th>
                        @if($platform)
                            <th scope="col">@lang('sprint4.subjects.plus.title')</th>
                        @endif
                        @if(! $platform || ($canManage && ! $showDeletions))<th>العمليات</th>@endif
                    </tr></thead>
                    <tbody>
                        @foreach($skills as $sk)
                            <tr>
                                <td>{{ $skills->firstItem() + $loop->index }}</td>
                                <td>{{ $sk->name }}</td>
                                <td>{{ optional($sk->subject)->name ?? '—' }}</td>
                                @if($platform)
                                    <td>{{ implode('، ', array_map(fn ($grade) => $grades[$grade] ?? $grade, $sk->gradeLevels())) ?: '—' }}</td>
                                    <td>{{ \App\Support\FixedTermWeek::termLabel($sk->term_number) ?? '—' }}</td>
                                    <td>{{ implode('، ', array_map(fn ($week) => $weeks[$week] ?? $week, $sk->weekNumbers())) ?: '—' }}</td>
                                    <td>
                                        @if($sk->status === 'active')
                                            <span class="badge badge-success">نشط</span>
                                        @else
                                            <span class="badge badge-secondary">غير نشط</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($sk->sync_status === 'failed')
                                            <span class="badge badge-danger" title="{{ $sk->sync_error }}" tabindex="0">@lang('sprint4.subjects.plus.failed')</span>
                                        @elseif($sk->sync_status === 'kept_in_plus')
                                            <span class="badge badge-warning">@lang('sprint4.skills.plus.kept_in_plus')</span>
                                            <small class="d-block text-muted">{{ $sk->sync_error }}</small>
                                        @elseif($sk->sync_status === 'pending_delete')
                                            <span class="badge badge-warning">@lang('sprint4.skills.plus.pending_delete')</span>
                                            <small class="d-block text-muted">{{ $sk->sync_error }}</small>
                                        @elseif($sk->external_platform === 'awwal_plus' && $sk->external_id !== null)
                                            <span class="badge badge-success">@lang('sprint4.subjects.plus.linked')</span>
                                        @else
                                            <span class="badge badge-secondary">@lang('sprint4.subjects.plus.unsent')</span>
                                        @endif
                                    </td>
                                @else
                                    <td>{{ $grades[$sk->grade_level] ?? '—' }}</td>
                                    <td>{{ $sk->termLabel() ?? '—' }}</td>
                                    <td>{{ $sk->weekLabel() ?? '—' }}</td>
                                    <td>@if($sk->status==='active')<span class="badge bg-success">نشط</span>@else<span class="badge bg-secondary">غير نشط</span>@endif</td>
                                @endif
                                @if(! $platform || ($canManage && ! $showDeletions))
                                <td>
                                    <div class="d-flex flex-wrap">
                                        @if($canEdit)<a href="{{ route('admin.qb.skills.edit', $sk->id) }}" class="btn btn-sm btn-outline-primary" title="تعديل"><x-svg-icon name="pencil-fill" :size="14" /></a>@endif
                                        @if($canDelete)
                                            <form method="POST" action="{{ route('admin.qb.skills.destroy', $sk->id) }}" class="d-inline" onsubmit="return confirm('حذف المهارة؟')">
                                                @csrf @method('DELETE')
                                                <button class="btn btn-sm btn-outline-danger" title="حذف"><x-svg-icon name="trash-fill" :size="14" /></button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-3">{{ $skills->withQueryString()->links() }}</div>
        @endif
    </div></div>
</div>
@endsection

@push('scripts')
<script>
(function () {
    @unless($fixed)
    var term = document.getElementById('skill-filter-term'), week = document.getElementById('skill-filter-week');
    @endunless
    var grades = @json($grades), subjectGrades = @json($subjectGrades);
    $('#skill-filter-subject').on('change', function () {
        var grade = $('#skill-filter-grade');
        var selected = grade.val();
        grade.find('option:not(:first)').remove();
        $.each(subjectGrades[this.value] || grades, function (level, label) {
            grade.append(new Option(label, level, false, String(level) === selected));
        });
    });

    @unless($fixed)
    var requestId = 0;
    term.addEventListener('change', function () {
        var currentRequest = ++requestId;
        week.options.length = 1;
        if (!term.value) return;
        fetch(term.dataset.weeksUrl.replace('__ID__', term.value), {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (currentRequest !== requestId || !d.weeks) return;
                d.weeks.forEach(function (w) { var o = document.createElement('option'); o.value = w.id; o.textContent = w.name; week.appendChild(o); });
            })
            .catch(function () {});
    });
    @endunless
})();
</script>
@endpush
