{{-- One page of a bank's questions inside the picker window (ExamQuestionController::bankQuestions). --}}
@if($questions->isEmpty())
    <p class="text-muted text-center py-5 mb-0">لا توجد أسئلة.</p>
@else
    <table class="table table-hover bank-q-table mb-0" dir="rtl">
        <thead>
            <tr>
                <th style="width:40px"><input type="checkbox" class="bank-q-all" aria-label="تحديد كل أسئلة الصفحة"></th>
                <th>نص السؤال</th>
                <th>مهارة السؤال</th>
                <th>مستوى السؤال</th>
                <th>درجة السؤال</th>
                <th>نوع السؤال</th>
                <th>عرض</th>
            </tr>
        </thead>
        <tbody>
            @foreach($questions as $question)
                @php
                    $used = in_array($question->id, $usedIds);
                @endphp
                <tr @class(['is-used' => $used])>
                    <td><input type="checkbox" class="bank-q-check" id="bank-q-{{ $question->id }}" value="{{ $question->id }}" data-week="{{ $question->{$weekColumn} }}" @disabled($used)></td>
                    <td class="bank-q-text">
                        <label for="bank-q-{{ $question->id }}">
                            @include('partials.question-excerpt', ['body' => $question->body_ar ?: $question->body_en, 'limit' => 160, 'thumb' => 'bank-q-thumb'])
                        </label>
                        @if($used)<small class="d-block">موجود في الاختبار</small>@endif
                    </td>
                    <td class="bank-q-skill">{{ $question->skill?->name ?? '—' }}</td>
                    <td>{{ $question->difficulty ? __('questions.difficulty.' . $question->difficulty) : '—' }}</td>
                    <td>{{ (float) ($question->points ?? 1) }}</td>
                    <td>@lang('questions.types.' . $question->type)</td>
                    <td>
                        <button type="button" class="btn btn-sm btn-outline-primary bank-q-view" aria-expanded="false" aria-controls="bank-q-details-{{ $question->id }}" aria-label="عرض السؤال كاملًا" title="عرض السؤال كاملًا">
                            <i class="la la-eye" aria-hidden="true"></i>
                        </button>
                    </td>
                </tr>
                <tr id="bank-q-details-{{ $question->id }}" hidden>
                    <td colspan="7">@include('admin.question-banks.questions._preview')</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if($questions->hasPages())
        <div class="d-flex justify-content-center pt-3 flex-wrap" style="position:sticky;right:0;max-width:calc(100vw - 2rem);margin:auto">{{ $questions->onEachSide(1)->links() }}</div>
    @endif
@endif
