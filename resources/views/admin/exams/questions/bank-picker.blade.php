@extends('layouts.admin')

@section('title', __('exam_bank.picker_title') . ' — ' . $exam->title)

@section('content')
@php
    $tierLabels = ['private' => 'خاص', 'public' => 'عام', 'owner' => 'الأول بلس'];
    $tierBadges = ['private' => 'bg-secondary', 'public' => 'bg-info', 'owner' => 'bg-warning text-dark'];
@endphp
<div class="container-fluid">

    <div class="content-header-row d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <div>
            <h1 class="h3 mb-1">{{ __('exam_bank.picker_title') }}</h1>
            <p class="text-muted mb-0">
                {{ $exam->title }} —
                المادة: {{ $exam->subject?->name ?? '—' }} ·
                المرحلة الدراسية: {{ $exam->grade_level ? __('question_banks.grades.' . $exam->grade_level) : '—' }} ·
                الفصل الدراسي: {{ $exam->term?->name ?? '—' }}
            </p>
        </div>
        <a href="{{ route($routePrefix . '.questions.index', $exam) }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-right me-1"></i>
            العودة للأسئلة
        </a>
    </div>

    @if(! $exam->grade_level || ! $exam->semester_id)
        <div class="alert alert-warning">
            لم تُحدَّد المرحلة الدراسية أو الفصل الدراسي لهذا الاختبار، لذلك تظهر جميع بنوك المادة.
            <a href="{{ route($routePrefix . '.edit', $exam) }}">عدّل بيانات الاختبار</a> لتظهر البنوك المطابقة فقط.
        </div>
    @endif

    @if($errors->any())
        <div class="alert alert-warning">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    {{-- Bank filters --}}
    <div class="card mb-3">
        <div class="card-body">
            <form method="GET" action="{{ route($routePrefix . '.questions.bank-picker', $exam) }}" class="row g-3 align-items-end">
                <div class="col-md-5">
                    <label class="form-label">بحث باسم البنك</label>
                    <input type="text" name="q" class="form-control" value="{{ request('q') }}" placeholder="اكتب اسم البنك">
                </div>
                <div class="col-md-3">
                    <label class="form-label">نوع البنك</label>
                    <select name="tier" class="form-select">
                        <option value="">كل الأنواع</option>
                        @foreach($tierLabels as $k => $label)
                            <option value="{{ $k }}" @selected(request('tier') === $k)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4 d-flex gap-2">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-search me-1"></i> {{ __('exam_bank.picker_filter_btn') }}</button>
                    <a href="{{ route($routePrefix . '.questions.bank-picker', $exam) }}" class="btn btn-outline-secondary">{{ __('exam_bank.picker_reset_btn') }}</a>
                </div>
            </form>
        </div>
    </div>

    <form method="POST" action="{{ route($routePrefix . '.questions.add-from-bank', $exam) }}" id="picker-form">
        @csrf

        <div class="card mb-3">
            <div class="card-body p-0">
                @if($banks->isNotEmpty())
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th style="width:40px"><input type="checkbox" id="select-all" class="form-check-input" aria-label="تحديد كل البنوك"></th>
                                    <th>اسم البنك</th>
                                    <th>نوع البنك</th>
                                    <th>المدرسة</th>
                                    <th>عدد الأسئلة</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($banks as $bank)
                                    <tr>
                                        <td><input type="checkbox" name="bank_ids[]" value="{{ $bank->id }}" class="form-check-input picker-cb"
                                                   @checked(in_array($bank->id, (array) old('bank_ids', [])))></td>
                                        <td>{{ $bank->name_ar }}</td>
                                        <td><span class="badge {{ $tierBadges[$bank->tier] }}">{{ $tierLabels[$bank->tier] }}</span></td>
                                        <td>{{ $bank->tier !== 'public' ? '—' : ($bank->school_id ? ($bank->school?->name ?? '—') : 'كل المدارس') }}</td>
                                        <td>{{ $bank->questions_count }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="text-center text-muted py-5">لا توجد بنوك أسئلة مطابقة لمادة الاختبار ومرحلته وفصله الدراسي.</div>
                @endif
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-12">
                        <label class="form-label">الأسابيع الدراسية</label>
                        @if($weeks->isNotEmpty())
                            <div class="d-flex flex-wrap gap-3">
                                @foreach($weeks as $week)
                                    <label class="form-check">
                                        <input type="checkbox" name="week_ids[]" value="{{ $week->id }}" class="form-check-input"
                                               @checked(in_array($week->id, (array) old('week_ids', [])))>
                                        <span class="form-check-label">{{ $week->name }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <small class="text-muted">إن لم تحدد أسبوعًا تُسحب الأسئلة من كل الأسابيع.</small>
                        @else
                            <div class="text-muted">لا توجد أسابيع دراسية لهذا الفصل الدراسي، وستُسحب الأسئلة من كل الأسابيع.</div>
                        @endif
                    </div>

                    <div class="col-md-3">
                        <label class="form-label">عدد الأسئلة <span class="text-danger">*</span></label>
                        <input type="number" name="count" class="form-control" min="1" max="200" value="{{ old('count', 10) }}" required>
                    </div>
                    @foreach(['easy' => 'سهل', 'medium' => 'متوسط', 'hard' => 'صعب'] as $level => $label)
                        <div class="col-md-3">
                            <label class="form-label">نسبة {{ $label }} (%) <span class="text-danger">*</span></label>
                            <input type="number" name="{{ $level }}" class="form-control level-pct" min="0" max="100"
                                   value="{{ old($level, ['easy' => 40, 'medium' => 40, 'hard' => 20][$level]) }}" required>
                        </div>
                    @endforeach
                    <div class="col-12">
                        <small id="pct-sum" class="text-muted"></small>
                    </div>
                </div>
            </div>
            <div class="card-footer d-flex justify-content-end">
                <button type="submit" class="btn btn-primary" id="add-btn">
                    <i class="bi bi-plus-lg me-1"></i> إضافة الأسئلة
                </button>
            </div>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
(function () {
    var all = document.getElementById('select-all');
    if (all) all.addEventListener('change', function () {
        document.querySelectorAll('.picker-cb').forEach(function (cb) { cb.checked = all.checked; });
    });
    var sumEl = document.getElementById('pct-sum');
    function sum() {
        var s = 0;
        document.querySelectorAll('.level-pct').forEach(function (i) { s += parseInt(i.value || 0, 10); });
        sumEl.textContent = 'مجموع النسب: ' + s + '%' + (s === 100 ? '' : ' (يجب أن يساوي 100%)');
        sumEl.className = s === 100 ? 'text-muted' : 'text-danger';
        return s;
    }
    document.querySelectorAll('.level-pct').forEach(function (i) { i.addEventListener('input', sum); });
    sum();
    document.getElementById('picker-form').addEventListener('submit', function (e) {
        if (!document.querySelector('.picker-cb:checked')) { e.preventDefault(); alert('اختر بنكًا واحدًا على الأقل.'); return; }
        if (sum() !== 100) { e.preventDefault(); alert('مجموع نسب المستويات يجب أن يساوي 100%.'); }
    });
})();
</script>
@endpush
