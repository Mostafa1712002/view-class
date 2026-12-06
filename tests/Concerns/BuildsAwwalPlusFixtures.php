<?php

namespace Tests\Concerns;

use App\Models\BankQuestion;
use App\Models\QuestionBank;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

trait BuildsAwwalPlusFixtures
{
    public function refreshDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        foreach (glob(database_path('migrations/*.php')) as $path) {
            try {
                (require $path)->up();
            } catch (\Throwable $e) {
                if (! str_contains($e->getMessage(), 'MODIFY')) {
                    throw $e;
                }
            }
        }

        // Mirror the final status constraint from the MySQL-only widening migration.
        Schema::table('bank_questions', fn (Blueprint $table) => $table
            ->enum('status', BankQuestion::STATUSES)->default('approved')->change());
    }

    private function bank(?School $school, array $attributes = []): QuestionBank
    {
        return QuestionBank::create($attributes + ['school_id' => $school?->id, 'name_ar' => 'Test bank', 'visibility' => 'private']);
    }

    private function question(QuestionBank $bank, User $creator, array $attributes = []): BankQuestion
    {
        return $bank->questions()->create($attributes + ['type' => 'essay', 'body_ar' => 'Question from another school', 'created_by' => $creator->id]);
    }
}
