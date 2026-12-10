@extends('layouts.admin')

@section('title', $exam->title)

@if($attempt)
@push('styles')
<style>
    /* "hidden" on these would stop the sticky bar */
    html, body { overflow-x: clip !important; }
    .app-content { overflow: clip !important; }
    #exam-status { position: sticky; top: 56px; z-index: 10; }
    #exam-timer { font-size: 1.1rem; font-variant-numeric: tabular-nums; }
</style>
@endpush
@endif

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0">{{ $exam->title }}</h1>
        <a href="{{ route('student.exams') }}" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-right me-1"></i>رجوع
        </a>
    </div>

    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    <div class="card mb-4">
        <div class="card-body">
            <div class="d-flex flex-wrap gap-3 text-muted small">
                <span><i class="bi bi-journal-bookmark me-1"></i>{{ $exam->subject->name ?? '-' }}</span>
                @if($exam->duration_minutes)
                    <span><i class="bi bi-clock me-1"></i>{{ $exam->duration_minutes }} دقيقة</span>
                @endif
                <span><i class="bi bi-award me-1"></i>{{ $exam->total_marks }} درجة</span>
                <span><i class="bi bi-list-ol me-1"></i>{{ $exam->questions->count() }} سؤال</span>
            </div>
            @if($exam->description)
                <p class="mt-3 mb-0">{{ $exam->description }}</p>
            @endif
        </div>
    </div>

    @if(! $attempt)
        {{-- Intro: not started yet --}}
        <div class="card">
            <div class="card-body text-center py-5">
                <i class="bi bi-pencil-square display-4 text-primary"></i>
                <h5 class="mt-3">أنت على وشك بدء الاختبار</h5>
                <p class="text-muted">بمجرد الضغط على "ابدأ الاختبار" يبدأ احتساب الوقت.</p>
                @if($exam->attempts_allowed > 1)
                    <p>المحاولة {{ $attemptNumber }} من {{ $exam->attempts_allowed }}<br>تُحتسب أعلى درجة</p>
                @endif
                <form method="POST" action="{{ route('student.exams.start', $exam) }}">
                    @csrf
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-play-fill me-1"></i>ابدأ الاختبار
                    </button>
                </form>
            </div>
        </div>
    @else
        {{-- === Anti-cheat (ac) === warning banner shown while the attempt is active --}}
        <div class="alert alert-warning d-flex align-items-center" id="anti-cheat-notice">
            <i class="bi bi-shield-exclamation me-2"></i>
            <span>
                هذا الاختبار محمي ضد الغش. لا تغادر الصفحة ولا تغيّر التبويب ولا تفتح الاختبار في نافذة أخرى.
                تُسجَّل كل محاولة خروج، ويُنهى الاختبار تلقائيًا عند بلوغ الحد المسموح به ({{ $exam->max_exit_attempts ?: \App\Http\Controllers\StudentExamController::AUTO_END_THRESHOLD }}).
                أول {{ \App\Models\StudentExam::FREE_REFRESHES }} تحديثات للصفحة لا تُحسب خروجًا، ويُحسب كل تحديث بعدها.
            </span>
        </div>

        {{-- Active attempt: render the questions form --}}
        <form method="POST" action="{{ route('student.exams.submit', $exam) }}" id="exam-form">
            @csrf
            <input type="hidden" name="token" value="{{ $sessionToken }}">
            <div id="exam-status" class="d-flex flex-wrap align-items-center gap-2 bg-white border rounded shadow-sm p-2 mb-3">
                <span id="exam-timer" class="badge text-dark" role="timer" dir="ltr" aria-label="الوقت المتبقي" hidden></span>
                <span id="exam-save-state" class="small" aria-live="polite">تُحفظ إجاباتك تلقائيًا</span>
            </div>
            @foreach($exam->questions as $index => $question)
                @php $passage = $question->sourcePassage(); @endphp
                @if ($passage && $passage->id !== ($shownPassageId ?? null))
                    @include('partials.qb-passage', ['passageText' => $passage->passage_text, 'passageImage' => $passage->passage_image])
                @endif
                @php
                    $shownPassageId = $passage?->id;
                    $saved = $savedAnswers->get($question->id)?->answer;
                    $normalize = fn ($value) => trim(preg_replace('/\r\n|\r|\n/', "\r\n", $value));
                @endphp
                <div class="card mb-3">
                    <div class="card-body">
                        <div class="d-flex justify-content-between">
                            <h6 class="mb-3 flex-grow-1" style="min-width:0">
                                <span class="badge bg-secondary me-2">{{ $index + 1 }}</span>
                                @if($question->image_path)
                                    <img src="{{ asset('storage/'.$question->image_path) }}" class="img-fluid d-block my-2" alt="صورة السؤال">
                                @endif
                                {!! \App\Support\RichText::html($question->question) !!}
                            </h6>
                            <span class="text-muted small">{{ $question->marks }} درجة</span>
                        </div>

                        @if($question->type === 'multiple_choice')
                            @foreach($question->getOptionsArray() as $opt)
                                <div class="form-check">
                                    <input class="form-check-input" type="radio"
                                           name="answers[{{ $question->id }}]"
                                           @checked($saved !== null && $normalize($saved) === $normalize($opt))
                                           id="q{{ $question->id }}_{{ $loop->index }}"
                                           value="{{ \App\Support\RichText::isRich($opt) ? '#opt:'.$loop->index : $opt }}">
                                    <label class="form-check-label" for="q{{ $question->id }}_{{ $loop->index }}">{!! \App\Support\RichText::html($opt) !!}</label>
                                </div>
                            @endforeach
                        @elseif($question->type === 'true_false')
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="answers[{{ $question->id }}]"
                                       @checked($saved === 'صح')
                                       id="q{{ $question->id }}_true" value="صح">
                                <label class="form-check-label" for="q{{ $question->id }}_true">صح</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="answers[{{ $question->id }}]"
                                       @checked($saved === 'خطأ')
                                       id="q{{ $question->id }}_false" value="خطأ">
                                <label class="form-check-label" for="q{{ $question->id }}_false">خطأ</label>
                            </div>
                        @elseif($question->type === 'short_answer')
                            <input type="text" class="form-control" name="answers[{{ $question->id }}]"
                                   maxlength="20000" placeholder="اكتب إجابتك" value="{{ $saved }}">
                        @else
                            <textarea class="form-control" rows="4" name="answers[{{ $question->id }}]"
                                      maxlength="20000" placeholder="اكتب إجابتك">{{ "\n".$saved }}</textarea>
                        @endif
                    </div>
                </div>
            @endforeach

            <div class="d-flex justify-content-end mb-5">
                <button type="submit" class="btn btn-success" id="exam-submit-btn">
                    <i class="bi bi-check-circle me-1"></i>تسليم الاختبار
                </button>
            </div>
        </form>

        {{-- === Anti-cheat (ac) === full-screen lock overlay (hidden until triggered) --}}
        <div id="exam-lock-overlay" style="display:none;position:fixed;inset:0;z-index:2000;background:rgba(33,37,41,.92);color:#fff;align-items:center;justify-content:center;text-align:center;padding:24px;">
            <div>
                <i class="bi bi-lock-fill" style="font-size:3rem;color:#af6900;"></i>
                <h4 class="mt-3 mb-2" id="exam-lock-title">تم قفل الاختبار</h4>
                <p class="mb-3" id="exam-lock-message">تم فتح هذا الاختبار في نافذة أو جهاز آخر.</p>
                <a href="{{ route('student.exams') }}" class="btn btn-light btn-sm" id="exam-lock-back" style="display:none;">العودة للاختبارات</a>
            </div>
        </div>
    @endif
