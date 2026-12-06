<?php

namespace App\Modules\QuestionBanks\Controllers;

use App\Http\Controllers\Controller;
use App\Models\BankQuestion;
use App\Models\MasterSubject;
use App\Modules\Promotion\Support\StandardGrades;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use App\Modules\QuestionBanks\Support\AwwalPlusAccess;
use App\Support\SubjectKey;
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
            'subject_id' => ['nullable', 'string', 'regex:/\Am?[0-9]+\z/'],
            'grade' => ['nullable', 'integer', 'between:1,12'],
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
        $selectionGroups = BankQuestion::with(['subject', 'bank.subjects'])->whereKey($data['question_ids'])->get()
            ->map(fn (BankQuestion $question) => [
                SubjectKey::crossSchoolKey($question->subject ?? $question->bank?->subjects->first()),
                (string) ($question->grade_id ?? $question->bank?->grade_level ?? ''),
            ])->uniqueStrict();

        if ($selectionGroups->count() > 1) {
            return back()->withErrors(['question_ids' => __('question_banks.awwal_plus_review.mixed_selection')]);
        }

        $destination = $this->banks->findReviewDestination($data['destination_bank_id']);
        abort_if(! $destination, 422, __('question_banks.awwal_plus_review.invalid_destination'));

        $subjectKey = $selectionGroups->first()[0] ?? '';
        $destinationSubjects = $destination->subjects->whereNotNull('master_subject_id');
        if (str_starts_with($subjectKey, 'm') && $destinationSubjects->isNotEmpty()
            && ! $destinationSubjects->contains(fn ($subject) => SubjectKey::crossSchoolKey($subject) === $subjectKey)) {
            return back()->withErrors(['question_ids' => __('master_subjects.destination_missing_subject', [
                'subject' => MasterSubject::find(substr($subjectKey, 1))?->name_ar ?? $subjectKey,
            ])]);
        }

        $result = $this->banks->copyQuestions($data['question_ids'], $destination, $request->user()->id);
        $messages = [__('question_banks.awwal_plus_review.copied', ['copied' => $result['copied'], 'bank' => $destination->name_ar])];
        if ($result['duplicates'] > 0) {
            $messages[] = __('question_banks.awwal_plus_review.skipped_duplicates', ['dup' => $result['duplicates']]);
        }
        if ($result['passages'] > 0) {
            $messages[] = __('question_banks.awwal_plus_review.skipped_passages', ['passage' => $result['passages']]);
        }

        return back()->with('success', implode(' ', $messages));
    }
}
