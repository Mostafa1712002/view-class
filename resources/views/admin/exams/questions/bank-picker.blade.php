@extends('layouts.admin')

@section('title', __('exam_bank.picker_title') . ' — ' . $exam->title)

@push('styles')
<style>
    .bank-weeks { --week-gradient: linear-gradient(90deg, #14233a, #2a4266); }
    .bank-weeks summary {
        display: flex;
        align-items: center;
        padding: .75rem 1rem;
        border-radius: .6rem;
        background: var(--week-gradient);
        color: #fff;
        cursor: pointer;
        list-style: none;
    }
    .bank-weeks summary::-webkit-details-marker { display: none; }
    .bank-weeks-chevron { margin-right: auto; padding-right: .5rem; }
    .bank-weeks[open] .bank-weeks-chevron i { transform: rotate(180deg); display: inline-block; }
    .bank-week-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: .5rem;
        max-height: 300px;
        overflow: auto;
        padding: .75rem;
    }
    .bank-week-chip {
        display: flex;
        align-items: center;
        gap: .4rem;
        padding: .5rem;
        border: 1px solid #d9dee7;
        border-radius: .5rem;
        margin: 0;
        cursor: pointer;
    }
    .bank-week-chip.is-checked {
        background: var(--week-gradient);
        color: #fff;
        box-shadow: 0 2px 6px rgba(20, 35, 58, .3);
    }
    .bank-weeks-done { color: #fff; background: #cfa046; }
    .bank-weeks-done:hover { color: #fff; background: #b8892f; }
    .bank-week-info { font-size: 1.1rem; font-weight: 700; color: #14233a; }
    .bank-week-count { font-size: .95rem; font-weight: 700; color: #cfa046; }
    #bank-week-summary { display: flex; flex-wrap: wrap; gap: 1rem; align-items: flex-start; }
    #bank-week-summary[hidden] { display: none; }
    .bank-week-table { flex: 1 1 320px; max-width: 100%; margin: 0; }
    .bank-week-table thead th { background: #14233a; color: #fff; text-align: center; border-color: #14233a; }
    .bank-week-table thead tr + tr th { background: #f4f1e8; color: #14233a; border-color: #d9dee7; }
    .bank-week-table td { text-align: center; }
</style>
@endpush

@section('content')
@php
    $tierLabels = ['private' => 'خاص', 'public' => 'عام', 'owner' => 'الأول بلس'];
    $tierBadges = ['private' => 'badge-secondary', 'public' => 'badge-info', 'owner' => 'badge-warning'];
@endphp
<div class="container-fluid">

    <div class="content-header-row d-flex justify-content-between align-items-center flex-wrap mb-4">
        <div>
            <h1 class="h3 mb-1">{{ __('exam_bank.picker_title') }}</h1>
            <p class="text-muted mb-0">
                {{ $exam->title }} —
                المادة: {{ $exam->subject?->name ?? '—' }} ·
                المرحلة الدراسية: {{ $exam->grade_level ? __('question_banks.grades.' . $exam->grade_level) : '—' }} ·
                الفصل الدراسي: {{ $exam->termLabel() ?? '—' }}
            </p>
        </div>
        <a href="{{ route($routePrefix . '.questions.index', $exam) }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-right mr-1"></i>
            العودة للأسئلة
        </a>
    </div>

    @if(! $exam->grade_level)
        <div class="alert alert-warning">
            لم تُحدَّد المرحلة الدراسية لهذا الاختبار، لذلك تظهر جميع بنوك المادة.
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
            <form method="GET" action="{{ route($routePrefix . '.questions.bank-picker', $exam) }}" class="form-row align-items-end">
                <div class="col-md-5">
                    <label class="form-label">بحث باسم البنك</label>
                    <input type="text" name="q" class="form-control" value="{{ request('q') }}" placeholder="اكتب اسم البنك">
                </div>
                <div class="col-md-3">
                    <label class="form-label">نوع البنك</label>
                    <select name="tier" class="custom-select">
                        <option value="">كل الأنواع</option>
                        @foreach($tierLabels as $k => $label)
                            <option value="{{ $k }}" @selected(request('tier') === $k) @disabled($k === 'owner' && $ownerLocked)>{{ $label }}@if($k === 'owner' && $ownerLocked) (غير مصرح) @endif</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4 d-flex">
                    <button type="submit" class="btn btn-primary mr-2"><i class="bi bi-search mr-1"></i> {{ __('exam_bank.picker_filter_btn') }}</button>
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
                        <table class="table table-hover mb-0">
                            <thead class="thead-light">
                                <tr>
                                    <th style="width:40px"><input type="checkbox" id="select-all" aria-label="تحديد كل البنوك"></th>
                                    <th>اسم البنك</th>
                                    <th>نوع البنك</th>
                                    <th>المدرسة المنشئة</th>
                                    <th>عدد الأسئلة</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($banks as $bank)
                                    <tr>
                                        <td><input type="checkbox" name="bank_ids[]" value="{{ $bank->id }}" class="picker-cb" aria-label="{{ $bank->name_ar }}"
                                                   @disabled($bank->locked) @checked(! $bank->locked && in_array($bank->id, (array) old('bank_ids', [])))></td>
                                        <td>
                                            {{ $bank->name_ar }}
                                            @if($bankDetails = implode(' · ', array_filter([$bank->gradeLabel(), $bank->termLabel()])))
                                                <small class="text-muted d-block">{{ $bankDetails }}</small>
                                            @endif
                                        </td>
                                        <td><span class="badge {{ $tierBadges[$bank->tier] }}">{{ $tierLabels[$bank->tier] }}</span>@if($bank->locked) <small class="text-muted d-block">غير مصرح — اطلب الوصول من صفحة بنوك الأسئلة</small>@endif</td>
                                        <td>{{ $bank->school?->name ?? '—' }}</td>
                                        <td>{{ $bank->questions_count }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="text-center text-muted py-5">لا توجد بنوك أسئلة مطابقة لمادة الاختبار ومرحلته.</div>
                @endif
            </div>
        </div>

        @foreach($banks as $bank)
            @php
                $bankLabel = collect([$bank->name_ar, $bank->gradeLabel(), $bank->termLabel(), $tierLabels[$bank->tier] ?? null, $bank->school?->name])->filter()->implode(' - ');
                $bankWeeks = $fixedWeeks ?? $weeksByTerm->get($bank->semester_id, collect());
                $counts = $weekCounts->get($bank->id, collect());
            @endphp
            <section class="bank-week-section mb-3" id="bank-weeks-{{ $bank->id }}" hidden
                     data-heading="{{ $bankLabel }}"
                     data-total="{{ $bank->questions_count }}">
                <details class="bank-weeks" dir="rtl">
                    <summary>
                        <i class="la la-calendar ml-2" aria-hidden="true"></i>
                        <span>الأسابيع الدراسية — {{ $bankLabel }} <small class="bank-week-count"></small></span>
                        <span class="bank-weeks-chevron"><i class="la la-angle-down" aria-hidden="true"></i></span>
                    </summary>
                    <div class="card mb-0">
                        @if($bankWeeks->isNotEmpty())
                            <div class="bank-week-grid">
                                @foreach($bankWeeks as $week)
                                    <label class="bank-week-chip">
                                        <input type="checkbox" name="weeks[{{ $bank->id }}][]" value="{{ $week->id }}"
                                               data-name="{{ $week->name }}" data-count="{{ $counts->get($week->id, 0) }}"
                                               @checked(in_array($week->id, (array) old('weeks.' . $bank->id, [])))>
                                        <i class="la la-calendar" aria-hidden="true"></i> {{ $week->name }}
                                    </label>
                                @endforeach
                            </div>
                        @else
                            <p class="text-muted px-3 pt-3 mb-2">لا توجد أسابيع دراسية لهذا البنك.</p>
                        @endif
                        <div class="card-footer">
                            <div class="bank-week-info mb-2"></div>
                            @if($bankWeeks->isNotEmpty())
                                <button type="button" class="btn btn-sm btn-success ml-1" data-week-action="all">تحديد الكل</button>
                                <button type="button" class="btn btn-sm btn-danger ml-1" data-week-action="none">إلغاء الكل</button>
                            @endif
                            <button type="button" class="btn btn-sm bank-weeks-done" data-week-action="done">تم الاختيار</button>
                        </div>
                    </div>
                </details>
            </section>
        @endforeach

        <div id="bank-week-summary" class="mb-3" hidden></div>

        <div class="card">
            <div class="card-body">
                <div class="form-row">
                    <div class="col-md-3">
                        <label class="form-label">عدد الأسئلة <span class="text-danger">*</span></label>
                        <input type="number" name="count" class="form-control" min="1" max="200" value="{{ old('count', 10) }}" required>
                    </div>
                    @foreach(['easy' => 'الأسئلة السهلة', 'medium' => 'الأسئلة المتوسطة', 'hard' => 'الأسئلة الصعبة'] as $level => $label)
                        <div class="col-md-3">
                            <label class="form-label">{{ $label }} (%): <span class="text-danger">*</span></label>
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
                    <i class="bi bi-plus-lg mr-1"></i> إضافة الأسئلة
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
    var bankInputs = Array.from(document.querySelectorAll('.picker-cb:not(:disabled)'));
    var summary = document.getElementById('bank-week-summary');

    function addWeekRow(body, name, count) {
        var row = body.insertRow();
        row.insertCell().textContent = name;
        row.insertCell().textContent = count;
    }

    function updateWeeks() {
        summary.textContent = '';
        var selectedBanks = bankInputs.filter(function (input) { return input.checked; }).length;
        summary.hidden = selectedBanks === 0;
        if (all) {
            all.checked = selectedBanks === bankInputs.length;
            all.indeterminate = selectedBanks > 0 && selectedBanks < bankInputs.length;
        }

        bankInputs.forEach(function (bank) {
            var section = document.getElementById('bank-weeks-' + bank.value);
            section.hidden = !bank.checked;
            var weeks = Array.from(section.querySelectorAll('input[type="checkbox"]'));
            var picked = weeks.filter(function (week) {
                week.disabled = !bank.checked;
                week.closest('label').classList.toggle('is-checked', week.checked);
                return week.checked;
            });
            section.querySelector('.bank-week-count').textContent = '(' + picked.length + ' أسبوع مختار)';
            section.querySelector('.bank-week-info').textContent = picked.length + ' أسبوع مختار من أصل ' + weeks.length;
            if (!bank.checked) return;

            var table = document.createElement('table');
            table.className = 'table table-bordered bank-week-table';
            var head = table.createTHead();
            var heading = document.createElement('th');
            heading.colSpan = 2;
            heading.textContent = section.dataset.heading;
            head.insertRow().appendChild(heading);
            var cols = head.insertRow();
            ['الأسابيع', 'عدد الأسئلة'].forEach(function (t) {
                var th = document.createElement('th'); th.textContent = t; cols.appendChild(th);
            });
            var body = table.createTBody();
            if (picked.length === 0) {
                addWeekRow(body, 'كل الأسابيع', section.dataset.total);
            } else {
                picked.forEach(function (week) { addWeekRow(body, week.dataset.name, week.dataset.count); });
            }
            summary.appendChild(table);
        });
    }

    if (all) all.addEventListener('change', function () {
        bankInputs.forEach(function (bank) { bank.checked = all.checked; });
        updateWeeks();
    });
    document.querySelectorAll('.picker-cb, .bank-week-chip input').forEach(function (input) {
        input.addEventListener('change', updateWeeks);
    });
    document.querySelectorAll('[data-week-action]').forEach(function (button) {
        button.addEventListener('click', function () {
            var panel = button.closest('details');
            if (button.dataset.weekAction === 'done') {
                panel.open = false;
                panel.querySelector('summary').focus();
                return;
            }
            panel.querySelectorAll('input[type="checkbox"]').forEach(function (week) {
                week.checked = button.dataset.weekAction === 'all';
            });
            updateWeeks();
        });
    });
    updateWeeks();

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
