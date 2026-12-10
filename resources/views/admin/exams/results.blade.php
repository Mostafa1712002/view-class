@extends('layouts.admin')

@section('title', 'نتائج الاختبار')

@section('content')
<div class="container-fluid">

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <div>
            <h1 class="h3 mb-1">نتائج الاختبار: {{ $exam->title }}</h1>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item"><a href="{{ route($routePrefix . '.index') }}">الاختبارات</a></li>
                    <li class="breadcrumb-item"><a href="{{ route($routePrefix . '.show', $exam) }}">{{ $exam->title }}</a></li>
                    <li class="breadcrumb-item active">النتائج</li>
                </ol>
            </nav>
        </div>
        <a href="{{ route($routePrefix . '.show', $exam) }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-right me-1"></i>
            العودة للاختبار
        </a>
    </div>

    <div class="card mb-4"><div class="card-body">
        <h2 class="h5">{{ __('exam_transfer.title') }}</h2>
        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
        <form method="POST" action="{{ route($routePrefix.'.push-to-grade-report', $exam) }}" class="row g-3">
            @csrf
            <div class="col-md-5">
                <label for="transfer-report" class="form-label">{{ __('exam_transfer.report') }}</label>
                <select id="transfer-report" name="grade_report_id" class="form-select" required>
                    <option value="">{{ __('exam_transfer.choose') }}</option>
                    @foreach($gradeReports as $report)
                        <option value="{{ $report->id }}">{{ $report->title }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-5">
                <label for="transfer-column" class="form-label">{{ __('exam_transfer.column') }}</label>
                <select id="transfer-column" name="grade_report_column_id" class="form-select" required disabled></select>
            </div>
            <div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary" type="submit">{{ __('exam_transfer.submit') }}</button></div>
        </form>
    </div></div>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const reports = @json($gradeReports->mapWithKeys(fn ($report) => [$report->id => $report->columns]));
            const report = document.getElementById('transfer-report');
            const column = document.getElementById('transfer-column');
            report.addEventListener('change', function () {
                column.replaceChildren();
                (reports[report.value] || []).forEach(function (item) {
                    column.add(new Option(item.title + ' (' + item.max_score + ')', item.id));
                });
                column.disabled = !column.options.length;
            });
        });
    </script>

    {{-- Summary Cards --}}
    <div class="row mb-4">
        <div class="col-md-3">
            <div class="card bg-primary text-white">
                <div class="card-body text-center">
                    <h2 class="mb-0">{{ $counted->count() }}</h2>
                    <small>إجمالي الطلاب</small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-success text-white">
                <div class="card-body text-center">
                    <h2 class="mb-0">{{ $counted->where('status', 'graded')->count() }}</h2>
                    <small>تم تصحيحهم</small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-info text-white">
                <div class="card-body text-center">
                    <h2 class="mb-0">{{ number_format($counted->where('status', 'graded')->avg('percentage') ?? 0, 1) }}%</h2>
                    <small>متوسط الدرجات</small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-warning text-dark">
                <div class="card-body text-center">
                    @php
                        $graded = $counted->where('status', 'graded');
                        $passRate = $graded->count() > 0 && $exam->pass_marks
                            ? ($graded->where('score', '>=', $exam->pass_marks)->count() / $graded->count()) * 100
                            : 0;
                    @endphp
                    <h2 class="mb-0">{{ number_format($passRate, 1) }}%</h2>
                    <small>نسبة الطلاب الناجحين</small>
                </div>
            </div>
        </div>
    </div>

    {{-- Results Table --}}
    <div class="card">
        <div class="card-header">
            <h5 class="mb-0">تفاصيل النتائج</h5>
        </div>
        <div class="card-body">
            @if($awaiting = $exam->studentExams->where('status', 'submitted')->count())
                <p>بانتظار التصحيح ({{ $awaiting }})</p>
            @endif
            @if($exam->studentExams->count() > 0)
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>اسم الطالب</th>
                                <th>@lang('common.status')</th>
                                <th>بدأ في</th>
                                <th>سلم في</th>
                                <th>@lang('common.grade')</th>
                                <th>النسبة</th>
                                <th>التقدير</th>
                                <th>النتيجة</th>
                                <th>@lang('common.actions')</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($exam->studentExams->sortByDesc('percentage') as $index => $studentExam)
                                <tr>
                                    <td>{{ $index + 1 }}</td>
                                    <td>
                                        {{ $studentExam->student->name ?? '-' }}
                                        @if($multipleAttempts)
                                            ({{ $studentExam->attempt_number }})
                                            @if($studentExam->status === 'graded' && $counted->contains($studentExam))
                                                <span class="badge bg-info">الدرجة المحتسبة</span>
                                            @endif
                                        @endif
                                    </td>
                                    <td>
                                        <span class="badge {{ $studentExam->status_class }}">
                                            {{ $studentExam->status_label }}
                                        </span>
                                    </td>
                                    <td>{{ $studentExam->started_at?->format('m/d H:i') ?? '-' }}</td>
                                    <td>
                                        {{ $studentExam->submitted_at?->format('m/d H:i') ?? '-' }}
                                        @if($studentExam->time_ended)
                                            <div><span class="badge bg-warning text-dark">سُلِّم تلقائيًا عند انتهاء الوقت</span></div>
                                        @endif
                                    </td>
                                    <td>
                                        @if($studentExam->status === 'submitted')
                                            {{ $studentExam->status_label }}
                                        @else
                                            {{ $studentExam->score !== null ? number_format($studentExam->score, 1) : '-' }}
                                            / {{ number_format($exam->total_marks, 1) }}
                                        @endif
                                    </td>
                                    <td>
                                        @if($studentExam->status !== 'submitted' && $studentExam->percentage !== null)
                                            <div class="progress" style="height: 20px;">
                                                <div class="progress-bar {{ $studentExam->percentage >= 60 ? 'bg-success' : 'bg-danger' }}"
                                                     style="width: {{ $studentExam->percentage }}%">
                                                    {{ number_format($studentExam->percentage, 1) }}%
                                                </div>
                                            </div>
                                        @else
                                            -
                                        @endif
                                    </td>
                                    <td>{{ $studentExam->status === 'submitted' ? '-' : $studentExam->getGradeLabel() }}</td>
                                    <td>
                                        @if($studentExam->status === 'graded')
                                            @if($studentExam->isPassed())
                                                <span class="badge bg-success">ناجح</span>
                                            @else
                                                <span class="badge bg-danger">راسب</span>
                                            @endif
                                        @else
                                            -
                                        @endif
                                    </td>
                                    <td>
                                        <div class="d-flex gap-1 flex-wrap">
                                            <button type="button" class="btn btn-sm btn-outline-info" data-toggle="modal" data-bs-toggle="modal" data-target="#answersModal{{ $studentExam->id }}" data-bs-target="#answersModal{{ $studentExam->id }}">
                                                <i class="bi bi-eye"></i>
                                                عرض الإجابات
                                            </button>

                                            @if($canMark && $studentExam->submitted_at && $studentExam->manualAnswers()->isNotEmpty())
                                                <a class="btn btn-sm btn-outline-primary" href="{{ route($routePrefix . '.attempts.marking', [$exam, $studentExam]) }}">
                                                    {{ $studentExam->status === 'graded' ? 'تعديل التصحيح' : 'تصحيح الإجابات' }}
                                                </a>
                                            @endif

                                            {{-- === Anti-cheat (ac) — Trello #229 ===
                                                 Re-open control: only for attempts auto-locked by the
                                                 tab-exit limit, and only for users allowed to edit exams. --}}
                                            @if($studentExam->auto_ended && auth()->user()->canDo('exams.edit'))
                                                <form method="POST" action="{{ route($routePrefix . '.attempts.reopen', [$exam, $studentExam]) }}"
                                                      onsubmit="return confirm('سيتم إعادة فتح الاختبار لهذا الطالب وتصفير عدّاد محاولات الخروج. هل تريد المتابعة؟');">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-warning">
                                                        <i class="bi bi-unlock"></i>
                                                        إعادة فتح الاختبار
                                                    </button>
                                                </form>
                                            @elseif($studentExam->auto_ended)
                                                <span class="badge bg-danger align-self-center">
                                                    <i class="bi bi-lock-fill"></i> مُقفل
                                                </span>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- Answers windows: outside the table, because a question may contain a table itself --}}
                @foreach($exam->studentExams->sortByDesc('percentage') as $index => $studentExam)
                <div class="modal fade" id="answersModal{{ $studentExam->id }}" tabindex="-1">
                    <div class="modal-dialog modal-lg">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title">إجابات {{ $studentExam->student->name ?? 'الطالب' }}</h5>
                                <button type="button" class="btn-close" data-dismiss="modal" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                @php $shownPassageId = null; @endphp
                                @foreach($studentExam->answers as $answer)
                                    @php $passage = $answer->question->sourcePassage(); @endphp
                                    @if ($passage && $passage->id !== $shownPassageId)
                                        @include('partials.qb-passage', ['passageText' => $passage->passage_text, 'passageImage' => $passage->passage_image])
                                    @endif
                                    @php $shownPassageId = $passage?->id; @endphp
                                    <div class="border rounded p-3 mb-3">
                                        <div class="d-flex justify-content-between mb-2">
                                            <span class="badge bg-secondary">السؤال {{ $loop->iteration }}</span>
                                            <span class="badge {{ $answer->is_correct ? 'bg-success' : ($answer->is_correct === false ? 'bg-danger' : 'bg-warning') }}">
                                                {{ $answer->marks_obtained ?? 0 }} / {{ $answer->question->marks }}
                                            </span>
                                        </div>
                                        @if($answer->question->image_path)
                                            <img src="{{ asset('storage/'.$answer->question->image_path) }}" class="img-fluid d-block mb-2" style="max-height:320px" alt="صورة السؤال">
                                        @endif
                                        <div class="mb-2 font-weight-bold">{!! \App\Support\RichText::html($answer->question->question) !!}</div>
                                        <div class="mb-1">
                                            <span class="text-muted">إجابة الطالب:</span>
                                            {!! \App\Support\RichText::html($answer->question->isAutoGradable() ? ($answer->answer ?? 'لم يجب') : \App\Support\RichText::fromPlain($answer->answer ?? 'لم يجب')) !!}
                                        </div>
                                        @if($answer->question->correctAnswerText())
                                            <div class="mb-0 text-success">
                                                <span class="text-muted">الإجابة الصحيحة:</span>
                                                {!! \App\Support\RichText::html($answer->question->correctAnswerText()) !!}
                                            </div>
                                        @endif
                                        @if($answer->feedback)
                                            <hr>
                                            <p class="mb-0 text-info">
                                                <i class="bi bi-chat-dots me-1"></i>
                                                {{ $answer->feedback }}
                                            </p>
                                        @endif
                                    </div>
                                @endforeach

                                @if($studentExam->teacher_feedback)
                                    <div class="alert alert-info">
                                        <strong>ملاحظات المعلم:</strong>
                                        {{ $studentExam->teacher_feedback }}
                                    </div>
                                @endif
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-dismiss="modal" data-bs-dismiss="modal">إغلاق</button>
                            </div>
                        </div>
                    </div>
                </div>
                @endforeach
            @else
                <div class="text-center py-5">
                    <i class="bi bi-clipboard-x display-1 text-muted"></i>
                    <p class="mt-3 text-muted">لا توجد نتائج بعد</p>
                </div>
            @endif
        </div>
    </div>

    {{-- === Anti-cheat (ac) === Exit-attempts log --}}
    @php
        $allExitAttempts = $exam->studentExams->flatMap->exitAttempts;
        $typeLabels = \App\Models\ExamExitAttempt::TYPES;
    @endphp
    <div class="card mt-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="bi bi-shield-exclamation me-1"></i>سجل محاولات الخروج / الغش</h5>
            <span class="badge bg-danger">{{ $allExitAttempts->where('attempt_type', '!=', 'refresh')->count() }} محاولة</span>
        </div>
        <div class="card-body">
            @if($allExitAttempts->count() > 0)
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>اسم الطالب</th>
                                <th>الاختبار</th>
                                <th>وقت المحاولة</th>
                                <th>نوع المحاولة</th>
                                <th>عدد المحاولات</th>
                                <th>إنهاء تلقائي؟</th>
                                <th>الجهاز</th>
                                <th>المتصفح</th>
                            </tr>
                        </thead>
                        <tbody>
                            @php $row = 0; @endphp
                            @foreach($exam->studentExams as $studentExam)
                                @foreach($studentExam->exitAttempts as $attempt)
                                    <tr>
                                        <td>{{ ++$row }}</td>
                                        <td>
                                            {{ $studentExam->student->name ?? '-' }}
                                            @if($multipleAttempts) ({{ $studentExam->attempt_number }}) @endif
                                        </td>
                                        <td>{{ $exam->title }}</td>
                                        <td>{{ $attempt->occurred_at?->format('Y/m/d H:i:s') ?? '-' }}</td>
                                        <td>
                                            <span class="badge bg-warning text-dark">
                                                {{ $typeLabels[$attempt->attempt_type] ?? $attempt->attempt_type }}
                                            </span>
                                        </td>
                                        <td>{{ $attempt->attempt_count }}</td>
                                        <td>
                                            @if($attempt->auto_ended)
                                                <span class="badge bg-danger">نعم</span>
                                            @else
                                                <span class="badge bg-secondary">لا</span>
                                            @endif
                                        </td>
                                        <td>{{ $attempt->device ?? '-' }}</td>
                                        <td>{{ $attempt->browser ?? '-' }}</td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="text-center py-4">
                    <i class="bi bi-shield-check display-4 text-success"></i>
                    <p class="mt-3 mb-0 text-muted">لا توجد محاولات خروج مسجلة لهذا الاختبار.</p>
                </div>
            @endif
        </div>
    </div>

    {{-- Grade Distribution Chart --}}
    @if($counted->where('status', 'graded')->count() > 0)
        <div class="card mt-4">
            <div class="card-header">
                <h5 class="mb-0">توزيع الدرجات</h5>
            </div>
            <div class="card-body">
                @php
                    $graded = $counted->where('status', 'graded');
                    $distribution = [
                        'ممتاز (90+)' => $graded->where('percentage', '>=', 90)->count(),
                        'جيد جداً (80-89)' => $graded->whereBetween('percentage', [80, 89.99])->count(),
                        'جيد (70-79)' => $graded->whereBetween('percentage', [70, 79.99])->count(),
                        'مقبول (60-69)' => $graded->whereBetween('percentage', [60, 69.99])->count(),
                        'راسب (<60)' => $graded->where('percentage', '<', 60)->count(),
                    ];
                @endphp
                <div class="row">
                    @foreach($distribution as $label => $count)
                        <div class="col">
                            <div class="text-center">
                                <h3 class="mb-0">{{ $count }}</h3>
                                <small class="text-muted">{{ $label }}</small>
                                <div class="progress mt-2" style="height: 10px;">
                                    <div class="progress-bar" style="width: {{ $graded->count() > 0 ? ($count / $graded->count()) * 100 : 0 }}%"></div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif
</div>
@endsection