</div>
@endsection

@if($attempt)
@push('scripts')
<script>
(function () {
    'use strict';

    var token = @json($sessionToken);
    var csrf = document.querySelector('meta[name="csrf-token"]').content;
    var saveUrl = {{ \Illuminate\Support\Js::from(route('student.exams.answers', $exam)) }};
    var beatUrl = {{ \Illuminate\Support\Js::from(route('student.exams.heartbeat', $exam)) }};
    var exitUrl = {{ \Illuminate\Support\Js::from(route('student.exams.exit-attempt', $exam)) }};
    var resultUrl = {{ \Illuminate\Support\Js::from(route('student.exams.result', $exam)) }};
    var threshold = {{ $exam->max_exit_attempts ?: \App\Http\Controllers\StudentExamController::AUTO_END_THRESHOLD }};
    var storageKey = 'exam-draft-{{ $attempt->id }}';
    var revision = {{ $revisionSeed }};
    var stored = @json($savedAnswers->map(fn ($answer) => (int) $answer->revision)->all());
    var pending = {};
    var textDue = {};
    var form = document.getElementById('exam-form');
    var bar = document.getElementById('exam-status');
    var timer = document.getElementById('exam-timer');
    var saveState = document.getElementById('exam-save-state');
    var fields = form.querySelectorAll('[name^="answers["]');
    var button = document.getElementById('exam-submit-btn');
    var remaining = @json($attempt->remainingMs());
    var deadline = remaining === null ? null : performance.now() + remaining;
    var clockRequest = 0;
    var appliedClock = 0;
    var saving = false;
    var submitting = false;
    var tries = 0;
    var expired = false;
    var locked = false;
    var finished = false;
    var exitEvents = [];
    var sendingExits = false;
    var exitTimer;
    var waitingExit;
    var unloading = false;
    var unloadTimer;
    var saveTimer;
    var failure = 'لم تُحفظ إجابتك الأخيرة بعد، وستُعاد المحاولة تلقائيًا.';
    var sessionExpired = 'انتهت جلسة الدخول. حدّث الصفحة وسجّل الدخول من جديد، فإجاباتك محفوظة على هذا الجهاز.';

    function headerOffset() {
        var header = document.querySelector('.header-navbar.fixed-top');
        if (header) { bar.style.top = Math.ceil(header.getBoundingClientRect().bottom) + 'px'; }
    }
    headerOffset();
    window.addEventListener('resize', headerOffset);
    if ('ResizeObserver' in window) {
        var header = document.querySelector('.header-navbar.fixed-top');
        if (header) { new ResizeObserver(headerOffset).observe(header); }
    }

    function setState(message) {
        if (saveState.textContent !== message) { saveState.textContent = message; }
    }

    function readDraft() {
        try { return JSON.parse(localStorage.getItem(storageKey)) || {}; }
        catch (error) { return {}; }
    }

    function updateDraft(confirmed) {
        try {
            var draft = readDraft();
            Object.keys(confirmed).forEach(function (id) {
                if (draft[id] && draft[id].revision <= confirmed[id]) { delete draft[id]; }
            });
            Object.keys(pending).forEach(function (id) {
                if (!draft[id] || draft[id].revision <= pending[id].revision) { draft[id] = pending[id]; }
            });
            if (Object.keys(draft).length) { localStorage.setItem(storageKey, JSON.stringify(draft)); }
            else { localStorage.removeItem(storageKey); }
        } catch (error) { /* Keep the in-memory draft when storage is unavailable. */ }
    }

    function questionId(field) {
        return field.name.slice(8, -1);
    }

    function formValue(field) {
        return field.value.replace(/\r\n|\r|\n/g, '\r\n');
    }

    var draft = readDraft();
    Array.prototype.forEach.call(fields, function (field) {
        var id = questionId(field);
        var edit = draft[id];
        if (!edit || edit.revision <= (stored[id] || 0)) { return; }
        if (field.type === 'radio') {
            field.checked = formValue(field) === edit.value;
            if (!field.checked) { return; }
        } else {
            field.value = edit.value;
        }
        pending[id] = edit;
        revision = Math.max(revision, edit.revision + 1);
    });
    updateDraft(stored);

    function payload(readyOnly) {
        var data = { token: token, answers: {}, revisions: {} };
        var now = performance.now();
        Object.keys(pending).forEach(function (id) {
            if (readyOnly && textDue[id] > now) { return; }
            data.answers[id] = pending[id].value;
            data.revisions[id] = pending[id].revision;
        });
        return data;
    }

    function post(url, data, keepalive, wait) {
        var body = JSON.stringify(data);
        var controller = 'AbortController' in window ? new AbortController() : null;
        var timeout = controller && setTimeout(function () { controller.abort(); }, wait || 10000);
        return fetch(url, {
            method: 'POST',
            signal: controller ? controller.signal : undefined,
            keepalive: !!keepalive && body.length <= 65536 && new Blob([body]).size <= 65536,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: body
        }).then(function (response) {
            if (!response.ok) { throw response.status; }
            return response.json();
        }).then(function (data) {
            clearTimeout(timeout);
            return data;
        }, function (error) {
            clearTimeout(timeout);
            throw error;
        });
    }

    function disableForm(disabled) {
        button.disabled = disabled;
        Array.prototype.forEach.call(fields, function (field) { field.disabled = disabled; });
    }

    function lockExam(title, message, showBack) {
        locked = true;
        document.getElementById('exam-lock-title').textContent = title;
        document.getElementById('exam-lock-message').textContent = message;
        document.getElementById('exam-lock-back').style.display = showBack ? 'inline-block' : 'none';
        document.getElementById('exam-lock-overlay').style.display = 'flex';
        disableForm(true);
    }

    function complete(url, delay) {
        if (finished) { return; }
        finished = true;
        locked = true;
        try { localStorage.removeItem(storageKey); } catch (error) { /* Storage is optional. */ }
        if (delay) { setTimeout(function () { window.location = url; }, delay); }
        else { window.location = url; }
    }

    function superseded() {
        lockExam('جلسة جديدة للاختبار', 'تم فتح هذا الاختبار في جلسة أحدث. هذه الجلسة لم تعد صالحة.', true);
    }

    function closed(response) {
        lockExam('الاختبار غير متاح', response.message, true);
    }

    // The server read the time between sending and now, so only move the deadline when it is outside that range.
    function correctClock(data, request, sentAt) {
        if (request < appliedClock || (data.remaining_ms !== null && typeof data.remaining_ms !== 'number')) { return; }
        appliedClock = request;
        if (data.remaining_ms === null) { deadline = null; }
        else {
            var latest = performance.now() + data.remaining_ms;
            deadline = Math.max(sentAt + data.remaining_ms, Math.min(deadline === null ? latest : deadline, latest));
        }
        tick();
    }

    function tick() {
        timer.hidden = deadline === null;
        if (deadline === null) { return; }
        var left = Math.max(0, deadline - performance.now());
        var seconds = Math.ceil(left / 1000);
        var hours = Math.floor(seconds / 3600);
        var minutes = Math.floor(seconds / 60) % 60;
        var display = (hours ? hours + ':' : '') + ('0' + minutes).slice(-2) + ':' + ('0' + seconds % 60).slice(-2);
        if (timer.textContent !== display) { timer.textContent = display; }
        timer.className = 'badge ' + (left < 60000 ? 'bg-danger text-white' : left < 300000 ? 'bg-warning text-dark' : 'bg-light text-dark');
        // Half a second later, so the request never reaches the server before its own deadline.
        if (performance.now() >= deadline + 500 && !locked) {
            expired = true;
            var data = payload(false);
            lockExam('انتهى وقت الاختبار', 'جارٍ تسليم إجاباتك المحفوظة…', false);
            if (!submitting) { submit(data); }
        }
    }

    function save() {
        if (saving || submitting || locked) { return; }
        var data = payload(true);
        if (!Object.keys(data.answers).length) { return; }
        var request = ++clockRequest;
        var sentAt = performance.now();
        saving = true;
        setState('جارٍ الحفظ…');
        post(saveUrl, data).then(function (response) {
            if (finished) { return; }
            if (response.status === 'submitted') { complete(resultUrl); return; }
            if (locked && !expired) { return; }
            if (response.status === 'superseded') {
                if (!expired) { superseded(); }
                return;
            }
            if (response.status === 'closed') { closed(response); return; }
            if (response.status !== 'saved') { throw new Error(); }
            Object.keys(data.revisions).forEach(function (id) {
                if (pending[id] && pending[id].revision === data.revisions[id]) {
                    delete pending[id];
                    delete textDue[id];
                }
            });
            updateDraft(data.revisions);
            setState(Object.keys(pending).length ? 'جارٍ الحفظ…' : 'حُفظت جميع الإجابات');
            correctClock(response, request, sentAt);
            saving = false;
            save();
        }).catch(function (error) {
            saving = false;
            if (!locked) { setState(error === 401 || error === 419 ? sessionExpired : failure); }
        });
    }

    function edit(event) {
        var field = event.target;
        if (field.name.indexOf('answers[') !== 0 || locked || submitting) { return; }
        var choice = field.type === 'radio';
        if (choice !== (event.type === 'change')) { return; }
        var id = questionId(field);
        pending[id] = { value: formValue(field), revision: revision++ };
        textDue[id] = performance.now() + (choice ? 0 : 800);
        updateDraft({});
        setState('جارٍ الحفظ…');
        if (choice) { save(); }
        else {
            clearTimeout(saveTimer);
            saveTimer = setTimeout(save, 800);
        }
    }

    function submit(data) {
        if (finished) { return; }
        var sentAt = performance.now();
        submitting = true;
        disableForm(true);
        // At time end retry fast while the server still accepts answers, then wait longer for a slow connection.
        post(form.action, data, false, expired ? Math.min(3000 * ++tries, 15000) : 15000).then(function (response) {
            if (response.status === 'submitted' && response.url) { complete(response.url); return; }
            if (response.status === 'closed') { closed(response); return; }
            if (response.status === 'superseded' && response.url) { window.location = response.url; return; }
            throw new Error();
        }).catch(function (error) {
            if (finished) { return; }
            if (expired) {
                if (error === 401 || error === 419) {
                    document.getElementById('exam-lock-message').textContent = sessionExpired;
                }
                setTimeout(function () { submit(data); }, Math.max(0, 3000 - (performance.now() - sentAt)));
            } else {
                submitting = false;
                if (locked) { return; }
                disableForm(false);
                setState('تعذّر التسليم. تحقق من الاتصال ثم حاول مرة أخرى.');
                tick();
            }
        });
    }

    form.addEventListener('input', edit);
    form.addEventListener('change', edit);
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (locked || submitting) { return; }
        var question = 'هل أنت متأكد من تسليم الاختبار؟';
        (window.vcConfirm ? window.vcConfirm({ title: question }) : Promise.resolve({ isConfirmed: window.confirm(question) })).then(function (result) {
            if (result.isConfirmed && !locked && !submitting) { submit(payload(false)); }
        });
    });

    function sendExits(leaving) {
        if (!exitEvents.length || finished || (sendingExits && !leaving)) { return; }
        var data = payload(false);
        data.events = exitEvents.slice();
        if (!leaving) { sendingExits = true; }
        post(exitUrl, data, true).then(function (response) {
            if (typeof response.logged !== 'boolean') { throw new Error(); }
            var last = data.events[data.events.length - 1].event;
            exitEvents = exitEvents.filter(function (event) { return event.event > last; });
            if (response.auto_ended) {
                lockExam('تم إنهاء الاختبار تلقائيًا',
                    'بلغ عدد محاولات الخروج الحد المسموح به (' + threshold + ')، وسُلِّم الاختبار.', true);
                complete(resultUrl, 2500);
            } else if (response.status === 'submitted') {
                complete(resultUrl);
            }
            if (!leaving) {
                sendingExits = false;
                sendExits(false);
            }
        }).catch(function () {
            if (!leaving) { sendingExits = false; }
        });
    }

    function reportExit(type) {
        if (locked || submitting) { return; }
        exitEvents.push({ type: type, event: revision++ });
        sendExits(type === 'page_closed');
    }

    function scheduleExit(type, delay) {
        if (locked || submitting) { return; }
        if (type === 'window_blur' && (unloading || waitingExit || document.visibilityState === 'hidden')) { return; }
        clearTimeout(exitTimer);
        waitingExit = type;
        exitTimer = setTimeout(function () {
            waitingExit = null;
            reportExit(type);
        }, delay);
    }

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            scheduleExit('tab_hidden', 100);
        } else {
            heartbeat();
        }
    });
    window.addEventListener('blur', function () {
        scheduleExit('window_blur', 3000);
    });
    window.addEventListener('beforeunload', function (event) {
        if (locked || submitting) { return; }
        unloading = true;
        clearTimeout(unloadTimer);
        unloadTimer = setTimeout(function () { unloading = false; }, 1000);
        event.preventDefault();
        event.returnValue = '';
    });
    window.addEventListener('pagehide', function () {
        clearTimeout(exitTimer);
        waitingExit = null;
        reportExit('page_closed');
    });
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) { window.location.reload(); }
    });
    history.pushState(null, '', location.href);
    window.addEventListener('popstate', function () {
        if (locked || submitting) { return; }
        reportExit('back_navigation');
        if (!locked) { history.pushState(null, '', location.href); }
    });

    if ('BroadcastChannel' in window) {
        var channel = new BroadcastChannel('exam-{{ $exam->id }}');
        channel.postMessage({ claim: token });
        channel.onmessage = function (event) {
            if (!locked && !submitting && event.data && event.data.claim && event.data.claim !== token) {
                reportExit('multi_tab');
                superseded();
            }
        };
    }

    var beating = false;
    function heartbeat() {
        sendExits(false);
        if (beating || locked) { return; }
        beating = true;
        var request = ++clockRequest;
        var sentAt = performance.now();
        post(beatUrl, { token: token, visible: document.visibilityState === 'visible' }).then(function (response) {
            beating = false;
            if (locked) { return; }
            if (response.valid) { correctClock(response, request, sentAt); }
            else if (response.reason === 'submitted') { complete(resultUrl); }
            else if (response.reason === 'superseded') { superseded(); }
        }).catch(function (error) {
            beating = false;
            if (error === 401 || error === 419) { setState(sessionExpired); }
        });
    }

    window.addEventListener('online', function () {
        heartbeat();
        save();
    });
    setInterval(save, 3000);
    setInterval(heartbeat, 5000);
    setInterval(tick, 200);
    tick();
    save();
})();
</script>
@endpush
@endif
