<?php

namespace App\Modules\QuestionBanks\Repositories\Contracts;

use App\Models\BankQuestion;
use App\Models\QuestionBank;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

interface QuestionBankRepository
{
    /**
     * Paginate banks visible to the active school, with optional filters.
     *
     * @param array $filters keys: q, visibility, status, source, subject_id, grade_level, creator_id
     */
    public function paginate(?int $schoolId, array $filters = [], int $perPage = 25): LengthAwarePaginator;

    /**
     * KPI counters for the index header.
     *
     * @return array{total:int, public:int, private:int, active:int}
     */
    public function stats(?int $schoolId, array $filters = []): array;

    public function findScoped(int $id, ?int $schoolId): ?QuestionBank;

    public function awwalPlusQuestionCounts(): array;

    public function awwalPlusProblemQuestions(?string $issue, ?string $status): Builder;

    public function paginateAwwalPlusProblems(array $filters): LengthAwarePaginator;

    public function create(array $payload, array $subjectIds, array $memberRoles, array $schoolIds = []): QuestionBank;

    public function update(QuestionBank $bank, array $payload, ?array $subjectIds, ?array $memberRoles, ?array $schoolIds = null): QuestionBank;

    public function delete(QuestionBank $bank): void;

    public function library(): LengthAwarePaginator;

    public function clone(QuestionBank $template, ?int $schoolId, ?int $createdBy): QuestionBank;

    /**
     * Approve a bank (under_review → active). Returns the updated bank.
     */
    public function approve(QuestionBank $bank): QuestionBank;

    /**
     * Promote a private bank to general (public). Super-admin only gate enforced in controller.
     * Returns the updated bank.
     */
    public function promote(QuestionBank $bank, array $schoolIds = []): QuestionBank;

    /**
     * Copy all approved questions from a general bank into a new private bank
     * owned by $targetSchoolId. Returns the new bank.
     */
    public function copyToSchool(QuestionBank $generalBank, int $targetSchoolId, int $createdBy): QuestionBank;

    /**
     * IDs of active banks a school may draw questions from, subject to bank
     * visibility and explicit school shares.
     */
    public function visibleBankIds(?int $schoolId): array;

    public function reviewQuestions(array $filters): LengthAwarePaginator;

    public function findReviewQuestion(int $questionId): ?BankQuestion;

    public function copiedReviewQuestionIds(array $questionIds): array;

    public function reviewDestinations(): Collection;

    public function findReviewDestination(int $bankId): ?QuestionBank;

    /** Review destinations with the question's subject, grade and term. */
    public function reviewDestinationIdsFor(BankQuestion $question): array;

    /** General and «الأول بلس» banks that questions of $source may be copied to. */
    public function copyDestinations(QuestionBank $source): Builder;

    public function settingsSchools(): Collection;

    public function reviewSchools(): Collection;

    public function reviewSubjects(): Collection;

    public function reviewTerms(): Collection;

    public function reviewerCandidates(): Collection;

    public function saveAllowedSchools(array $ids): void;

    public function saveReviewers(array $ids): void;

    /** @return array{copied:int, duplicates:int, passages:int} */
    public function copyQuestions(array $questionIds, QuestionBank $dest, int $userId, ?int $srcBankId = null): array;
}
