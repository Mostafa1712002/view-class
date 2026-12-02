@php
    $pageWidth = $portrait ? 210 : 297;
    $pageHeight = $portrait ? 297 : 210;
    $multiline = static fn (string $text) => new \Illuminate\Support\HtmlString(nl2br(e($text), false));
@endphp
<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="utf-8">
    <style>
        @page {
            margin: 0;
            @if($background)
                background-image: url('{{ $background }}');
                background-image-resize: 6;
            @endif
        }
        body { margin: 0; padding: 0; font-family: xbriyaz, sans-serif; }
    </style>
</head>
<body>
    @foreach($layout['elements'] as $key => $element)
        @continue(! $element['show'] || ! $element['w'])
        @php
            $left = sprintf('%.4F', $element['x'] * $pageWidth / 100);
            $top = sprintf('%.4F', $element['y'] * $pageHeight / 100);
            $width = sprintf('%.4F', $element['w'] * $pageWidth / 100);
            $position = "position:absolute; left:{$left}mm; top:{$top}mm; width:{$width}mm";
            $textStyle = 'text-align:' . $element['align'] . '; font-size:' . sprintf('%.4F', $element['size']) . 'pt; color:' . $element['color'] . '; font-weight:' . ($element['bold'] ? 'bold' : 'normal') . '; line-height:1.2';
        @endphp
        @if(array_key_exists($key, $images))
            @if($images[$key])
                <div style="{{ $position }}"><img src="{{ $images[$key] }}" alt="" style="width:{{ $width }}mm"></div>
            @endif
        @elseif($key === 'signatories')
            @if($signatories)
                <div style="{{ $position }}; {{ $textStyle }}">
                    <table dir="rtl" style="width:100%; border-collapse:collapse; table-layout:fixed;" autosize="1">
                        <tr>
                            @foreach($signatories as $slot)
                                <td nowrap="nowrap" style="width:{{ 100 / count($signatories) }}%; padding:0; vertical-align:top; {{ $textStyle }}">
                                    {{ str_replace(["\r", "\n"], ' ', $slot['title']) }}<br><b>{{ $multiline($slot['name']) }}</b>
                                </td>
                            @endforeach
                        </tr>
                    </table>
                </div>
            @endif
        @elseif($key === 'body' && $bodyHtml !== '')
            <div style="{{ $position }}; {{ $textStyle }}">{!! $bodyHtml !!}</div>
        @elseif(($content[$key] ?? '') !== '')
            <div style="{{ $position }}; {{ $textStyle }}">{{ $multiline($content[$key]) }}</div>
        @endif
    @endforeach
</body>
</html>
