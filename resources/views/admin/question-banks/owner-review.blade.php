@extends('layouts.app')

@section('title', __('question_banks.owner_review_title'))

@php
    $fixedTerms = \App\Support\FixedTermWeek::enabled();
    $subjectSchools = $subjects->pluck('school_ids', 'id');
    $selectFilters = [
        'school_id' => ['filter_school', $schools->pluck('name', 'id')],
        'subject_id' => ['filter_subject', $subjects->pluck('name', 'id')],
        'grade' => ['filter_grade', $grades],
        'term' => ['col_term', $fixedTerms ? $terms : $terms->mapWithKeys(fn ($term) => [$term => $term])],
        'type' => ['awwal_plus_review.type', collect($types)->mapWithKeys(fn ($type) => [$type => __('questions.types.'.$type)])],
        'visibility' => ['filter_visibility', ['private' => __('question_banks.visibility_private'), 'public' => __('question_banks.visibility_public')]],
        'copied' => ['awwal_plus_review.copied_filter', ['not_copied' => __('question_banks.awwal_plus_review.not_copied')]],
    ];
    $destinationLabels = $destinations->mapWithKeys(fn ($bank) => [
        $bank->id => implode(' - ', array_filter([$bank->name_ar, $bank->gradeLabel(), $bank->termLabel()])),
    ]);
    $destinationHints = \Illuminate\Support\Arr::only(__('question_banks.awwal_plus_review'), ['select_question_first', 'pick_destination', 'no_matching_destination']);
@endphp

@section('content')
<div class="content-header row">
    <div class="content-header-left col-12 mb-2">
        <h2 class="content-header-title mb-0">@lang('question_banks.owner_review_title')</h2>
        <div class="breadcrumb-wrapper">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">@lang('common.home')</a></li>
                <li class="breadcrumb-item"><a href="{{ route('admin.question-banks.index') }}">@lang('question_banks.page_title')</a></li>
                <li class="breadcrumb-item active">@lang('question_banks.owner_review_title')</li>
            </ol>
        </div>
    </div>
</div>

