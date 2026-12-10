@php
    $isEdit = isset($skill) && $skill->exists;
    $platform = (bool) config('awwal_plus.sync');
    $fixed = $platform || \App\Support\FixedTermWeek::enabled();
    if ($fixed && $isEdit && $skill->term_number === 3) {
        $semesters[3] = \App\Support\FixedTermWeek::termLabel(3);
    }
    if ($platform) {
        $selectedSubject = old('subject_id', $skill->subject_id);
        $selectedSubject = is_scalar($selectedSubject) ? $selectedSubject : '';
        $selectedWeeks = (array) old('weeks', session()->hasOldInput() ? [] : $skill->weekNumbers());
        $selectedGrades = (array) old('grade_levels', session()->hasOldInput() ? [] : $skill->gradeLevels());
        if ($isEdit && $skill->subject_id) {
            $subjectGrades[$skill->subject_id] = ($subjectGrades[$skill->subject_id] ?? [])
                + array_intersect_key($grades, array_flip($skill->gradeLevels()));
        }
    }
@endphp
<div class="card"><div class="card-body">
    @if($errors->any())
        <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    @endif
    <div class="{{ $platform ? 'form-row' : 'row g-3' }}">
        <div class="col-md-3">
            <label class="form-label" @if($platform) for="skill-subject" @endif>المادة الدراسية</label>
            <select name="subject_id" id="skill-subject" class="{{ $platform ? 'custom-select' : 'form-select' }}" @required($platform)>
                <option value="">{{ $platform ? 'اختر المادة' : '— لا شيء —' }}</option>
                @foreach($subjects as $s)<option value="{{ $s->id }}" @selected(old('subject_id', $skill->subject_id ?? null) == $s->id)>{{ $s->name }}</option>@endforeach
            </select>
        </div>
        <div class="col-md-3">
            @if($platform)
                <label for="skill-grade">الصفوف الدراسية</label>
                <select name="grade_levels[]" id="skill-grade" class="custom-select" multiple size="4" required>
                    @foreach($subjectGrades[$selectedSubject] ?? [] as $level => $label)
                        <option value="{{ $level }}" @selected(in_array($level, $selectedGrades))>{{ $label }}</option>
                    @endforeach
                </select>
            @else
                <label class="form-label">الصف الدراسي</label>
                <select name="grade_level" id="skill-grade" class="form-select" data-all='@json($subjectGrades)' data-current="{{ old('grade_level', $skill->grade_level ?? '') }}">
                    <option value="">— لا شيء —</option>
                </select>
            @endif
        </div>
        <div class="col-md-3">
            <label class="form-label" @if($platform) for="skill-term" @endif>الفصل الدراسي</label>
            @if($fixed)
                <select name="term_number" id="skill-term" class="{{ $platform ? 'custom-select' : 'form-select' }}" @required($platform)>
                    <option value="">{{ $platform ? 'اختر الفصل الدراسي' : '— لا شيء —' }}</option>
                    @foreach($semesters as $number => $label)
                        <option value="{{ $number }}" @selected((string) old('term_number', $skill->term_number) === (string) $number)>{{ $label }}</option>
                    @endforeach
                </select>
            @else
            <select name="semester_id" id="skill-term" class="form-select" data-weeks-url="{{ url('admin/qb/skills/terms/__ID__/weeks') }}">
                <option value="">— لا شيء —</option>
                @foreach($semesters as $t)<option value="{{ $t->id }}" @selected(old('semester_id', $skill->semester_id ?? null) == $t->id)>{{ $t->name }}@if($t->academicYear) — {{ $t->academicYear->name }}@endif</option>@endforeach
            </select>
            @endif
        </div>
        @unless($platform)
        <div class="col-md-3">
            <label class="form-label">الأسبوع الدراسي</label>
            @if($fixed)
                <select name="week_number" id="skill-week" class="form-select">
                    <option value="">— لا شيء —</option>
                    @foreach($weeks as $number => $label)
                        <option value="{{ $number }}" @selected((string) old('week_number', $skill->week_number) === (string) $number)>{{ $label }}</option>
                    @endforeach
                </select>
            @else
            <select name="week_id" id="skill-week" class="form-select">
                <option value="">— لا شيء —</option>
                @foreach($weeks as $w)<option value="{{ $w->id }}" @selected(old('week_id', $skill->week_id ?? null) == $w->id)>{{ $w->name }}</option>@endforeach
            </select>
            @endif
        </div>
        @endunless
        <div class="col-md-6">
            <label class="form-label">اسم المهارة <span class="text-danger">*</span></label>
            <input type="text" name="name" class="form-control" value="{{ old('name', $skill->name ?? '') }}" required>
        </div>
        <div class="col-md-3">
            <label class="form-label">الحالة</label>
            <select name="status" class="{{ $platform ? 'custom-select' : 'form-select' }}">
                <option value="active" @selected(old('status', $skill->status ?? 'active') === 'active')>نشط</option>
                <option value="inactive" @selected(old('status', $skill->status ?? '') === 'inactive')>غير نشط</option>
            </select>
        </div>
    </div>
    @if($platform)
        <fieldset class="mt-3">
            <legend class="skill-weeks-head">
                الأسابيع الدراسية
                <button type="button" id="skill-weeks-all" class="btn btn-sm">تحديد الكل</button>
            </legend>
            <div class="skill-weeks">
                @foreach($weeks as $number => $label)
                    <label class="skill-week">
                        <input type="checkbox" name="weeks[]" value="{{ $number }}" class="sr-only" @checked(in_array($number, $selectedWeeks))>
                        <span>{{ $label }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endif
    <div class="{{ $platform ? 'mt-3 d-flex' : 'mt-3 d-flex gap-2' }}">
        <button type="submit" class="btn btn-warning{{ $platform ? ' mr-2' : '' }}"><x-svg-icon name="check2-circle" :size="15" /> {{ $isEdit ? 'حفظ التعديلات' : 'إضافة المهارة' }}</button>
        <a href="{{ route('admin.qb.skills.index') }}" class="btn btn-outline-secondary">رجوع</a>
    </div>
</div></div>

@if($platform)
    @push('styles')
        <style>
            .skill-weeks-head { display: flex; align-items: center; gap: .75rem; font: inherit; font-weight: 700; color: #14233a; }
            #skill-weeks-all { border: 1px solid #cfa046; color: #14233a; }
            #skill-weeks-all:hover, #skill-weeks-all:focus-visible { background: #cfa046; color: #fff; }
            .skill-weeks { display: grid; grid-template-columns: repeat(auto-fill, minmax(110px, 1fr)); gap: .5rem; }
            .skill-week { position: relative; margin: 0; cursor: pointer; }
            .skill-week span { display: block; padding: .55rem .5rem; border: 1px solid #d9dee7; border-radius: .5rem; text-align: center; color: #14233a; }
            .skill-week:hover span { border-color: #cfa046; }
            .skill-week input:checked + span { background: linear-gradient(90deg, #14233a, #2a4266); border-color: #cfa046; color: #fff; }
            .skill-week input:focus-visible + span { outline: 2px solid #cfa046; outline-offset: 2px; }
        </style>
    @endpush
    @push('scripts')
        <script>
            jQuery(function ($) {
                var gradesBySubject = @json($subjectGrades);
                var grades = $('#skill-grade');
                var weeks = $('.skill-week input');
                var allWeeks = $('#skill-weeks-all');

                function syncAllWeeks() {
                    allWeeks.text(weeks.not(':checked').length ? 'تحديد الكل' : 'إلغاء تحديد الكل');
                }
                allWeeks.on('click', function () {
                    weeks.prop('checked', weeks.not(':checked').length > 0);
                    syncAllWeeks();
                });
                weeks.on('change', syncAllWeeks);
                syncAllWeeks();

                $('#skill-subject').on('change', function () {
                    grades.empty();
                    $.each(gradesBySubject[this.value] || {}, function (level, label) {
                        grades.append(new Option(label, level));
                    });
                });
            });
        </script>
    @endpush
@else
<script>
(function () {
    var subject = document.getElementById('skill-subject'), grade = document.getElementById('skill-grade');
    var byId = JSON.parse(grade.dataset.all || '{}');
    function fillGrades(keep) {
        var cur = keep ? grade.dataset.current : '';
        grade.innerHTML = '<option value="">— لا شيء —</option>';
        var opts = byId[subject.value] || {};
        Object.keys(opts).forEach(function (k) {
            var o = document.createElement('option'); o.value = k; o.textContent = opts[k];
            if (String(k) === String(cur)) o.selected = true;
            grade.appendChild(o);
        });
    }
    fillGrades(true);
    subject.addEventListener('change', function () { fillGrades(false); });
    @unless($fixed)
    var term = document.getElementById('skill-term'), week = document.getElementById('skill-week');
    term.addEventListener('change', function () {
        week.innerHTML = '<option value="">— لا شيء —</option>';
        if (!term.value) return;
        fetch(term.dataset.weeksUrl.replace('__ID__', term.value), {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                d.weeks.forEach(function (w) { var o = document.createElement('option'); o.value = w.id; o.textContent = w.name; week.appendChild(o); });
            });
    });
    @endunless
})();
</script>
@endif
