@extends('layouts.admin')

@section('title', 'تعديل السؤال')

@section('content')
@php
    use App\Support\RichText;
    $rich = RichText::isRich($question->question) || collect($question->options)->contains(fn ($option) => RichText::isRich($option));
@endphp
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <div>
            <h1 class="h3 mb-1">تعديل السؤال</h1>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item"><a href="{{ route($routePrefix . '.index') }}">الاختبارات</a></li>
                    <li class="breadcrumb-item"><a href="{{ route($routePrefix . '.show', $exam) }}">{{ $exam->title }}</a></li>
                    <li class="breadcrumb-item"><a href="{{ route($routePrefix . '.questions.index', $exam) }}">الأسئلة</a></li>
                    <li class="breadcrumb-item active">تعديل</li>
                </ol>
            </nav>
        </div>
        <a href="{{ route($routePrefix . '.questions.index', $exam) }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-right me-1"></i>
            العودة للأسئلة
        </a>
    </div>

    <div class="card">
        <div class="card-body">
            <form action="{{ route($routePrefix . '.questions.update', [$exam, $question]) }}" method="POST" id="questionForm" @if($rich) data-rich-form @endif>
                @csrf
                @method('PUT')
                @if($rich)<input type="hidden" name="content_format" value="html">@endif

                <div class="row">
                    <div class="col-md-8">
                        <div class="mb-3">
                            <label class="form-label">نص السؤال <span class="text-danger">*</span></label>
                            @if($question->image_path)
                                <img src="{{ asset('storage/'.$question->image_path) }}" class="img-fluid d-block mb-2" style="max-height:320px" alt="صورة السؤال">
                            @endif
                            @if($rich)
                                <textarea name="question" class="form-control @error('question') is-invalid @enderror" rows="6" data-rich-editor>{{ old('question', RichText::toEditor($question->question)) }}</textarea>
                            @else
                                <textarea name="question" class="form-control @error('question') is-invalid @enderror" rows="3" @required(! $question->image_path)>{{ old('question', $question->question) }}</textarea>
                            @endif
                            @error('question')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">نوع السؤال <span class="text-danger">*</span></label>
                                <select name="type" id="questionType" class="form-select @error('type') is-invalid @enderror" required>
                                    @foreach(\App\Models\ExamQuestion::TYPES as $key => $label)
                                        <option value="{{ $key }}" {{ old('type', $question->type) == $key ? 'selected' : '' }}>
                                            {{ $label }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('type')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-3 mb-3">
                                <label class="form-label">الدرجة <span class="text-danger">*</span></label>
                                <input type="number" name="marks" class="form-control @error('marks') is-invalid @enderror" value="{{ old('marks', $question->marks) }}" min="0.5" step="0.5" required>
                                @error('marks')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-3 mb-3">
                                <label class="form-label">الترتيب</label>
                                <input type="number" name="order" class="form-control @error('order') is-invalid @enderror" value="{{ old('order', $question->order) }}" min="0">
                                @error('order')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>

                        {{-- Multiple Choice Options --}}
                        <div id="multipleChoiceSection" class="mb-3">
                            @if($rich)
                                @include('partials.question-answers', [
                                    'field' => 'options',
                                    'correctField' => 'correct_option',
                                    'options' => old('content_format') ? array_map(fn ($option) => RichText::fromEditor($option), (array) old('options', [])) : ($question->options ?? []),
                                    'correct' => old('content_format') ? old('correct_option') : array_search($question->correct_answer, $question->options ?? [], true),
                                ])
                            @else
                            <label class="form-label">الخيارات <span class="text-danger">*</span></label>
                            <div id="optionsContainer">
                                @php
                                    $options = old('options', $question->options ?? []);
                                    $correctAnswer = old('correct_answer', $question->correct_answer);
                                @endphp
                                @foreach($options as $index => $option)
                                    <div class="input-group mb-2">
                                        <span class="input-group-text">{{ chr(65 + $index) }}</span>
                                        <input type="text" name="options[]" class="form-control" value="{{ $option }}" placeholder="الخيار {{ $index + 1 }}">
                                        <div class="input-group-text">
                                            <input type="radio" name="correct_option" value="{{ $index }}" {{ $correctAnswer === $option ? 'checked' : '' }}>
                                            <label class="ms-1 mb-0">صحيح</label>
                                        </div>
                                        @if($index >= 2)
                                            <button type="button" class="btn btn-outline-danger" onclick="this.parentElement.remove();">
                                                <i class="bi bi-x"></i>
                                            </button>
                                        @endif
                                    </div>
                                @endforeach
                                @if(count($options) < 2)
                                    @for($i = count($options); $i < 4; $i++)
                                        <div class="input-group mb-2">
                                            <span class="input-group-text">{{ chr(65 + $i) }}</span>
                                            <input type="text" name="options[]" class="form-control" placeholder="الخيار {{ $i + 1 }}">
                                            <div class="input-group-text">
                                                <input type="radio" name="correct_option" value="{{ $i }}">
                                                <label class="ms-1 mb-0">صحيح</label>
                                            </div>
                                        </div>
                                    @endfor
                                @endif
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="addOption()">
                                <i class="bi bi-plus me-1"></i>
                                إضافة خيار
                            </button>
                            @endif
                        </div>

                        {{-- True/False Options --}}
                        <div id="trueFalseSection" class="mb-3" style="display: none;">
                            <label class="form-label">الإجابة الصحيحة <span class="text-danger">*</span></label>
                            <div class="d-flex gap-4">
                                <div class="form-check">
                                    <input type="radio" name="correct_answer_tf" value="true" class="form-check-input" id="tfTrue" @checked(\App\Models\ExamQuestion::truthValue(old('correct_answer_tf', $question->correct_answer)) === true)>
                                    <label class="form-check-label" for="tfTrue">صح</label>
                                </div>
                                <div class="form-check">
                                    <input type="radio" name="correct_answer_tf" value="false" class="form-check-input" id="tfFalse" @checked(\App\Models\ExamQuestion::truthValue(old('correct_answer_tf', $question->correct_answer)) === false)>
                                    <label class="form-check-label" for="tfFalse">خطأ</label>
                                </div>
                            </div>
                        </div>

                        {{-- Short Answer --}}
                        <div id="shortAnswerSection" class="mb-3" style="display: none;">
                            <label class="form-label">الإجابة النموذجية</label>
                            <input type="text" name="correct_answer_short" class="form-control" value="{{ old('correct_answer_short', $question->type === 'short_answer' ? $question->correct_answer : '') }}" placeholder="الإجابة المتوقعة (اختياري)">
                            <small class="text-muted">يمكن ترك هذا الحقل فارغاً للتصحيح اليدوي</small>
                        </div>

                        {{-- Essay --}}
                        <div id="essaySection" class="mb-3" style="display: none;">
                            <div class="alert alert-info mb-0">
                                <i class="bi bi-info-circle me-1"></i>
                                الأسئلة المقالية تتطلب تصحيحاً يدوياً من المعلم
                            </div>
                        </div>

                        <input type="hidden" name="correct_answer" id="correctAnswerHidden">

                        <div class="mb-3">
                            <label class="form-label">التوضيح (اختياري)</label>
                            <textarea name="explanation" class="form-control @error('explanation') is-invalid @enderror" rows="2" placeholder="شرح للإجابة الصحيحة">{{ old('explanation', $question->explanation) }}</textarea>
                            @error('explanation')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    <div class="col-md-4">
                        <div class="card bg-light">
                            <div class="card-header">
                                <h6 class="mb-0">معلومات الاختبار</h6>
                            </div>
                            <div class="card-body">
                                <p class="mb-1"><strong>{{ $exam->title }}</strong></p>
                                <p class="mb-1 text-muted">{{ $exam->subject->name ?? '-' }}</p>
                                <p class="mb-0 text-muted">{{ $exam->classRoom->name ?? '-' }}</p>
                            </div>
                        </div>
                    </div>
                </div>

                <hr>

                <div class="d-flex justify-content-end gap-2">
                    <a href="{{ route($routePrefix . '.questions.index', $exam) }}" class="btn btn-light">@lang('common.cancel')</a>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1"></i>
                        حفظ التغييرات
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

@push('scripts')
<script>
    let optionCount = document.querySelectorAll('#optionsContainer .input-group').length;

    function addOption() {
        if (optionCount >= 8) {
            alert('الحد الأقصى 8 خيارات');
            return;
        }
        const container = document.getElementById('optionsContainer');
        const letter = String.fromCharCode(65 + optionCount);
        const html = `
            <div class="input-group mb-2">
                <span class="input-group-text">${letter}</span>
                <input type="text" name="options[]" class="form-control" placeholder="الخيار ${optionCount + 1}">
                <div class="input-group-text">
                    <input type="radio" name="correct_option" value="${optionCount}">
                    <label class="ms-1 mb-0">صحيح</label>
                </div>
                <button type="button" class="btn btn-outline-danger" onclick="this.parentElement.remove(); optionCount--;">
                    <i class="bi bi-x"></i>
                </button>
            </div>
        `;
        container.insertAdjacentHTML('beforeend', html);
        optionCount++;
    }

    function updateQuestionType() {
        const type = document.getElementById('questionType').value;

        document.getElementById('multipleChoiceSection').style.display = type === 'multiple_choice' ? 'block' : 'none';
        document.getElementById('trueFalseSection').style.display = type === 'true_false' ? 'block' : 'none';
        document.getElementById('shortAnswerSection').style.display = type === 'short_answer' ? 'block' : 'none';
        document.getElementById('essaySection').style.display = type === 'essay' ? 'block' : 'none';
    }

    document.getElementById('questionType').addEventListener('change', updateQuestionType);
    updateQuestionType();

    document.getElementById('questionForm').addEventListener('submit', function(e) {
        const type = document.getElementById('questionType').value;
        let correctAnswer = '';

        if (type === 'multiple_choice') {
            const selectedOption = document.querySelector('input[name="correct_option"]:checked');
            if (selectedOption) {
                const optionIndex = parseInt(selectedOption.value);
                const options = document.querySelectorAll('input[name="options[]"]');
                if (options[optionIndex]) {
                    correctAnswer = options[optionIndex].value;
                }
            }
        } else if (type === 'true_false') {
            const selectedTf = document.querySelector('input[name="correct_answer_tf"]:checked');
            if (selectedTf) {
                correctAnswer = selectedTf.value;
            }
        } else if (type === 'short_answer') {
            correctAnswer = document.querySelector('input[name="correct_answer_short"]').value;
        }

        document.getElementById('correctAnswerHidden').value = correctAnswer;
    });
</script>
@endpush
@if($rich) @include('partials.question-editor') @endif
@endsection
