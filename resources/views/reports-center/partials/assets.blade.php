@push('styles')
    <link rel="stylesheet" href="{{ asset('css/reports-center.css') }}?v={{ filemtime(public_path('css/reports-center.css')) }}">
@endpush
@push('scripts')
    <script defer src="{{ asset('js/reports-center.js') }}?v={{ filemtime(public_path('js/reports-center.js')) }}"></script>
@endpush
