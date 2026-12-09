<?php

namespace App\Modules\QuestionBanks\Controllers;

use App\Http\Controllers\Controller;
use App\Models\BankQuestion;
use App\Modules\Promotion\Support\StandardGrades;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use App\Modules\QuestionBanks\Support\AwwalPlusAccess;
use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use App\Support\FixedTermWeek;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class AwwalPlusReviewController extends Controller
{
    public function __construct(private QuestionBankRepository $banks, private AwwalPlusAccess $access) {}

    public function index(Request $request): View
    {
        abort_unless($this->access->isReviewer($request->user()), 403);

        $filters = $request->validate([
            'school_id' => ['nullable', 'integer'],
            'subject_id' => ['nullable', 'integer'],
            'grade' => ['nullable', 'integer', 'between:1,12'],
            'term' => FixedTermWeek::enabled()
                ? ['nullable', 'integer', Rule::in(array_keys(FixedTermWeek::terms()))]
                : ['nullable', 'string', 'max:255'],
            'type' => ['nullable', Rule::in(BankQuestion::TYPES)],
            'visibility' => ['nullable', 'in:private,public'],
            'q' => ['nullable', 'string'],
            'copied' => ['nullable', 'in:all,not_copied'],
        ]);
        $questions = $this->banks->reviewQuestions($filters);
        $schools = $this->banks->reviewSchools();
        $schoolGrades = $schools->mapWithKeys(fn ($school) => [
            $school->id => array_keys(array_filter(StandardGrades::all(),
                fn ($grade) => $school->stage === null || $grade['level'] === $school->stage)),
        ]);

        return view('admin.question-banks.owner-review', [
            'questions' => $questions,
            'filters' => $filters,
            'schools' => $schools,
            'schoolGrades' => $schoolGrades,
            'subjects' => $this->banks->reviewSubjects(),
            'terms' => $this->banks->reviewTerms(),
            'types' => BankQuestion::TYPES,
            'grades' => __('question_banks.grades'),
            'destinations' => $this->banks->reviewDestinations(),
            'copiedIds' => array_fill_keys($this->banks->copiedReviewQuestionIds($questions->getCollection()->modelKeys()), true),
        ]);
    }

    public function preview(Request $request, int $id): View
    {
        abort_unless($this->access->isReviewer($request->user()), 403);

        $question = $this->banks->findReviewQuestion($id);
        abort_if(! $question, 404);

        return view('admin.question-banks.questions._preview', ['bank' => $question->bank, 'question' => $question]);
    }

    public function copy(Request $request): RedirectResponse
    {
        abort_unless($this->access->isReviewer($request->user()), 403);

        $data = $request->validate([
            'question_ids' => ['required', 'array', 'min:1'],
            'question_ids.*' => ['required', 'integer', 'min:1'],
            'destination_bank_id' => ['required', 'integer'],
        ]);
        $selectionGroups = BankQuestion::with('bank.subjects')
            ->when(! FixedTermWeek::enabled(), fn ($query) => $query->with(['semester', 'bank.term']))
            ->whereKey($data['question_ids'])->get()
            ->map(fn (BankQuestion $question) => [
                (string) ($question->subject_id ?: ($question->bank?->subjects->first()?->id ?? '')),
                (string) ($question->grade_id ?? $question->bank?->grade_level ?? ''),
                FixedTermWeek::enabled() ? $question->effectiveTermNumber() : $question->effectiveTermName(),
            ])->uniqueStrict();

        if ($selectionGroups->count() > 1) {
            return back()->withErrors(['question_ids' => __('question_banks.awwal_plus_review.mixed_selection')]);
        }

        $destination = $this->banks->findReviewDestination($data['destination_bank_id']);
        abort_if(! $destination, 422, __('question_banks.awwal_plus_review.invalid_destination'));

        $result = $this->banks->copyQuestions($data['question_ids'], $destination, $request->user()->id);
        $messages = [__('question_banks.awwal_plus_review.copied', ['copied' => $result['copied'], 'bank' => $destination->name_ar])];
        if ($result['duplicates'] > 0) {
            $messages[] = __('question_banks.awwal_plus_review.skipped_duplicates', ['dup' => $result['duplicates']]);
        }
        if ($result['passages'] > 0) {
            $messages[] = __('question_banks.awwal_plus_review.skipped_passages', ['passage' => $result['passages']]);
        }

        $response = back()->with('success', implode(' ', $messages));
        if (config('awwal_plus.sync') && ($warning = AwwalPlusQuestionSync::localWarning())) {
            $response->with('warning', $warning);
        }

        return $response;
    }
}
