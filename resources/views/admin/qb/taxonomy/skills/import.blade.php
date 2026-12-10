@extends('layouts.app')
@section('title', 'استيراد المهارات')
@section('body_class', 'theme-light')
@section('content')
<div class="content-header row"><div class="content-header-left col-12 mb-2">
    <h2 class="content-header-title mb-0">استيراد المهارات من Excel</h2>
    <div class="breadcrumb-wrapper"><ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="{{ route('admin.qb.skills.index') }}">المهارات</a></li>
        <li class="breadcrumb-item active">استيراد</li>
    </ol></div>
</div></div>
<div class="content-body">
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @foreach($errors->all() as $message)<div class="alert alert-danger">{{ $message }}</div>@endforeach

    <div class="card mb-3"><div class="card-body">
        @if($platform)
            <p class="mb-2">حمّل نموذج Excel وعبّئ المهارات، ثم اختر المادة الدراسية وارفع الملف. يُفحص الملف وتُعرض الأخطاء قبل الاستيراد، ولا تُستورد إلا السطور الصالحة.</p>
            <p class="text-muted mb-3">أعمدة النموذج: اسم المهارة، الصف الدراسي (من 1 إلى 12)، الفصل الدراسي (1 أو 2)، الأسبوع (من 1 إلى 19). إذا كانت المهارة في أكثر من أسبوع فكرّر السطر مع رقم كل أسبوع، وستُحفظ مهارة واحدة بكل أسابيعها.</p>
        @else
            <p class="mb-3">حمّل نموذج Excel أولًا، عبّئ المهارات، ثم ارفع الملف. سيتم فحص الملف وعرض الأخطاء قبل الاستيراد، ولن يتم استيراد إلا الصفوف الصالحة.</p>
        @endif
        <a href="{{ route('admin.qb.skills.import.template') }}" class="btn btn-outline-success btn-sm mb-3"><x-svg-icon name="download" :size="15" /> تحميل نموذج Excel</a>
        <form method="POST" action="{{ route('admin.qb.skills.import.preview') }}" enctype="multipart/form-data" class="row g-2 align-items-end">
            @csrf
            @if($platform)
                <div class="col-md-4 mb-2">
                    <label class="form-label" for="import-subject">المادة الدراسية <span class="text-danger">*</span></label>
                    <select name="subject_id" id="import-subject" class="custom-select" required>
                        <option value="">اختر المادة</option>
                        @foreach($subjects as $subject)<option value="{{ $subject->id }}" data-grades="{{ $subjectGrades[$subject->id] }}" @selected((string) old('subject_id') === (string) $subject->id)>{{ $subject->name }}</option>@endforeach
                    </select>
                </div>
            @endif
            <div class="{{ $platform ? 'col-md-5 mb-2' : 'col-md-6' }}">
                <label class="form-label" for="import-file">ملف Excel</label>
                <input type="file" name="file" id="import-file" accept=".xlsx,.xls" class="form-control" required>
            </div>
            <div class="col-md-3{{ $platform ? ' mb-2' : '' }}">
                <button type="submit" id="import-submit" class="btn btn-warning"><x-svg-icon name="search" :size="15" /> فحص ومعاينة</button>
            </div>
            @if($platform)<div class="col-12 text-muted small" id="import-grades" aria-live="polite"></div>@endif
        </form>
    </div></div>

    @if($history->isNotEmpty())
        <div class="card"><div class="card-body">
            <h6 class="mb-3">آخر عمليات الاستيراد</h6>
            <div class="table-responsive"><table class="table table-sm mb-0" style="font-size:13px;">
                <thead><tr><th>#</th><th>الملف</th><th>الإجمالي</th><th>الصالح</th><th>الخاطئ</th><th>المستورد</th><th>الحالة</th><th>التاريخ</th></tr></thead>
                <tbody>@foreach($history as $b)<tr>
                    <td>{{ $b->id }}</td><td>{{ $b->original_filename }}</td><td>{{ $b->total_rows }}</td>
                    <td>{{ $b->valid_rows }}</td><td>{{ $b->invalid_rows }}</td><td>{{ $b->imported_rows }}</td>
                    <td><span class="badge bg-secondary">{{ $b->status }}</span></td><td>{{ optional($b->created_at)->format('Y-m-d H:i') }}</td>
                </tr>@endforeach</tbody>
            </table></div>
        </div></div>
    @endif
</div>
@endsection

@if($platform)
@push('scripts')
<script>
(function () {
    var subject = document.getElementById('import-subject');
    function sync() {
        var grades = subject.selectedOptions[0].dataset.grades;
        document.getElementById('import-submit').disabled = !subject.value;
        document.getElementById('import-grades').textContent = grades ? 'صفوف المادة المختارة: ' + grades : 'اختر المادة الدراسية لتفعيل زر «فحص ومعاينة».';
    }
    subject.addEventListener('change', sync);
    sync();
})();
</script>
@endpush
@endif
