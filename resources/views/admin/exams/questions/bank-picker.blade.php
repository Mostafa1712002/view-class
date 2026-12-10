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
    .bank-week-table td { text-align: center; vertical-align: middle; }
    @media (max-width: 575.98px) {
        .bank-week-table thead th, .bank-week-table tbody td { padding: .6rem .35rem !important; }
    }
    .bank-view-cell { white-space: nowrap; }
    .bank-pick-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
    .bank-view-count { font-weight: 700; color: #14233a; margin-right: .4rem; }
    #bank-questions-modal .modal-dialog { max-width: min(1300px, calc(100vw - 1rem)); margin: .5rem auto; }
    #bank-questions-modal .modal-content { max-height: calc(100vh - 1rem); max-height: calc(100dvh - 1rem); display: flex; flex-direction: column; overflow: hidden; }
    #bank-questions-modal .modal-header, #bank-questions-modal .modal-footer { flex: none; }
    #bank-questions-modal .modal-body { flex: 1 1 auto; min-height: 0; overflow: auto; }
    #bank-questions-modal .modal-header { align-items: center; }
    #bank-questions-modal .modal-header .close { margin: -1rem auto -1rem -1rem; }
    .bank-q-table thead th { background: #14233a; color: #fff; white-space: nowrap; position: sticky; top: -1px; z-index: 1; }
    .bank-q-table .preview-card { position: sticky; right: .75rem; width: min(100%, calc(100vw - 3rem)); }
    .bank-q-table td { vertical-align: middle; }
    .bank-q-table .bank-q-text { min-width: 240px; white-space: normal; overflow-wrap: anywhere; }
    .bank-q-table .bank-q-skill { min-width: 200px; }
    .bank-q-table label { margin: 0; cursor: pointer; }
    .bank-q-thumb { max-height: 64px; max-width: 160px; display: block; border-radius: 6px; margin-bottom: .25rem; }
    .bank-q-table tr.is-used { color: #64748b; background: #f8fafc; }
    .preview-card { background: #fff; padding: 1rem; border: 1px solid #e2e8f0; border-radius: .6rem; white-space: normal; overflow-wrap: anywhere; }
    .preview-card .row-meta { display: flex; gap: .9rem; flex-wrap: wrap; margin-bottom: .9rem; font-size: .85rem; color: #475569; }
    .preview-card .ans-list { margin: 0; padding: 0; list-style: none; }
    .preview-card .ans-list li { padding: .5rem .75rem; background: #f8fafc; border-radius: .5rem; margin-bottom: .4rem; }
    .preview-card .ans-list li.correct { background: #dcfce7; color: #166534; font-weight: 600; }
    .preview-card .pair-row { display: flex; gap: .5rem; align-items: center; margin-bottom: .4rem; }
    .preview-card .pair-row .col-cell { flex: 1; padding: .5rem .75rem; background: #f8fafc; border-radius: .5rem; }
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

    <form method="POST" action="{{ route($routePrefix . '.questions.add-from-bank', $exam) }}" id="picker-form"
          data-list-url="{{ route($routePrefix . '.questions.bank-questions', $exam) }}">
        @csrf
        <input type="hidden" name="mode" id="pick-mode" value="{{ old('mode') === 'manual' ? 'manual' : 'random' }}">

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
                $counts = $levelCounts->get($bank->id, collect());
                $levels = fn ($rows) => json_encode($rows->groupBy('level')->map->sum('total'), JSON_FORCE_OBJECT);
                $countsByWeek = $counts->groupBy('week');
            @endphp
            <section class="bank-week-section mb-3" id="bank-weeks-{{ $bank->id }}" hidden
                     data-heading="{{ $bankLabel }}"
                     data-levels="{{ $levels($counts) }}">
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
                                               data-name="{{ $week->name }}" data-levels="{{ $levels($countsByWeek->get($week->id, collect())) }}"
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

        <div id="bank-pick-bar" class="bank-pick-bar mb-3" hidden>
            <button type="button" class="btn btn-outline-primary" id="pick-mode-toggle"></button>
            <small class="text-muted" id="pick-mode-hint"></small>
        </div>

        <div id="bank-week-summary" class="mb-3" hidden></div>

        <div class="card">
            <div class="card-body" id="manual-total" hidden>
                عدد الأسئلة المحددة: <strong id="manual-count">0</strong>
            </div>
            <div class="card-body" id="random-fields">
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

<div class="modal fade" id="bank-questions-modal" tabindex="-1" role="dialog" aria-labelledby="bank-questions-title" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="bank-questions-title"></h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="إغلاق"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body p-0" id="bank-questions-body" aria-live="polite"></div>
            <div class="modal-footer justify-content-between">
                <span>عدد الأسئلة المحددة: <strong id="bank-questions-count">0</strong></span>
                <button type="button" class="btn btn-primary" data-dismiss="modal">تم</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
(function () {
    var all = document.getElementById('select-all');
    var bankInputs = Array.from(document.querySelectorAll('.picker-cb:not(:disabled)'));
    var summary = document.getElementById('bank-week-summary');

    var form = document.getElementById('picker-form');
    var modeInput = document.getElementById('pick-mode');
    var chosen = new Map(); // question id → {bank, week}; kept while banks and weeks are switched on and off
    var LEVELS = [['1', 'سهلة'], ['2', 'متوسطة'], ['3', 'صعبة']];

    function manual() { return modeInput.value === 'manual'; }
    function total(levels) { return Object.values(levels).reduce(function (a, b) { return a + Number(b); }, 0); }
    function cell(row, text, tag) {
        var el = document.createElement(tag || 'td');
        el.textContent = text;
        row.appendChild(el);
        return el;
    }
    function checkedWeeks(bankId) {
        return Array.from(document.querySelectorAll('#bank-weeks-' + bankId + ' .bank-week-chip input:checked')).map(function (w) { return w.value; });
    }
    /* Chosen questions behind one eye button: a week of a bank, or the whole bank when week is ''. */
    function chosenIn(bankId, week) {
        return Array.from(chosen).filter(function (item) {
            return item[1].bank === bankId && (week === '' || item[1].week === week);
        }).map(function (item) { return item[0]; });
    }
    /* Only what the visible tables show is sent. */
    function chosenVisible() {
        return bankInputs.filter(function (bank) { return bank.checked; }).flatMap(function (bank) {
            var weeks = checkedWeeks(bank.value);
            return (weeks.length ? weeks : ['']).flatMap(function (week) { return chosenIn(bank.value, week); });
        });
    }
    function updateChosen() {
        document.querySelectorAll('.bank-view').forEach(function (button) {
            button.nextElementSibling.textContent = chosenIn(button.dataset.bank, button.dataset.week).length;
        });
        document.getElementById('manual-count').textContent = chosenVisible().length;
    }

    function addWeekRow(body, name, levels, columns, bankId, week, heading) {
        var row = body.insertRow();
        cell(row, name);
        if (!manual()) {
            columns.forEach(function (level) { cell(row, levels[level[0]] || 0); });
            return;
        }
        cell(row, total(levels));
        var view = cell(row, '');
        view.className = 'bank-view-cell';
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-outline-primary bank-view';
        button.dataset.bank = bankId;
        button.dataset.week = week;
        button.dataset.title = heading + ' - ' + name;
        button.disabled = total(levels) === 0;
        button.title = 'عرض الأسئلة';
        button.setAttribute('aria-label', 'عرض أسئلة ' + name);
        button.innerHTML = '<i class="la la-eye" aria-hidden="true"></i>';
        var count = document.createElement('span');
        count.className = 'bank-view-count';
        count.title = 'عدد الأسئلة المحددة';
        view.append(button, count);
    }

    function updateWeeks() {
        summary.textContent = '';
        var selectedBanks = bankInputs.filter(function (input) { return input.checked; }).length;
        summary.hidden = document.getElementById('bank-pick-bar').hidden = selectedBanks === 0;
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
            var bankLevels = JSON.parse(section.dataset.levels);
            var columns = bankLevels[0] ? LEVELS.concat([['0', 'بدون مستوى']]) : LEVELS;
            var head = table.createTHead();
            cell(head.insertRow(), section.dataset.heading, 'th').colSpan = manual() ? 3 : columns.length + 1;
            var cols = head.insertRow();
            (manual() ? ['الأسابيع', 'عدد الأسئلة', 'العرض'] : ['الأسابيع'].concat(columns.map(function (level) { return level[1]; })))
                .forEach(function (text) { cell(cols, text, 'th'); });
            var body = table.createTBody();
            if (picked.length === 0) {
                addWeekRow(body, 'كل الأسابيع', bankLevels, columns, bank.value, '', section.dataset.heading);
            } else {
                picked.forEach(function (week) {
                    addWeekRow(body, week.dataset.name, JSON.parse(week.dataset.levels), columns, bank.value, week.value, section.dataset.heading);
                });
            }
            summary.appendChild(table);
        });
        updateChosen();
    }

    function setMode(mode) {
        modeInput.value = mode;
        document.getElementById('random-fields').hidden = manual();
        document.querySelectorAll('#random-fields input').forEach(function (input) { input.disabled = manual(); });
        document.getElementById('manual-total').hidden = !manual();
        document.getElementById('pick-mode-toggle').textContent = manual() ? 'العودة إلى الاختيار العشوائي' : 'اختيار الأسئلة يدويًا';
        document.getElementById('pick-mode-hint').textContent = manual()
            ? 'اضغط على زر العين لعرض الأسئلة واختيار ما تريد منها.'
            : 'تُختار الأسئلة عشوائيًا بحسب العدد والنسب أدناه.';
        updateWeeks();
    }
    document.getElementById('pick-mode-toggle').addEventListener('click', function () { setMode(manual() ? 'random' : 'manual'); });

    /* ── questions window ── */
    var modal = document.getElementById('bank-questions-modal');
    var modalBody = document.getElementById('bank-questions-body');
    var open = null;
    var pending = null;

    function syncModal() {
        var boxes = Array.from(modalBody.querySelectorAll('.bank-q-check:not(:disabled)'));
        boxes.forEach(function (box) { box.checked = chosen.has(box.value); });
        var page = modalBody.querySelector('.bank-q-all');
        if (page) {
            var on = boxes.filter(function (box) { return box.checked; }).length;
            page.disabled = boxes.length === 0;
            page.checked = boxes.length > 0 && on === boxes.length;
            page.indeterminate = on > 0 && on < boxes.length;
        }
        document.getElementById('bank-questions-count').textContent = chosenIn(open.bank, open.week).length;
        updateChosen();
    }
    async function load(url) {
        if (pending) pending.abort();
        var request = pending = new AbortController();
        modalBody.innerHTML = '<p class="text-muted text-center py-5 mb-0">جارٍ تحميل الأسئلة...</p>';
        try {
            var response = await fetch(url, { signal: request.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok || response.redirected) throw new Error();
            var html = await response.text();
            if (request.signal.aborted) return;
            modalBody.innerHTML = html;
            modalBody.scrollTop = 0;
            syncModal();
        } catch (error) {
            if (error.name !== 'AbortError') modalBody.innerHTML = '<p class="text-danger text-center py-5 mb-0">تعذّر تحميل الأسئلة. أغلق النافذة وحاول مرة أخرى.</p>';
        }
    }
    summary.addEventListener('click', function (e) {
        var button = e.target.closest('.bank-view');
        if (!button) return;
        open = { bank: button.dataset.bank, week: button.dataset.week };
        document.getElementById('bank-questions-title').textContent = button.dataset.title;
        document.getElementById('bank-questions-count').textContent = chosenIn(open.bank, open.week).length;
        jQuery(modal).modal('show');
        load(form.dataset.listUrl + '?' + new URLSearchParams({ bank_id: open.bank, week: open.week }));
    });
    modalBody.addEventListener('click', function (e) {
        var link = e.target.closest('.pagination a');
        if (link) { e.preventDefault(); load(link.href); return; }
        var view = e.target.closest('.bank-q-view');
        if (!view) return;
        var details = document.getElementById(view.getAttribute('aria-controls'));
        details.hidden = !details.hidden;
        view.setAttribute('aria-expanded', String(!details.hidden));
    });
    modalBody.addEventListener('change', function (e) {
        var boxes = e.target.matches('.bank-q-all') ? Array.from(modalBody.querySelectorAll('.bank-q-check:not(:disabled)')) : [e.target];
        boxes.forEach(function (box) {
            if (e.target.checked) chosen.set(box.value, { bank: open.bank, week: box.dataset.week });
            else chosen.delete(box.value);
        });
        syncModal();
    });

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
    setMode(modeInput.value);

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
    form.addEventListener('submit', function (e) {
        if (!document.querySelector('.picker-cb:checked')) { e.preventDefault(); alert('اختر بنكًا واحدًا على الأقل.'); return; }
        form.querySelectorAll('input[name="question_ids[]"]').forEach(function (input) { input.remove(); });
        if (manual()) {
            var ids = chosenVisible();
            if (!ids.length || ids.length > 200) {
                e.preventDefault();
                alert(ids.length ? 'يمكن إضافة 200 سؤال كحد أقصى في المرة الواحدة.' : 'اختر سؤالًا واحدًا على الأقل.');
                return;
            }
            ids.forEach(function (id) {
                var input = document.createElement('input');
                input.type = 'hidden'; input.name = 'question_ids[]'; input.value = id;
                form.appendChild(input);
            });
            return;
        }
        if (sum() !== 100) { e.preventDefault(); alert('مجموع نسب المستويات يجب أن يساوي 100%.'); }
    });
})();
</script>
@endpush
