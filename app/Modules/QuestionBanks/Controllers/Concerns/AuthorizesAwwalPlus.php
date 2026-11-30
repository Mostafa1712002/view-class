<?php

namespace App\Modules\QuestionBanks\Controllers\Concerns;

use App\Models\BankQuestion;
use App\Models\QuestionBank;
use App\Modules\QuestionBankCore\Models\Passage;
use App\Modules\QuestionBanks\Support\AwwalPlusAccess;
use Illuminate\Support\Collection;

trait AuthorizesAwwalPlus
{
    private function authorizeBankWrite(QuestionBank $bank): void
    {
        abort_unless(
            (new AwwalPlusAccess)->canWriteBank(auth()->user(), $bank, $this->activeSchoolId()),
            403,
            __('question_banks.awwal_plus_write_forbidden')
        );
    }

    private function authorizeQuestionModification(BankQuestion $question, QuestionBank $bank, ?AwwalPlusAccess $access = null): void
    {
        abort_unless(
            ($access ?? new AwwalPlusAccess)->canModifyQuestion(auth()->user(), $question, $bank, $this->activeSchoolId()),
            403,
            __('question_banks.awwal_plus_write_forbidden')
        );
    }

    private function authorizePassageModification(Passage $passage): void
    {
        abort_unless(
            (new AwwalPlusAccess)->canModifyPassage(auth()->user(), $passage, $passage->bank, $this->activeSchoolId()),
            403,
            __('question_banks.awwal_plus_write_forbidden')
        );
    }

    private function writableBanks(Collection $banks): Collection
    {
        $access = new AwwalPlusAccess;
        $user = auth()->user();
        $schoolId = $this->activeSchoolId();

        return $banks->filter(fn (QuestionBank $bank) => $access->canWriteBank($user, $bank, $schoolId));
    }
}
