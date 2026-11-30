<div class="modal fade rc-message-modal" tabindex="-1" role="dialog" aria-labelledby="rc-message-title" data-message-dialog>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
        <form class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title" id="rc-message-title" data-message-title></h2>
                <button type="button" class="rc-button" data-dismiss="modal" aria-label="{{ __('reports_center.close') }}">&times;</button>
            </div>
            <div class="modal-body">
                <div data-message-setup>
                    <p class="rc-message-count" data-message-count></p>
                    <fieldset>
                        <legend>@lang('reports_center.send_to')</legend>
                        @if($audience === 'teachers')
                            <label><input type="checkbox" name="audience" value="teachers" checked> @lang('reports_center.teacher_picker_title')</label>
                        @else
                            <label><input type="checkbox" name="audience" value="parents" checked> @lang('reports_center.parents')</label>
                            <label><input type="checkbox" name="audience" value="students"> @lang('reports_center.student_recipients')</label>
                        @endif
                    </fieldset>
                    <fieldset>
                        <legend>@lang('reports_center.channel')</legend>
                        <label><input type="checkbox" checked disabled> @lang('reports_center.internal_mail')</label>
                    </fieldset>
                    <p class="rc-note">@lang('reports_center.sms_note')</p>
                    <p class="rc-muted">@lang('reports_center.preview_note')</p>
                </div>
                <div data-message-preview hidden>
                    <label for="rc-message-subject">@lang('reports_center.message_subject')</label>
                    <input id="rc-message-subject" class="form-control" name="subject" maxlength="255" required disabled>
                    <label class="mt-1" for="rc-message-body">@lang('reports_center.message_body')</label>
                    <textarea id="rc-message-body" class="form-control" name="body" rows="4" maxlength="10000" required disabled></textarea>
                    <h3>@lang('reports_center.recipients')</h3>
                    <div data-message-recipients></div>
                </div>
                <p class="rc-error" data-message-error role="status" hidden></p>
            </div>
            <div class="modal-footer">
                <button type="submit" class="rc-button rc-primary" data-message-submit>@lang('reports_center.preview_button')</button>
                <button type="button" class="rc-button" data-message-back hidden>@lang('reports_center.return')</button>
                <button type="button" class="rc-button" data-dismiss="modal">@lang('reports_center.cancel')</button>
            </div>
        </form>
    </div>
</div>
