@extends('layouts.admin')

@section('title', 'إنشاء اختبار جديد')

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <h1 class="h3 mb-0">إنشاء اختبار جديد</h1>
        <a href="{{ route($routePrefix . '.index') }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-right me-1"></i>
            العودة للقائمة
        </a>
    </div>

    <div class="card">
        <div class="card-body">
            <form action="{{ route($routePrefix . '.store') }}" method="POST">
                @csrf

                <div class="row">
                    {{-- Basic Info --}}
                    <div class="col-md-8">
                        <h5 class="mb-3">المعلومات الأساسية</h5>

                        <div class="mb-3">
                            <label class="form-label">عنوان الاختبار <span class="text-danger">*</span></label>
                            <input type="text" name="title" class="form-control @error('title') is-invalid @enderror" value="{{ old('title') }}" required>
                            @error('title')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-3">
                            <label class="form-label">الوصف</label>
                            <textarea name="description" class="form-control @error('description') is-invalid @enderror" rows="3">{{ old('description') }}</textarea>
                            @error('description')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        @include('admin.exams._targeting')

                        <div class="row">
                            <div class="col-md-3 mb-3">
                                <label class="form-label">المادة <span class="text-danger">*</span></label>
                                <select name="subject_id" class="form-select @error('subject_id') is-invalid @enderror" required>
                                    <option value="">اختر المادة</option>
                                    @foreach($subjects as $subject)
                                        <option value="{{ $subject->id }}" data-grades="{{ implode(',', (array) $subject->grade_levels) }}" {{ old('subject_id') == $subject->id ? 'selected' : '' }}>
                                            {{ $subject->name }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('subject_id')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-3 mb-3">
                                <label class="form-label">المرحلة الدراسية <span class="text-danger">*</span></label>
                                <select name="grade_level" data-grade-source="subject_id" class="form-select @error('grade_level') is-invalid @enderror" required>
                                    <option value="">اختر المرحلة</option>
                                    @foreach(__('question_banks.grades') as $g => $gradeLabel)
                                        <option value="{{ $g }}" data-grades="{{ $g }}" @selected((string) old('grade_level') === (string) $g)>{{ $gradeLabel }}</option>
                                    @endforeach
                                </select>
                                @error('grade_level')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-3 mb-3">
                                <label class="form-label">الصف <span class="text-danger">*</span></label>
                                <select name="class_id" data-grade-source="grade_level" data-grade-strict class="form-select @error('class_id') is-invalid @enderror" required>
                                    <option value="">اختر الصف</option>
                                    @foreach($classes as $class)
                                        <option value="{{ $class->id }}" data-grade="{{ $class->grade_level }}" {{ old('class_id') == $class->id ? 'selected' : '' }}>
                                            {{ $class->name }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('class_id')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-3 mb-3">
                                <label class="form-label">الفصل الدراسي <span class="text-danger">*</span></label>
                                @if(\App\Support\FixedTermWeek::enabled())
                                    @include('admin.exams._fixed-term-select')
                                @else
                                <select name="semester_id" class="form-select @error('semester_id') is-invalid @enderror" required>
                                    <option value="">اختر الفصل</option>
                                    @foreach($terms as $term)
                                        <option value="{{ $term->id }}" @selected((string) old('semester_id') === (string) $term->id)>
                                            {{ $term->name }} — {{ $term->academicYear?->name }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('semester_id')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                @endif
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">نوع الاختبار <span class="text-danger">*</span></label>
                                <select name="type" class="form-select @error('type') is-invalid @enderror" required>
                                    @foreach(\App\Models\Exam::TYPES as $key => $label)
                                        <option value="{{ $key }}" {{ old('type') == $key ? 'selected' : '' }}>
                                            {{ $label }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('type')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-4 mb-3">
                                <label class="form-label">الدرجة الكلية <span class="text-danger">*</span></label>
                                <input type="number" name="total_marks" class="form-control @error('total_marks') is-invalid @enderror" value="{{ old('total_marks', 100) }}" min="1" step="0.5" required>
                                @error('total_marks')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-4 mb-3">
                                <label class="form-label">درجة النجاح</label>
                                <input type="number" name="pass_marks" class="form-control @error('pass_marks') is-invalid @enderror" value="{{ old('pass_marks', 60) }}" min="0" step="0.5">
                                @error('pass_marks')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">مدة الاختبار (دقيقة)</label>
                                <input type="number" name="duration_minutes" class="form-control @error('duration_minutes') is-invalid @enderror" value="{{ old('duration_minutes') }}" min="1">
                                @error('duration_minutes')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-4 mb-3">
                                <label class="form-label">عدد المحاولات المسموحة</label>
                                <input type="number" name="attempts_allowed" class="form-control @error('attempts_allowed') is-invalid @enderror" value="{{ old('attempts_allowed', 1) }}" min="1" max="10" required>
                                @error('attempts_allowed')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-4 mb-3">
                                <label class="form-label">عدد مرات الخروج المسموحة</label>
                                <input type="number" name="max_exit_attempts" class="form-control @error('max_exit_attempts') is-invalid @enderror" value="{{ old('max_exit_attempts', 3) }}" min="1" max="50" required>
                                <small class="text-muted">يُقفل الاختبار تلقائياً بعد تجاوز هذا العدد من محاولات الخروج من التبويب.</small>
                                @error('max_exit_attempts')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">وقت البدء</label>
                                <input type="datetime-local" name="start_time" class="form-control @error('start_time') is-invalid @enderror" value="{{ old('start_time') }}">
                                @error('start_time')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-6 mb-3">
                                <label class="form-label">وقت الانتهاء</label>
                                <input type="datetime-local" name="end_time" class="form-control @error('end_time') is-invalid @enderror" value="{{ old('end_time') }}">
                                @error('end_time')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    </div>

                    {{-- Options --}}
                    <div class="col-md-4">
                        <h5 class="mb-3">الخيارات</h5>

                        <div class="card bg-light">
                            <div class="card-body">
                                <div class="form-check mb-3">
                                    <input type="checkbox" name="shuffle_questions" class="form-check-input" id="shuffle_questions" value="1" {{ old('shuffle_questions') ? 'checked' : '' }}>
                                    <label class="form-check-label" for="shuffle_questions">
                                        خلط الأسئلة
                                    </label>
                                    <small class="d-block text-muted">عرض الأسئلة بترتيب عشوائي لكل طالب</small>
                                </div>

                                <div class="form-check mb-3">
                                    <input type="checkbox" name="shuffle_answers" class="form-check-input" id="shuffle_answers" value="1" {{ old('shuffle_answers') ? 'checked' : '' }}>
                                    <label class="form-check-label" for="shuffle_answers">
                                        خلط الإجابات
                                    </label>
                                    <small class="d-block text-muted">خلط ترتيب الخيارات في أسئلة الاختيار من متعدد</small>
                                </div>

                                <div class="form-check">
                                    <input type="checkbox" name="show_results" class="form-check-input" id="show_results" value="1" {{ old('show_results', true) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="show_results">
                                        إظهار النتائج للطالب
                                    </label>
                                    <small class="d-block text-muted">السماح للطالب برؤية نتيجته بعد التسليم</small>
                                </div>
                            </div>
                        </div>

                        <div class="alert alert-info mt-3">
                            <i class="bi bi-info-circle me-1"></i>
                            <strong>ملاحظة:</strong> بعد إنشاء الاختبار، ستتمكن من إضافة الأسئلة.
                        </div>
                    </div>
                </div>

                <hr>

                <div class="d-flex justify-content-end gap-2">
                    <a href="{{ route($routePrefix . '.index') }}" class="btn btn-light">@lang('common.cancel')</a>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1"></i>
                        إنشاء الاختبار
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
