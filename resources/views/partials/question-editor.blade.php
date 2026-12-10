{{-- Scripts and texts of the question editor. $uploadUrl (optional): without it images and formulas cannot be added. --}}
@once
@push('scripts')
<script>
window.questionEditorConfig = {{ Js::from([
    'uploadUrl' => $uploadUrl ?? null,
    'csrf' => csrf_token(),
    'rtl' => app()->isLocale('ar'),
    'language' => app()->isLocale('ar') ? 'ar' : 'en',
    'languageUrl' => app()->isLocale('ar') ? asset('vendor/tinymce/langs/ar.js') : null,
    'mathJaxUrl' => asset('vendor/mathjax/tex-svg-full.js'),
    'text' => __('questions.editor'),
]) }};
</script>
<script src="{{ asset('vendor/tinymce/tinymce.min.js') }}"></script>
<script src="{{ asset('js/question-editor.js') }}?v={{ filemtime(public_path('js/question-editor.js')) }}"></script>
@endpush
@endonce
