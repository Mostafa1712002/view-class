@extends('layouts.admin')

@section('title', 'تعديل الاختبار')

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <h1 class="h3 mb-0">تعديل الاختبار: {{ $exam->title }}</h1>
        <a href="{{ route($routePrefix . '.show', $exam) }}" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-right me-1"></i>
            العودة للاختبار
        </a>
    </div>

    <div class="card">
        <div class="card-body">
            <form action="{{ route($routePrefix . '.update', $exam) }}" method="POST">
                @csrf
                @method('PUT')

                <div class="row">
                    {{-- Basic Info --}}
                    <div class="col-md-8">
                        <h5 class="mb-3">المعلومات الأساسية</h5>

                        <div class="mb-3">
                            <label class="form-label">عنوان الاختبار <span class="text-danger">*</span></label>
                            <input type="text" name="title" class="form-control @error('title') is-invalid @enderror" value="{{ old('title', $exam->title) }}" required>
                            @error('title')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-3">
                            <label class="form-label">الوصف</label>
                            <textarea name="description" class="form-control @error('description') is-invalid @enderror" rows="3">{{ old('description', $exam->description) }}</textarea>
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
                                        <option value="{{ $subject->id }}" data-grades="{{ implode(',', (array) $subject->grade_levels) }}" {{ old('subject_id', $exam->subject_id) == $subject->id ? 'selected' : '' }}>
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
                                        <option value="{{ $g }}" data-grades="{{ $g }}" @selected((string) old('grade_level', $exam->grade_level) === (string) $g)>{{ $gradeLabel }}</option>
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
                                        <option value="{{ $class->id }}" data-grade="{{ $class->grade_level }}" {{ old('class_id', $exam->class_id) == $class->id ? 'selected' : '' }}>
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
                                        <option value="{{ $term->id }}" @selected((string) old('semester_id', $exam->semester_id) === (string) $term->id)>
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
                            <div class="col-md-6 mb-3">
                                <label class="form-label">نوع الاختبار <span class="text-danger">*</span></label>
                                <select name="type" class="form-select @error('type') is-invalid @enderror" required>
                                    @foreach(\App\Models\Exam::TYPES as $key => $label)
                                        <option value="{{ $key }}" {{ old('type', $exam->type) == $key ? 'selected' : '' }}>
                                            {{ $label }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('type')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-6 mb-3">
                                <label class="form-label">نسبة النجاح (%)@if($exam->pass_percentage !== null) <span class="text-danger">*</span>@endif</label>
                                <input type="number" name="pass_percentage" class="form-control @error('pass_percentage') is-invalid @enderror" value="{{ old('pass_percentage', $exam->pass_percentage) }}" min="1" max="100" step="1" @required($exam->pass_percentage !== null)>
                                @if($exam->pass_percentage === null)
                                    <small class="text-muted">{{ $exam->pass_marks !== null ? 'درجة النجاح الحالية: '.(float) $exam->pass_marks.'. اترك الخانة فارغة للإبقاء على الدرجة الحالية.' : 'لم تُحدَّد درجة نجاح لهذا الاختبار. اترك الخانة فارغة لإبقائه بلا درجة نجاح.' }}</small>
                                @endif
                                @error('pass_percentage')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">مدة الاختبار (دقيقة)</label>
                                <input type="number" name="duration_minutes" class="form-control @error('duration_minutes') is-invalid @enderror" value="{{ old('duration_minutes', $exam->duration_minutes) }}" min="1">
                                @error('duration_minutes')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-4 mb-3">
                                <label class="form-label">عدد المحاولات المسموح بها</label>
                                <input type="number" name="attempts_allowed" class="form-control @error('attempts_allowed') is-invalid @enderror" value="{{ old('attempts_allowed', $exam->attempts_allowed) }}" min="1" max="10" required>
                                <small class="form-text text-muted">عند السماح بأكثر من محاولة، تُحتسب أعلى درجة.</small>
                                @error('attempts_allowed')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-4 mb-3">
                                <label class="form-label">عدد مرات الخروج المسموح بها</label>
                                <input type="number" name="max_exit_attempts" class="form-control @error('max_exit_attempts') is-invalid @enderror" value="{{ old('max_exit_attempts', $exam->max_exit_attempts) }}" min="1" max="50" required>
                                <small class="text-muted">يُقفل الاختبار تلقائياً بعد تجاوز هذا العدد من محاولات الخروج من التبويب.</small>
                                @error('max_exit_attempts')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">تاريخ البدء</label>
                                <input type="datetime-local" name="start_time" class="form-control @error('start_time') is-invalid @enderror" value="{{ old('start_time', $exam->start_time?->format('Y-m-d\TH:i')) }}">
                                @error('start_time')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-md-6 mb-3">
                                <label class="form-label">تاريخ الانتهاء</label>
                                <input type="datetime-local" name="end_time" class="form-control @error('end_time') is-invalid @enderror" value="{{ old('end_time', $exam->end_time?->format('Y-m-d\TH:i')) }}">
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
                                    <input type="checkbox" name="shuffle_questions" class="form-check-input" id="shuffle_questions" value="1" {{ old('shuffle_questions', $exam->shuffle_questions) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="shuffle_questions">
                                        خلط الأسئلة
                                    </label>
                                </div>

                                <div class="form-check mb-3">
                                    <input type="checkbox" name="shuffle_answers" class="form-check-input" id="shuffle_answers" value="1" {{ old('shuffle_answers', $exam->shuffle_answers) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="shuffle_answers">
                                        خلط الإجابات
                                    </label>
                                </div>

                                <div class="form-check">
                                    <input type="checkbox" name="show_results" class="form-check-input" id="show_results" value="1" {{ old('show_results', $exam->show_results) ? 'checked' : '' }}>
                                    <label class="form-check-label" for="show_results">
                                        إظهار النتائج للطالب
                                    </label>
                                </div>
                            </div>
                        </div>

                        {{-- Current Status --}}
                        <div class="card mt-3">
                            <div class="card-header">
                                <h6 class="mb-0">حالة الاختبار</h6>
                            </div>
                            <div class="card-body">
                                <span class="badge {{ $exam->status_class }} fs-6">{{ $exam->status_label }}</span>
                                @if($exam->is_published)
                                    <span class="badge bg-success ms-2">منشور</span>
                                @else
                                    <span class="badge bg-secondary ms-2">غير منشور</span>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>

                <hr>

                <div class="d-flex justify-content-end gap-2">
                    <a href="{{ route($routePrefix . '.show', $exam) }}" class="btn btn-light">@lang('common.cancel')</a>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1"></i>
                        حفظ التغييرات
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
