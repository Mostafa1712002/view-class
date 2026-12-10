{{--
    Short form of a question for table cells: plain text, plus its image as a thumbnail ($thumb = css class) or an icon.
    $body (optional) replaces the text; $zoom (optional) opens the thumbnail in the page's lightbox.
--}}
@php
    $excerptImage = $question->shownImage()
        ? asset('storage/'.$question->shownImage())
        : \App\Support\RichText::firstImage($question->body_ar);
@endphp
@if($excerptImage && isset($thumb))
    <img src="{{ $excerptImage }}" loading="lazy" class="{{ $thumb }}" alt="@lang('questions.has_image')" @isset($zoom) onclick="showImgLightbox(this.src)" @endisset>
@elseif($excerptImage)
    <i class="la la-image" role="img" aria-label="@lang('questions.has_image')" title="@lang('questions.has_image')"></i>
@endif
{{ \App\Support\RichText::excerpt($body ?? $question->shownBody(), $limit) }}
