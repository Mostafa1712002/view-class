<?php

namespace App\Modules\QuestionBanks\Support;

use App\Models\BankQuestion;
use App\Models\QuestionBank;
use App\Models\School;
use App\Models\User;
use App\Modules\QuestionBankCore\Models\Passage;

final class AwwalPlusAccess
{
    private array $allowedSchools = [];

    public function isReviewer(?User $user): bool
    {
        return $user && ($user->isSuperAdmin() || $user->is_awwal_plus_reviewer);
    }

    public function schoolAllowed(?int $schoolId): bool
    {
        return $schoolId !== null
            && ($this->allowedSchools[$schoolId] ??= (bool) School::whereKey($schoolId)->value('can_add_awwal_plus'));
    }

    public function canWriteBank(?User $user, QuestionBank $bank, ?int $activeSchoolId): bool
    {
        return ! $bank->is_owner_bank
            || $user?->isSuperAdmin()
            || ($user && $bank->category_type !== QuestionBank::CATEGORY_SPECIAL_PROGRAM && $this->schoolAllowed($activeSchoolId));
    }

    public function canModifyQuestion(?User $user, BankQuestion $question, QuestionBank $bank, ?int $activeSchoolId): bool
    {
        return $this->canModifyContent($user, $question, $bank, $activeSchoolId);
    }

    public function canModifyPassage(?User $user, Passage $passage, QuestionBank $bank, ?int $activeSchoolId): bool
    {
        return $this->canModifyContent($user, $passage, $bank, $activeSchoolId);
    }

    public function canManageBank(?User $user, QuestionBank $bank): bool
    {
        return ! $bank->is_owner_bank || $user?->isSuperAdmin();
    }

    private function canModifyContent(?User $user, BankQuestion|Passage $content, QuestionBank $bank, ?int $activeSchoolId): bool
    {
        return ! $bank->is_owner_bank
            || $user?->isSuperAdmin()
            || ($this->canWriteBank($user, $bank, $activeSchoolId) && $activeSchoolId !== null && (int) $content->creator?->school_id === $activeSchoolId);
    }
}
