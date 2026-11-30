<div class="modal fade rc-message-modal" tabindex="-1" role="dialog" aria-hidden="true" aria-labelledby="rc-message-title" data-message-dialog>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
        <form class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="rc-message-title" data-message-title></h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="{{ __('reports_center.close') }}"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div data-message-setup>
                    <p><span class="badge ds-badge-gold" data-message-count></span></p>
                    <fieldset class="mb-3">
                        <legend class="h6">@lang('reports_center.send_to')</legend>
                        @if($audience === 'teachers')
                            <label class="d-flex align-items-center rc-gap"><input type="checkbox" name="audience" value="teachers" checked> @lang('reports_center.teacher_picker_title')</label>
                        @else
                            <label class="d-flex align-items-center rc-gap"><input type="checkbox" name="audience" value="parents" checked> @lang('reports_center.parents')</label>
                            <label class="d-flex align-items-center rc-gap"><input type="checkbox" name="audience" value="students"> @lang('reports_center.student_recipients')</label>
                        @endif
                    </fieldset>
                    <fieldset class="mb-3">
                        <legend class="h6">@lang('reports_center.channel')</legend>
                        <label class="d-flex align-items-center rc-gap"><input type="checkbox" checked disabled> @lang('reports_center.internal_mail')</label>
                    </fieldset>
                    <p class="alert alert-info">@lang('reports_center.sms_note')</p>
                    <p class="text-muted">@lang('reports_center.preview_note')</p>
                </div>
                <div data-message-preview hidden>
                    <label for="rc-message-subject">@lang('reports_center.message_subject')</label>
                    <input id="rc-message-subject" class="form-control" name="subject" maxlength="255" required disabled>
                    <label class="mt-1" for="rc-message-body">@lang('reports_center.message_body')</label>
                    <textarea id="rc-message-body" class="form-control" name="body" rows="4" maxlength="10000" required disabled></textarea>
                    <h6 class="mt-3">@lang('reports_center.recipients')</h6>
                    <div data-message-recipients></div>
                </div>
                <div class="text-danger"><small data-message-error role="status" hidden></small></div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-primary" data-message-submit>@lang('reports_center.preview_button')</button>
                <button type="button" class="btn btn-outline-secondary" data-message-back hidden>@lang('reports_center.return')</button>
                <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">@lang('reports_center.cancel')</button>
            </div>
        </form>
    </div>
</div>
