@extends('layouts.admin')

@section('title', 'تصحيح الإجابات')

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center flex-wrap mb-4">
        <div>
            <h1 class="h3 mb-1">{{ $studentExam->status === 'graded' ? 'تعديل التصحيح' : 'تصحيح الإجابات' }}</h1>
            <div>{{ $exam->title }} — {{ $studentExam->student?->name ?? '-' }}</div>
            @if($multipleAttempts)
                <div>المحاولة {{ $studentExam->attempt_number }}</div>
            @endif
        </div>
        <a href="{{ route($routePrefix . '.results', $exam) }}" class="btn btn-outline-secondary mt-2">العودة إلى النتائج</a>
    </div>

    <p>مجموع درجات التصحيح الآلي: {{ (float) $studentExam->answers->diff($manual)->sum('marks_obtained') }}</p>

    <form method="POST" action="{{ route($routePrefix . '.attempts.mark', [$exam, $studentExam]) }}" novalidate>
        @csrf
        @method('PUT')
        <input type="hidden" name="submitted_at" value="{{ is_string(old('submitted_at')) ? old('submitted_at') : $studentExam->submitted_at->toDateTimeString() }}">
        @foreach(['submitted_at', 'marks', 'feedback'] as $field)
            @error($field)
                <p class="alert alert-danger">{{ $message }}</p>
            @enderror
        @endforeach

        @foreach($manual as $answer)
            @php
                $question = $answer->question;
                $passage = $question->sourcePassage();
                $markField = 'marks.' . $answer->id;
                $feedbackField = 'feedback.' . $answer->id;
                $mark = old($markField, $answer->marks_obtained ?? ($answer->answer === null || $answer->answer === '' ? 0 : null));
            @endphp

            <div class="card mb-3">
                <div class="card-header">السؤال {{ $loop->iteration }}</div>
                <div class="card-body" style="overflow-wrap: anywhere">
                    @if($passage && $passage->id !== ($shownPassageId ?? null))
                        @include('partials.qb-passage', ['passageText' => $passage->passage_text, 'passageImage' => $passage->passage_image])
                    @endif
                    @php $shownPassageId = $passage?->id; @endphp
                    @if($question->image_path)
                        <img src="{{ asset('storage/'.$question->image_path) }}" class="img-fluid d-block mb-2" style="max-height:320px" alt="صورة السؤال">
                    @endif
                    <div class="mb-3 font-weight-bold">{!! \App\Support\RichText::html($question->question) !!}</div>
                    <div class="mb-2">
                        <span class="text-muted">إجابة الطالب:</span>
                        {!! \App\Support\RichText::html(\App\Support\RichText::fromPlain($answer->answer === null || $answer->answer === '' ? 'لم يُجب' : $answer->answer)) !!}
                    </div>
                    @if($question->correctAnswerText() !== null && $question->correctAnswerText() !== '')
                        <div class="mb-3">
                            <span class="text-muted">الإجابة النموذجية:</span>
                            {!! \App\Support\RichText::html($question->correctAnswerText()) !!}
                        </div>
                    @endif
                    <div class="row">
                        <div class="col-sm-4 mb-3">
                            <label for="mark-{{ $answer->id }}" class="form-label">الدرجة (من {{ (float) $question->marks }})</label>
                            <input id="mark-{{ $answer->id }}" name="marks[{{ $answer->id }}]"
                                   type="{{ is_string($mark) && ! is_numeric($mark) ? 'text' : 'number' }}"
                                   inputmode="decimal" min="0" max="{{ $question->marks }}" step="any"
                                   class="form-control @error($markField) is-invalid @enderror"
                                   value="{{ is_scalar($mark) ? $mark : '' }}">
                            @error($markField)
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-8 mb-3">
                            <label for="feedback-{{ $answer->id }}" class="form-label">ملاحظة (اختيارية)</label>
                            <textarea id="feedback-{{ $answer->id }}" name="feedback[{{ $answer->id }}]" rows="2" maxlength="2000"
                                      class="form-control @error($feedbackField) is-invalid @enderror">{{ is_string(old($feedbackField, $answer->feedback)) ? old($feedbackField, $answer->feedback) : '' }}</textarea>
                            @error($feedbackField)
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </div>
            </div>
        @endforeach

        <button type="submit" class="btn btn-primary">حفظ التصحيح</button>
    </form>
</div>
@endsection
