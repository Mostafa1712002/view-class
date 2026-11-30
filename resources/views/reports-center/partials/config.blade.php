@php
$clientConfig = $config + [
    'prefsUrl' => route('admin.reports-center.prefs.show'),
    'pinsKey' => 'rc.pins.'.$audience,
    'iconUrl' => asset('vendor/bootstrap-icons/bootstrap-icons.svg'),
    'locale' => app()->getLocale(),
    'strings' => __('reports_center'),
    'csrf' => csrf_token(),
];
@endphp
<script type="application/json" data-rc-config>@json($clientConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>
