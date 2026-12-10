{{--
    Multiple choice answers: one editor, «إضافة», then the list with the correct-answer radios.
    $field: name of the answers array; $correctField: name of the radio; $options: stored strings; $correct: index or null.
--}}
<div data-rich-answers class="qa">
    <div class="d-flex align-items-center flex-wrap mb-2" style="gap:.5rem">
        <label class="form-label mb-0" for="qa-editor">@lang('questions.editor.answerLabel')</label>
        <button type="button" class="btn btn-primary btn-sm" data-answer-add>@lang('questions.editor.addAnswer')</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-answer-cancel hidden>@lang('questions.editor.cancel')</button>
    </div>
    <textarea id="qa-editor" data-answer-editor data-height="260" class="form-control"></textarea>

    <div class="form-label mt-3" id="qa-list-label">@lang('questions.preview.answers') <span class="text-danger">*</span></div>
    <p class="text-muted small mb-1" data-answer-empty @if($options) hidden @endif>@lang('questions.editor.noAnswers')</p>
    <ul class="qa-list" data-answer-list role="radiogroup" aria-labelledby="qa-list-label">
        @foreach(array_values($options) as $i => $option)
            @include('partials.question-answer-row', ['option' => $option, 'index' => $i, 'checked' => (string) $correct === (string) $i])
        @endforeach
    </ul>
    <template>@include('partials.question-answer-row', ['option' => null, 'index' => '', 'checked' => false])</template>
    @error($field)<div class="text-danger small">{{ $message }}</div>@enderror
    @error($field.'.*')<div class="text-danger small">{{ $message }}</div>@enderror
    @error($correctField)<div class="text-danger small">{{ $message }}</div>@enderror
</div>
