<li class="qa-row" data-answer-row>
    <input type="radio" name="{{ $correctField }}" value="{{ $index }}" aria-label="@lang('questions.form.mcq.correct')" title="@lang('questions.form.mcq.correct')" @checked($checked)>
    <div class="qa-content rich-content" data-answer-content>{!! \App\Support\RichText::html($option) !!}</div>
    <textarea name="{{ $field }}[]" hidden>{{ \App\Support\RichText::toEditor($option) }}</textarea>
    <button type="button" class="btn btn-sm btn-link" data-answer-edit aria-label="@lang('questions.view_actions.edit')" title="@lang('questions.view_actions.edit')"><i class="la la-pen" aria-hidden="true"></i></button>
    <button type="button" class="btn btn-sm btn-link text-danger" data-answer-remove aria-label="@lang('questions.view_actions.delete')" title="@lang('questions.view_actions.delete')"><i class="la la-times" aria-hidden="true"></i></button>
</li>
