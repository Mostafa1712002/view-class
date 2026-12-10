@extends('layouts.app')
@section('title', 'معاينة استيراد المهارات')
@section('body_class', 'theme-light')
@section('content')
@php
    $valid = collect($rows)->where('status','valid')->count();
    $invalid = count($rows) - $valid;
    $fixed = config('awwal_plus.sync') || \App\Support\FixedTermWeek::enabled();
@endphp
<div class="content-header row"><div class="content-header-left col-12 mb-2">
    <h2 class="content-header-title mb-0">معاينة استيراد المهارات</h2>
    <div class="breadcrumb-wrapper"><ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="{{ route('admin.qb.skills.import.index') }}">استيراد المهارات</a></li>
        <li class="breadcrumb-item active">معاينة</li>
    </ol></div>
</div></div>
<div class="content-body">
    <div class="card mb-3"><div class="card-body d-flex flex-wrap align-items-center" style="gap:.5rem">
        @if($subject)<strong>المادة: {{ $subject->name }}</strong>@endif
        <span class="badge badge-info">الإجمالي: {{ count($rows) }}</span>
        <span class="badge badge-success">صالح: {{ $valid }}</span>
        <span class="badge badge-danger">خاطئ: {{ $invalid }}</span>
        @if($valid > 0)
            <form method="POST" action="{{ route('admin.qb.skills.import.confirm', $batch->id) }}" class="ml-auto">
                @csrf
                <button class="btn btn-warning"><x-svg-icon name="check2-circle" :size="15" /> {{ $subject ? 'استيراد المهارات الصالحة' : 'استيراد الصفوف الصالحة' }} ({{ $skillCount }})</button>
            </form>
        @else
            <span class="text-danger ml-auto">{{ $subject ? 'لا توجد سطور صالحة للاستيراد.' : 'لا توجد صفوف صالحة للاستيراد.' }}</span>
        @endif
        <a href="{{ route('admin.qb.skills.import.index') }}" class="btn btn-outline-secondary">إلغاء</a>
    </div></div>
    @if($subject && $skillCount < $valid)
        <p class="text-muted">السطور المتطابقة في الاسم والصف والفصل تُحفظ مهارةً واحدة بكل أسابيعها.</p>
    @endif

    <div class="card"><div class="card-body p-0">
        <div class="table-responsive"><table class="table mb-0" style="font-size:13px;">
            <thead><tr>
                <th>{{ $subject ? 'السطر' : 'صف Excel' }}</th><th>نتيجة الفحص</th><th>المهارة</th>@unless($subject)<th>المادة</th>@endunless<th>الصف الدراسي</th><th>الفصل</th><th>الأسبوع</th>@unless($subject)<th>الحالة</th>@endunless<th>الأخطاء</th>
            </tr></thead>
            <tbody>
                @foreach($rows as $r)
                    <tr class="{{ ($r['status'] ?? '') === 'invalid' ? 'table-danger' : '' }}">
                        <td>{{ $r['rowNumber'] }}</td>
                        <td>@if(($r['status'] ?? '')==='valid')<span class="badge badge-success">صالح</span>@else<span class="badge badge-danger">خاطئ</span>@endif</td>
                        <td>{{ $r['raw']['skill_name'] ?? '' }}</td>
                        @unless($subject)<td>{{ $r['raw']['subject'] ?? '' }}</td>@endunless
                        <td>{{ $subject && $r['status'] === 'valid' ? __('question_banks.grades')[$r['payload']['grade_level']] : ($r['raw']['grade'] ?? '') }}</td>
                        @if($fixed && $r['status'] === 'valid')
                            <td>{{ \App\Support\FixedTermWeek::termLabel($r['payload']['term_number']) }}</td>
                            <td>{{ \App\Support\FixedTermWeek::weekLabel($r['payload']['week_number']) }}</td>
                        @else
                            <td>{{ $r['raw']['semester'] ?? '' }}</td>
                            <td>{{ $r['raw']['week'] ?? '' }}</td>
                        @endif
                        @unless($subject)<td>{{ $r['raw']['status'] ?? '' }}</td>@endunless
                        <td class="text-danger">{{ implode(' / ', $r['errors'] ?? []) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
    </div></div>
</div>
@endsection
