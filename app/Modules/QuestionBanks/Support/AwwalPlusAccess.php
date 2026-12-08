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

    /**
     * View questions or use them in exams. A «الأول بلس» bank is open only to a super-admin
     * or a user whose school has the «الأول بلس» permission.
     */
    public function canUseBank(?User $user, QuestionBank $bank, ?int $schoolId): bool
    {
        if (! $bank->is_owner_bank || $user?->isSuperAdmin()) {
            return true;
        }

        return $user !== null && $this->schoolAllowed($schoolId);
    }

    public function schoolAllowed(?int $schoolId): bool
    {
        return $schoolId !== null
            && ($this->allowedSchools[$schoolId] ??= (bool) School::whereKey($schoolId)->value('can_add_awwal_plus'));
    }

    public function canWriteBank(?User $user, QuestionBank $bank, ?int $activeSchoolId): bool
    {
        return $this->memberAllowsWrite($user, $bank) && (! $bank->is_owner_bank
            || $user?->isSuperAdmin()
            || ($user && $bank->category_type !== QuestionBank::CATEGORY_SPECIAL_PROGRAM && $this->schoolAllowed($activeSchoolId)));
    }

    /**
     * Bank-level «إضافة وتعديل» list: once a bank names people, only its editors, the creator,
     * a super-admin and (when not listed as view-only) a school-admin may add or change content.
     */
    public function memberAllowsWrite(?User $user, QuestionBank $bank): bool
    {
        if (! $user || ! $bank->hasMemberList() || $user->isSuperAdmin() || (int) $bank->created_by === $user->id) {
            return true;
        }

        return match ($bank->memberRoleOf($user)) {
            'editor' => true,
            'viewer' => false,
            default => $user->isSchoolAdmin(),
        };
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
        return $this->memberAllowsWrite($user, $bank) && (! $bank->is_owner_bank || $user?->isSuperAdmin());
    }

    public function canDeleteBank(?User $user, QuestionBank $bank): bool
    {
        if (! $this->canManageBank($user, $bank)) {
            return false;
        }

        if ($user?->isSuperAdmin() || $bank->is_owner_bank || $bank->visibility !== QuestionBank::VISIBILITY_PUBLIC) {
            return true;
        }

        return $user?->isSchoolAdmin()
            && $bank->school_id !== null
            && in_array((int) $bank->school_id, $user->managedSchoolIds(), true);
    }

    private function canModifyContent(?User $user, BankQuestion|Passage $content, QuestionBank $bank, ?int $activeSchoolId): bool
    {
        return $this->memberAllowsWrite($user, $bank) && (! $bank->is_owner_bank
            || $user?->isSuperAdmin()
            || ($this->canWriteBank($user, $bank, $activeSchoolId) && $activeSchoolId !== null && (int) $content->creator?->school_id === $activeSchoolId));
    }
}
