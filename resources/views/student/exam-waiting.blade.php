@extends('layouts.admin')

@section('title', $exam->title)

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center gap-2 mb-4">
        <h1 class="h3 mb-0">{{ $exam->title }}</h1>
        <a href="{{ route('student.exams') }}" class="btn btn-outline-secondary btn-sm">رجوع</a>
    </div>

    <div class="card">
        <div class="card-body text-center py-5">
            <i class="bi bi-hourglass-split display-4 text-primary" aria-hidden="true"></i>
            <h2 class="h5 mt-3">لم يبدأ الاختبار بعد</h2>
            <div class="d-flex flex-wrap justify-content-center gap-3 text-muted small">
                <span>{{ $exam->subject->name ?? '-' }}</span>
                @if($exam->duration_minutes)
                    <span>{{ $exam->duration_minutes }} دقيقة</span>
                @endif
            </div>
            <p class="mt-3 mb-0">يبدأ في <strong><time datetime="{{ $exam->start_time->toIso8601String() }}" dir="ltr">{{ $exam->start_time->format('Y-m-d H:i') }}</time></strong></p>
            <div class="d-flex justify-content-center mt-3" style="gap: .75rem" role="timer" aria-label="الوقت المتبقي">
                <div style="min-width: 3.5rem"><strong class="d-block h3 mb-0" id="wait-days">—</strong>أيام</div>
                <div style="min-width: 3.5rem"><strong class="d-block h3 mb-0" id="wait-hours">—</strong>ساعات</div>
                <div style="min-width: 3.5rem"><strong class="d-block h3 mb-0" id="wait-minutes">—</strong>دقائق</div>
                <div style="min-width: 3.5rem"><strong class="d-block h3 mb-0" id="wait-seconds">—</strong>ثوانٍ</div>
            </div>
            <p class="text-muted mt-3 mb-0" id="wait-status" aria-live="polite">ستُفتح صفحة الاختبار تلقائيًا عند حلول موعده.</p>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
(function () {
    'use strict';

    var remaining = @json($remainingMs);
    var start = performance.now() + remaining;
    var days = document.getElementById('wait-days');
    var hours = document.getElementById('wait-hours');
    var minutes = document.getElementById('wait-minutes');
    var seconds = document.getElementById('wait-seconds');

    function reload() {
        if (navigator.onLine === false) {
            window.addEventListener('online', reload);
            return;
        }
        window.location.reload();
    }

    function tick() {
        var left = Math.max(0, Math.ceil((start - performance.now()) / 1000));
        days.textContent = Math.floor(left / 86400);
        hours.textContent = Math.floor(left / 3600) % 24;
        minutes.textContent = Math.floor(left / 60) % 60;
        seconds.textContent = left % 60;
        if (left) {
            setTimeout(tick, 250);
        } else {
            document.getElementById('wait-status').textContent = 'جارٍ فتح صفحة الاختبار…';
        }
    }

    setTimeout(reload, Math.min(remaining + Math.floor(Math.random() * 3001), 120000));
    tick();
})();
</script>
@endpush
