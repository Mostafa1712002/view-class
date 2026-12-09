@csrf
@php
    $plusLocked = config('awwal_plus.sync') && $bank->isKeyedToAwwalPlus();
@endphp

<div class="qb-form-section">
    <h3 class="qb-form-section__title">@lang('question_banks.form.section_basic')</h3>
    @if($plusLocked)
        <p class="small text-muted mb-2">@lang('question_banks.awwal_plus_sync.bank_locked')</p>
    @endif
    <div class="row">
        <div class="col-md-6 mb-3">
            <label class="form-label">@lang('question_banks.subject_for_bank') <span class="text-danger">*</span></label>
            @php
                $storedSubjectId = $bank->exists ? $bank->subjects->first()?->id : null;
                $selectedSubjectId = $plusLocked ? ($bank->subject_id ?? $storedSubjectId) : old('subject_id', $storedSubjectId);
                $subjectOptions = $plusLocked ? $bank->subjects : $subjects;
            @endphp
            <select name="subject_id" id="qb-subject-select"
                    class="form-control @error('subject_id') is-invalid @enderror" required @disabled($plusLocked)>
                <option value="">— @lang('question_banks.subject_for_bank') —</option>
                @foreach($subjectOptions as $subject)
                    <option value="{{ $subject->id }}" data-grades="{{ implode(',', (array) $subject->grade_levels) }}"
                            data-name="{{ $subject->name }}"
                            @selected($selectedSubjectId == $subject->id)>
                        {{ $subject->name }}@if($subject->name_en) ({{ $subject->name_en }})@endif
                    </option>
                @endforeach
            </select>
            @error('subject_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <small class="text-muted">@lang('question_banks.name_auto_hint')</small>
        </div>
        {{-- Hidden fields: name_ar auto-populated by JS from subject selection --}}
        <input type="hidden" name="name_ar" id="qb-name-ar-hidden"
               value="{{ old('name_ar', $bank->name_ar) }}">
        <input type="hidden" name="name_en" id="qb-name-en-hidden"
               value="{{ old('name_en', $bank->name_en) }}">
        @php
            $canManageGeneral = auth()->user()?->isSuperAdmin() || auth()->user()?->isSchoolAdmin();
            $storedVisibility = $bank->is_owner_bank ? 'owner' : ($bank->visibility ?? 'private');
            $selectedVisibility = $plusLocked ? $storedVisibility : old('visibility', $storedVisibility);
        @endphp
        <div class="col-md-4 mb-3">
            <label class="form-label">@lang('question_banks.form.visibility') <span class="text-danger">*</span></label>
            <select name="visibility" class="form-control @error('visibility') is-invalid @enderror" required @disabled($plusLocked)>
                @foreach($visibilities as $k => $label)
                    @if($k === 'owner' && ! (auth()->user()?->isSuperAdmin()))
                        @continue
                    @endif
                    @if($k === 'public' && ! $canManageGeneral)
                        {{-- Non-admin: show but disable public option --}}
                        <option value="{{ $k }}" disabled>{{ $label }}</option>
                    @else
                        <option value="{{ $k }}" @selected($selectedVisibility === $k)>{{ $label }}</option>
                    @endif
                @endforeach
            </select>
            @error('visibility')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <small class="text-muted d-block mt-1">
                <strong>@lang('question_banks.visibility_public'):</strong> @lang('question_banks.visibility_public_hint')<br>
                <strong>@lang('question_banks.visibility_private'):</strong> @lang('question_banks.visibility_private_hint')
                @if(auth()->user()?->isSuperAdmin())
                    <br><strong>@lang('question_banks.tab_owner'):</strong> @lang('question_banks.form.is_owner_bank_hint')
                @endif
                @if($canManageGeneral)
                    <br><em class="text-warning"><i class="la la-info-circle"></i> @lang('question_banks.notice_general_approved_only')</em>
                @endif
            </small>
        </div>
        <div class="col-md-4 mb-3">
            <label class="form-label">@lang('question_banks.form.status') <span class="text-danger">*</span></label>
            <select name="status" class="form-control @error('status') is-invalid @enderror" required>
                @foreach($statuses as $k => $label)
                    <option value="{{ $k }}" @selected(old('status', $bank->status ?? 'active') === $k)>{{ $label }}</option>
                @endforeach
            </select>
            @error('status')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
    </div>
</div>

@php
    $sharedSchoolIds = old('school_ids', $bank->exists ? ($bank->sharedSchools?->pluck('id')->all() ?? []) : []);
    $isPublic = old('visibility', $bank->visibility ?? 'private') === 'public';
@endphp
<div class="qb-form-section" id="qb-share-section" style="{{ $isPublic ? '' : 'display:none;' }}">
    <h3 class="qb-form-section__title">@lang('question_banks.form.section_sharing')</h3>
    <div class="row">
        <div class="col-12 mb-2">
            <small class="text-muted">@lang('question_banks.form.sharing_hint')</small>
        </div>
        @if($shareSchools->isEmpty())
            <div class="col-12"><p class="text-muted small mb-0">—</p></div>
        @else
            <div class="col-12">
                <div class="qb-subject-grid">
                    @foreach($shareSchools as $school)
                        <label class="qb-subject-chip">
                            <input type="checkbox" name="school_ids[]" value="{{ $school->id }}"
                                   {{ in_array($school->id, $sharedSchoolIds) ? 'checked' : '' }}>
                            <span>{{ $school->name_ar ?? $school->name }}</span>
                        </label>
                    @endforeach
                </div>
                <small class="text-muted d-block mt-2">@lang('question_banks.form.sharing_empty_means_all')</small>
            </div>
        @endif
    </div>
</div>

<div class="qb-form-section">
    <h3 class="qb-form-section__title">@lang('question_banks.form.section_education')</h3>
    <div class="row">
        <div class="col-md-6 mb-3">
            <label class="form-label">@lang('question_banks.form.grade_level') <span class="text-danger">*</span></label>
            <select name="grade_level" @unless($plusLocked) data-grade-source="subject_id" @endunless class="form-control @error('grade_level') is-invalid @enderror" required @disabled($plusLocked)>
                <option value="">—</option>
                @foreach($grades as $g => $label)
                    <option value="{{ $g }}" @selected((string) ($plusLocked ? $bank->grade_level : old('grade_level', $bank->grade_level)) === (string) $g)>{{ $label }}</option>
                @endforeach
            </select>
            @error('grade_level')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="col-md-6 mb-3">
            <label class="form-label">@lang('question_banks.batch_term') <span class="text-danger">*</span></label>
            @include('admin.question-banks._term-select', ['selected' => $plusLocked ? $bank->semester_id : old('semester_id', $bank->semester_id)])
        </div>
    </div>
</div>

<div class="qb-form-section">
    <h3 class="qb-form-section__title">@lang('question_banks.form.section_permissions')</h3>
    @php
        $viewerIds = collect(old('viewer_ids', $bank->exists ? $bank->members->where('pivot.role', 'viewer')->pluck('id')->all() : []))->map(fn ($i) => (int) $i)->all();
        $editorIds = collect(old('editor_ids', $bank->exists ? $bank->members->where('pivot.role', 'editor')->pluck('id')->all() : []))->map(fn ($i) => (int) $i)->all();
    @endphp
    <div class="row">
        <div class="col-12 mb-2"><small class="text-muted">@lang('question_banks.form.members_hint')</small></div>
        @foreach(['viewer_ids' => ['viewers', $viewerIds], 'editor_ids' => ['editors', $editorIds]] as $field => [$labelKey, $picked])
            <div class="col-md-6 mb-3">
                <label class="form-label" for="qb-{{ $field }}">@lang('question_banks.form.'.$labelKey)</label>
                <select name="{{ $field }}[]" id="qb-{{ $field }}" multiple
                        class="form-control qb-member-select @error($field) is-invalid @enderror"
                        data-placeholder="@lang('question_banks.form.member_search')">
                    @foreach($teachers as $teacher)
                        <option value="{{ $teacher->id }}" @selected(in_array($teacher->id, $picked))>{{ $teacher->name ?? $teacher->username }}</option>
                    @endforeach
                </select>
                @error($field)<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
            </div>
        @endforeach
    </div>
</div>

@push('styles')
<style>.qb-member-select + .select2 .select2-search--inline, .qb-member-select + .select2 .select2-search__field { width: 100% !important; margin: 0 !important; height: 32px; line-height: 32px; padding: 0 6px; }
.qb-member-select + .select2 .select2-selection--multiple { min-height: 40px; }
.qb-member-pair .select2-results__option[aria-disabled=true] { display: none; }</style>
@endpush

@push('scripts')
<script>
jQuery(function ($) {
    var $v = $('#qb-viewer_ids'), $e = $('#qb-editor_ids');
    $('.qb-member-select').select2({ theme: 'bootstrap4', width: '100%', dir: document.documentElement.dir || 'rtl', closeOnSelect: false });
    $('.qb-member-select').each(function () { $(this).data('select2').$dropdown.addClass('qb-member-pair'); });
    // An account picked in one field disappears from the other.
    function hideTaken($from, $to) {
        var taken = $from.val() || [];
        $to.find('option').each(function () { this.disabled = taken.indexOf(this.value) !== -1; });
    }
    function sync() { hideTaken($v, $e); hideTaken($e, $v); }
    $v.add($e).on('change', sync);
    sync();
});
</script>
@endpush

<script>
(function () {
    // Auto-derive bank name from selected subject
    var subSel    = document.getElementById('qb-subject-select');
    var nameAr    = document.getElementById('qb-name-ar-hidden');
    var nameEn    = document.getElementById('qb-name-en-hidden');
    if (subSel && nameAr) {
        function syncName() {
            var opt = subSel.options[subSel.selectedIndex];
            if (opt && opt.value) {
                nameAr.value = 'بنك أسئلة ' + (opt.dataset.name || opt.text.split('(')[0].trim());
                if (nameEn && opt.dataset.nameEn) {
                    nameEn.value = 'Question Bank — ' + opt.dataset.nameEn;
                }
            }
        }
        subSel.addEventListener('change', syncName);
        // Sync on load only if no existing name_ar (new bank)
        if (!nameAr.value) { syncName(); }
    }
})();
(function () {
    // Show/hide sharing section based on visibility
    var visSel = document.querySelector('select[name="visibility"]');
    var shareSection = document.getElementById('qb-share-section');
    if (!visSel || !shareSection) return;
    function sync() {
        shareSection.style.display = visSel.value === 'public' ? '' : 'none';
    }
    visSel.addEventListener('change', sync);
    sync();
})();
</script>

<div class="qb-form-actions">
    <a href="{{ route('admin.question-banks.index') }}" class="btn-reset">
        @lang('question_banks.form.cancel')
    </a>
    <button type="submit" class="btn-gold">
        <i class="la la-save"></i> @lang('question_banks.form.save')
    </button>
</div>
