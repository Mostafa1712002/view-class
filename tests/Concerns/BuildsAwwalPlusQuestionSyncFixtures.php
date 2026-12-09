<?php

namespace Tests\Concerns;

use App\Models\BankQuestion;
use App\Models\Subject;
use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait BuildsAwwalPlusQuestionSyncFixtures
{
    public function refreshDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config([
            'awwal_plus.sync' => true,
            'academic_calendar.fixed_terms_weeks' => true,
            'awwal_plus.questions_path' => null,
            'awwal_plus.question_usage_tables' => ['answers', 'exam_questions'],
            'database.connections.awwal_plus' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);

        $paths = [];
        foreach (['0001_01_01_000000_*', '2025_11_30_*', '2026_04_21_*', '2026_04_26_*', '2026_04_27_*',
            '2026_04_28_10000[123]_*', '2026_04_28_11000[1234]_*', '2026_05_17_10000[12]_*',
            '2026_05_18_12006[123]_*', '2026_05_25_120000_su_*', '2026_05_25_12000[12]_qb_*',
            '2026_06_12_210001_*', '2026_06_15_50000[3467]_qbcore_*', '2026_08_05_120000_*',
            '2026_12_09_[123]00000_*', '2026_12_10_100000_awwal_plus_questions'] as $pattern) {
            $paths = array_merge($paths, glob(database_path('migrations/'.$pattern.'.php')));
        }
        sort($paths);
        foreach ($paths as $path) {
            $migration = require $path;
            if ($migration->shouldRun()) {
                try {
                    $migration->up();
                } catch (QueryException $exception) {
                    if (! str_contains($exception->getMessage(), 'MODIFY COLUMN type')) {
                        throw $exception;
                    }
                }
            }
        }
        // The deployed status migration widens a MySQL enum through raw ALTER statements.
        Schema::table('bank_questions', fn (Blueprint $table) => $table
            ->enum('status', BankQuestion::STATUSES)->default(BankQuestion::STATUS_APPROVED)->change());

        $this->createPlusTables();
    }

    private function createPlusTables(): void
    {
        $schema = $this->plus()->getSchemaBuilder();
        $schema->create('subjects', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type')->nullable();
            $table->timestamps();
        });
        $schema->create('grades', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('school_type_id');
        });
        $schema->create('classrooms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('Grade_id');
            $table->string('Name_Class');
        });
        foreach (['classroom_subject' => 'subject_id', 'classroom_question' => 'question_id'] as $pivot => $foreignKey) {
            $schema->create($pivot, function (Blueprint $table) use ($foreignKey) {
                $table->id();
                $table->unsignedBigInteger('classroom_id');
                $table->unsignedBigInteger($foreignKey);
                $table->timestamps();
            });
        }
        $schema->create('questions', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint')->nullable();
            $table->string('exam_type');
            $table->text('question_text')->nullable();
            $table->string('question_image')->nullable();
            $table->string('difficulty')->nullable();
            $table->string('term')->nullable();
            $table->integer('week')->nullable();
            $table->unsignedBigInteger('skill_id')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('type');
            $table->timestamps();
            $table->integer('question_order')->nullable();
            $table->integer('correct_answer')->nullable();
            $table->unsignedBigInteger('classroom_id')->nullable();
            $table->string('is_independent');
            $table->text('passage_text')->nullable();
            $table->text('options')->nullable();
            $table->text('skills')->nullable();
        });
        $schema->create('skills', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('term');
            $table->timestamps();
        });
        $schema->create('skill_weeks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('skill_id');
            $table->integer('week');
            $table->timestamps();
        });
        $schema->create('skill_classroom', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('skill_id');
            $table->unsignedBigInteger('classroom_id');
            $table->timestamps();
        });
        foreach (config('awwal_plus.question_usage_tables') as $tableName) {
            $schema->create($tableName, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('question_id');
            });
        }

        $this->plus()->table('grades')->insert([
            ['id' => 1, 'school_type_id' => 1],
            ['id' => 2, 'school_type_id' => 2],
        ]);
        $this->plus()->table('classrooms')->insert([
            ['id' => 11, 'Grade_id' => 1, 'Name_Class' => 'الصف الأول'],
            ['id' => 12, 'Grade_id' => 2, 'Name_Class' => 'الصف الأول'],
            ['id' => 13, 'Grade_id' => 1, 'Name_Class' => 'الصف الأول'],
            ['id' => 14, 'Grade_id' => 1, 'Name_Class' => 'غير محدد'],
        ]);
    }

    protected function plus(): Connection
    {
        return DB::connection('awwal_plus');
    }

    protected function import(): array
    {
        $counts = app(AwwalPlusQuestionSync::class)->import(chunk: 2);
        $this->assertSame($counts['plus_total'], $counts['imported'] + array_sum($counts['excluded']) + $counts['skipped']);

        return $counts;
    }

    protected function link(int $id): object
    {
        return DB::table('awwal_plus_questions')->where('plus_id', $id)->sole();
    }

    protected function plusSubject(?string $type = null): int
    {
        return $this->plus()->table('subjects')->insertGetId(['name' => 'اللغة العربية', 'type' => $type]);
    }

    protected function readySubject(): Subject
    {
        return Subject::factory()->create([
            'name' => 'اللغة العربية', 'school_id' => null, 'external_platform' => 'awwal_plus',
            'external_id' => $this->plusSubject(), 'sync_status' => 'linked',
        ]);
    }

    protected function question(int $subjectId, array $values = [], array $classrooms = []): int
    {
        $id = $this->plus()->table('questions')->insertGetId($values + [
            'subject_id' => $subjectId, 'type' => 'multiple_choice', 'exam_type' => 'regular',
            'is_independent' => 'independent', 'question_text' => '["السؤال"]', 'term' => 'first', 'difficulty' => 'medium',
            'options' => '[{"text":"أ","is_correct":false},{"text":"ب","is_correct":true}]',
        ]);
        if ($classrooms !== []) {
            $this->plus()->table('classroom_question')->insert(array_map(fn ($classroom) => [
                'question_id' => $id, 'classroom_id' => $classroom,
            ], $classrooms));
        }

        return $id;
    }
}