<div class="content-body">

    @if(config('awwal_plus.sync') && session('warning'))
        <div class="alert alert-warning" role="alert">{{ session('warning') }}</div>
    @endif

    <div class="card mb-3">
        <div class="card-body">
            <p class="text-muted">@lang('question_banks.owner_review_hint')</p>
            <form method="GET" action="{{ route('admin.question-banks.owner-review') }}" class="row">
                @foreach($selectFilters as $name => [$label, $options])
                    <div class="col-md-4 col-lg-2 mb-2">
                        <label for="review-{{ $name }}" class="form-label">@lang('question_banks.'.$label)</label>
                        <select id="review-{{ $name }}" name="{{ $name }}" class="form-control">
                            <option value="">@lang('question_banks.filter_all')</option>
                            @foreach($options as $value => $text)
                                <option value="{{ $value }}"
                                        @if($name === 'subject_id') data-schools="{{ $subjectSchools[$value] }}" @endif
                                        @selected(($filters[$name] ?? null) == $value)>{{ $text }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
                <div class="col-md-6 mb-2">
                    <label for="review-q" class="form-label">@lang('question_banks.awwal_plus_review.search')</label>
                    <input type="search" id="review-q" name="q" class="form-control" value="{{ $filters['q'] ?? '' }}">
                </div>
                <div class="col-md-6 mb-2 d-flex align-items-end" style="gap:.5rem">
                    <button type="submit" class="btn btn-primary"><x-svg-icon name="funnel" :size="16" /> @lang('question_banks.awwal_plus_review.filter')</button>
                    <a href="{{ route('admin.question-banks.owner-review') }}" class="btn btn-outline-secondary">@lang('question_banks.awwal_plus_review.clear')</a>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="POST" action="{{ route('admin.question-banks.owner-review.copy') }}" id="review-copy-form">
                @csrf
                @if($destinations->isEmpty())
                    <p class="text-muted mb-2">@lang('question_banks.awwal_plus_review.empty_destinations')</p>
                @elseif($questions->count())
                    <div class="d-flex align-items-end flex-wrap mb-3" style="gap:.5rem">
                        <div>
                            <label for="review-destination" class="form-label">@lang('question_banks.awwal_plus_review.destination')</label>
                            <select id="review-destination" name="destination_bank_id" class="form-control" required disabled>
                                <option value="">@lang('question_banks.awwal_plus_review.select_question_first')</option>
                            </select>
                        </div>
                        <button type="submit" id="review-copy" class="btn btn-primary" disabled>
                            <x-svg-icon name="files" :size="16" /> @lang('question_banks.awwal_plus_review.copy')
                        </button>
                    </div>
                @endif

                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr>
                            <th>
                                @if($destinations->isNotEmpty() && $questions->count())
                                    <label class="mb-0"><input type="checkbox" id="review-select-all"> @lang('question_banks.awwal_plus_review.select_all')</label>
                                @endif
                            </th>
                            <th style="min-width:18rem">@lang('question_banks.col_questions')</th>
                            <th>@lang('question_banks.awwal_plus_review.type')</th>
                            <th>@lang('question_banks.col_school')</th>
                            <th style="min-width:10rem">@lang('question_banks.awwal_plus_review.bank')</th>
                            <th>@lang('question_banks.col_grade')</th>
                            <th>@lang('question_banks.col_term')</th>
                            <th>@lang('question_banks.col_creator')</th>
                            <th>@lang('question_banks.col_created_at')</th>
                            <th>@lang('question_banks.col_actions')</th>
                        </tr></thead>
                        <tbody>
                        @forelse($questions as $question)
                            @php($termName = $question->effectiveTermName())
                            <tr>
                                <td>
                                    <input type="checkbox" name="question_ids[]" value="{{ $question->id }}"
                                           data-subject="{{ $question->effectiveSubject()?->id }}"
                                           data-grade="{{ $question->effectiveGrade() }}"
                                           data-term="{{ $fixedTerms ? $question->effectiveTermNumber() : $termName }}"
                                           data-destinations="{{ implode(',', $destinationIds[$question->id]) }}"
                                           aria-label="@lang('question_banks.awwal_plus_review.select_question')" @disabled($destinations->isEmpty())>
                                </td>
                                <td>
                                    {{ \Illuminate\Support\Str::limit(strip_tags($question->display_body ?: ($question->body_en ?? '')), 120) ?: '—' }}
                                    @if($question->question_code)<div><code>{{ $question->question_code }}</code></div>@endif
                                    @if(isset($copiedIds[$question->id]))
                                        <span class="badge badge-success">@lang('question_banks.awwal_plus_review.copied_badge')</span>
                                    @endif
                                </td>
                                <td>@lang('questions.types.'.$question->type)</td>
                                <td>{{ $question->bank->school?->name ?? '—' }}</td>
                                <td>
                                    {{ $question->bank->name_ar }}
                                    <span class="badge badge-{{ $question->bank->visibility === 'public' ? 'info' : 'secondary' }}">@lang('question_banks.visibility_'.$question->bank->visibility)</span>
                                </td>
                                <td>{{ $grades[$question->effectiveGrade()] ?? '—' }}</td>
                                <td>{{ $termName !== '' ? $termName : '—' }}</td>
                                <td>{{ $question->creator->name ?? $question->creator->username ?? '—' }}</td>
                                <td>{{ $question->created_at?->format('Y-m-d') }}</td>
                                <td>
                                    <button type="button" class="btn btn-sm btn-outline-secondary review-preview"
                                            data-url="{{ route('admin.question-banks.owner-review.preview', $question->id) }}">
                                        <x-svg-icon name="eye" :size="16" /> @lang('question_banks.awwal_plus_review.preview')
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="10" class="text-center text-muted">@lang('question_banks.owner_review_empty')</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>

            </form>
            @if($questions->hasPages())
                <div class="mt-2">{{ $questions->links() }}</div>
            @endif
        </div>
    </div>
</div>

<div class="modal fade" id="review-mixed-modal" tabindex="-1" aria-labelledby="review-mixed-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="review-mixed-title">@lang('question_banks.awwal_plus_review.mixed_title')</h5>
                <button type="button" class="close btn-close" data-dismiss="modal" data-bs-dismiss="modal" aria-label="@lang('question_banks.awwal_plus_review.close')"></button>
            </div>
            <div class="modal-body">
                <ul class="mb-3 pr-3" id="review-mixed-reasons"></ul>
                <p class="mb-0 text-muted">@lang('question_banks.awwal_plus_review.mixed_rule')</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" data-dismiss="modal" data-bs-dismiss="modal">@lang('question_banks.awwal_plus_review.mixed_ok')</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="review-preview-modal" tabindex="-1" aria-labelledby="review-preview-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="review-preview-title">@lang('questions.preview_title')</h5>
                <button type="button" class="close btn-close" data-dismiss="modal" data-bs-dismiss="modal" aria-label="@lang('question_banks.awwal_plus_review.close')"></button>
            </div>
            <div class="modal-body" id="review-preview-body" aria-live="polite"></div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
(function () {
    const school = document.getElementById('review-school_id');
    const grade = document.getElementById('review-grade');
    const subject = document.getElementById('review-subject_id');
    const schoolGrades = @json($schoolGrades);

    function filterOptions(select, isAllowed) {
        for (const option of select.options) {
            option.hidden = option.disabled = Boolean(option.value && school.value && !isAllowed(option));
        }
        if (select.selectedOptions[0]?.disabled) {
            select.value = '';
        }
    }

    function syncSchoolFilters() {
        filterOptions(grade, option => schoolGrades[school.value]?.includes(Number(option.value)));
        filterOptions(subject, option => !option.dataset.schools || option.dataset.schools.split(',').includes(school.value));
    }

    school.addEventListener('change', syncSchoolFilters);
    syncSchoolFilters();

    const selectAll = document.getElementById('review-select-all');
    if (selectAll) {
        const rows = Array.from(document.querySelectorAll('#review-copy-form input[name="question_ids[]"]'));
        const copy = document.getElementById('review-copy');
        const destination = document.getElementById('review-destination');
        const banks = @json($destinationLabels);
        const destinationText = @json($destinationHints);
        // The target bank opens only after a question is picked, with the banks the server matched to it.
        function syncDestinations() {
            const row = rows.find(item => item.checked);
            const ids = row?.dataset.destinations ? row.dataset.destinations.split(',') : [];
            const current = destination.value;
            const hint = !row ? 'select_question_first' : (ids.length ? 'pick_destination' : 'no_matching_destination');
            destination.replaceChildren(new Option(destinationText[hint], ''), ...ids.map(id => new Option(banks[id], id, false, id === current)));
            destination.disabled = ids.length === 0;
        }
        const mixedModal = document.getElementById('review-mixed-modal');
        const mixedReasons = document.getElementById('review-mixed-reasons');
        const mixedText = @json(__('question_banks.awwal_plus_review.mixed_reasons'));
        const sameGroup = (row, reference) => row.dataset.subject === reference.dataset.subject
            && row.dataset.grade === reference.dataset.grade
            && row.dataset.term === reference.dataset.term;
        function showMixed(row, reference) {
            const d = row.dataset, r = reference.dataset;
            const reasons = [];
            if (d.subject !== r.subject) {
                reasons.push(mixedText.subject);
            }
            if (d.grade !== r.grade) {
                reasons.push(mixedText.grade);
            }
            if (d.term !== r.term) {
                reasons.push(mixedText.term);
            }
            mixedReasons.replaceChildren(...reasons.map(text => Object.assign(document.createElement('li'), { textContent: text })));
            if (window.jQuery && jQuery.fn.modal) {
                jQuery(mixedModal).modal('show');
            } else if (window.bootstrap?.Modal) {
                bootstrap.Modal.getOrCreateInstance(mixedModal).show();
            }
        }
        function syncSelection() {
            const selected = rows.filter(row => row.checked).length;
            selectAll.checked = selected === rows.length;
            selectAll.indeterminate = selected > 0 && selected < rows.length;
            syncDestinations();
            copy.disabled = destination.disabled;
        }
        selectAll.addEventListener('change', () => {
            const reference = rows.find(row => row.checked) || rows[0];
            rows.forEach(row => { row.checked = selectAll.checked && sameGroup(row, reference); });
            const skipped = selectAll.checked && rows.find(row => !row.checked);
            if (skipped) {
                showMixed(skipped, reference);
            }
            syncSelection();
        });
        rows.forEach(row => row.addEventListener('change', () => {
            const other = row.checked && rows.find(item => item !== row && item.checked && !sameGroup(row, item));
            if (other) {
                row.checked = false;
                showMixed(row, other);
            }
            syncSelection();
        }));
        syncSelection();
    }

    const modal = document.getElementById('review-preview-modal');
    const body = document.getElementById('review-preview-body');
    let pendingPreview;
    document.querySelectorAll('.review-preview').forEach(button => {
        button.addEventListener('click', async () => {
            pendingPreview?.abort();
            const request = pendingPreview = new AbortController();
            body.textContent = @json(__('question_banks.awwal_plus_review.loading'));
            if (window.jQuery && jQuery.fn.modal) {
                jQuery(modal).modal('show');
            } else if (window.bootstrap?.Modal) {
                bootstrap.Modal.getOrCreateInstance(modal).show();
            }

            try {
                const response = await fetch(button.dataset.url, { signal: request.signal });
                if (!response.ok || response.redirected) throw new Error();
                body.innerHTML = await response.text();
            } catch (error) {
                if (error.name !== 'AbortError') {
                    body.textContent = @json(__('question_banks.awwal_plus_review.preview_error'));
                }
            }
        });
    });
})();
</script>
@endpush
