@extends('layouts.admin')

@section('title', 'نتيجة ' . $exam->title)

@section('content')
@php
    $percentage = $attempt->percentage ?? 0;
@endphp
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0">نتيجة الاختبار</h1>
        <a href="{{ route('student.exams') }}" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-right me-1"></i>رجوع للاختبارات
        </a>
    </div>

    @if(session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    @if($attempt->time_ended)
        <p class="alert alert-info">انتهى وقت الاختبار، وسُلِّمت إجاباتك المحفوظة تلقائيًا.</p>
    @endif

    <div class="card mb-4">
        <div class="card-body">
            <h5 class="mb-1">{{ $exam->title }}</h5>
            <small class="text-muted">{{ $exam->subject->name ?? '-' }}</small>
            @if($history->count() > 1)
                <small class="text-muted d-block">المحاولة {{ $attempt->attempt_number }}</small>
            @endif

            @if($attempt->status === 'graded')
                <div class="mt-3 d-flex align-items-center gap-3">
                    <span class="badge bg-{{ $percentage >= 50 ? 'success' : 'danger' }} fs-5">
                        {{ rtrim(rtrim(number_format($attempt->score ?? 0, 2), '0'), '.') }}/{{ $exam->total_marks }}
                    </span>
                    <span class="fw-bold">{{ number_format($percentage, 1) }}%</span>
                    <span class="text-muted">{{ $attempt->getGradeLabel() }}</span>
                </div>
            @elseif($attempt->status === 'submitted')
                <div class="alert alert-info mt-3 mb-0">
                    <i class="bi bi-hourglass-split me-1"></i>
                    بانتظار التصحيح: ستظهر درجتك النهائية بعد أن يصحّح المعلم بقية الإجابات.
                </div>
            @endif
        </div>
    </div>

    @if($history->count() > 1)
        <div class="card mb-4">
            <div class="card-header">المحاولات</div>
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead>
                        <tr>
                            <th>المحاولة</th>
                            <th>وقت التسليم</th>
                            <th>الدرجة</th>
                            <th>النتيجة</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($history as $row)
                            <tr>
                                <td>{{ $row->attempt_number }}</td>
                                <td>{{ $row->submitted_at?->format('Y-m-d H:i') ?? '—' }}</td>
                                <td>
                                    {{ $row->status === 'graded' ? $row->score : $row->status_label }}
                                    @if($row->status === 'graded' && $row->is($counted))
                                        <span class="badge bg-info">الدرجة المحتسبة</span>
                                    @endif
                                </td>
                                <td>
                                    @if($row->submitted_at)
                                        <a href="{{ route('student.exams.result', ['exam' => $exam, 'attempt' => $row->attempt_number]) }}">عرض النتيجة</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if($canTake)
        <a href="{{ route('student.exams.show', $exam) }}" class="btn btn-primary mb-3">محاولة جديدة</a>
        <p class="text-muted">تُحتسب أعلى درجة في محاولاتك.</p>
    @endif

    @if($hideReview)
        <p class="text-muted">تظهر مراجعة الإجابات بعد استخدام جميع المحاولات أو انتهاء الاختبار.</p>
    @elseif($exam->show_results || $attempt->status === 'graded')
        <div class="card">
            <div class="card-header">مراجعة الإجابات</div>
            <div class="card-body">
                @foreach($attempt->answers->sortBy(fn ($a) => $a->question->order) as $index => $ans)
                    @php $q = $ans->question; @endphp
                    @php $passage = $q->sourcePassage(); @endphp
                    @if ($passage && $passage->id !== ($shownPassageId ?? null))
                        @include('partials.qb-passage', ['passageText' => $passage->passage_text, 'passageImage' => $passage->passage_image])
                    @endif
                    @php $shownPassageId = $passage?->id; @endphp
                    <div class="border rounded p-3 mb-3">
                        <div class="d-flex justify-content-between align-items-start" style="gap:.75rem">
                            <h6 class="mb-2 flex-grow-1" style="min-width:0">
                                {{ $loop->iteration }}.
                                @if($q->image_path)
                                    <img src="{{ asset('storage/'.$q->image_path) }}" class="img-fluid d-block my-2" style="max-height:320px" alt="صورة السؤال">
                                @endif
                                {!! \App\Support\RichText::html($q->question) !!}
                            </h6>
                            @if(! $q->isAutoGradable())
                                <span class="badge bg-secondary badge-secondary flex-shrink-0 align-self-start">
                                    @if($attempt->status === 'graded' && $ans->marks_obtained !== null)
                                        <span dir="ltr">{{ (float) $ans->marks_obtained }} / {{ (float) $q->marks }}</span>
                                    @else
                                        بانتظار التصحيح
                                    @endif
                                </span>
                            @elseif($ans->is_correct === true)
                                <span class="badge bg-success badge-success flex-shrink-0 align-self-start">صحيحة</span>
                            @elseif($ans->is_correct === false)
                                <span class="badge bg-danger badge-danger flex-shrink-0 align-self-start">خاطئة</span>
                            @else
                                <span class="badge bg-secondary badge-secondary flex-shrink-0 align-self-start">بانتظار التصحيح</span>
                            @endif
                        </div>
                        <div class="mb-1 small"><span class="text-muted">إجابتك:</span> {!! \App\Support\RichText::html($q->isAutoGradable() ? ($ans->answer ?: '—') : \App\Support\RichText::fromPlain($ans->answer ?? '—')) !!}</div>
                        @if(! $q->isAutoGradable() && $attempt->status === 'graded' && $ans->feedback)
                            <p class="mb-0 small text-info">{{ $ans->feedback }}</p>
                        @endif
                        @if($exam->show_results && $q->isAutoGradable() && $q->correctAnswerText())
                            <div class="mb-0 small text-success"><span class="text-muted">الإجابة الصحيحة:</span> {!! \App\Support\RichText::html($q->correctAnswerText()) !!}</div>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
    try { localStorage.removeItem('exam-draft-{{ $attempt->id }}'); }
    catch (error) { /* Storage is optional. */ }
</script>
@endpush
