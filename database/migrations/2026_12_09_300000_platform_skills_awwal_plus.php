<?php

use App\Support\AwwalPlus\PlusSubjectRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LINK_COLUMNS = ['external_platform', 'external_id', 'sync_status', 'sync_error', 'last_synced_at'];

    private const LINK_INDEX = ['external_platform', 'external_id'];

    private const PIVOTS = ['skill_weeks' => 'week_number', 'skill_grades' => 'grade_level'];

    public function shouldRun(): bool
    {
        return (bool) config('awwal_plus.sync');
    }

    public function up(): void
    {
        if (! $this->shouldRun() || ! Schema::hasTable('skills')) {
            return;
        }

        $missing = array_diff(self::LINK_COLUMNS, Schema::getColumnListing('skills'));
        Schema::table('skills', function (Blueprint $table) use ($missing) {
            foreach ($missing as $column) {
                (match ($column) {
                    'external_platform' => $table->string($column, 32),
                    'external_id' => $table->unsignedBigInteger($column),
                    'sync_status' => $table->string($column, 20),
                    'sync_error' => $table->text($column),
                    'last_synced_at' => $table->timestamp($column),
                })->nullable();
            }
        });
        if (! Schema::hasIndex('skills', self::LINK_INDEX, 'unique')) {
            Schema::table('skills', fn (Blueprint $table) => $table->unique(self::LINK_INDEX));
        }

        foreach (self::PIVOTS as $pivot => $column) {
            if (! Schema::hasTable($pivot)) {
                Schema::create($pivot, function (Blueprint $table) use ($column) {
                    $table->id();
                    $table->foreignId('skill_id')->constrained('skills')->cascadeOnDelete();
                    $table->unsignedTinyInteger($column);
                    $table->timestamps();
                    $table->unique(['skill_id', $column]);
                });
            }
        }

        DB::transaction(fn () => $this->backfill());
    }

    private function backfill(): void
    {
        $ready = DB::table('subjects')->whereNull('school_id')->whereNull('deleted_at')
            ->orderBy('id')->get(['id', 'name'])->keyBy('id');
        $readyByName = $ready->groupBy(fn ($subject) => PlusSubjectRules::normalizeName($subject->name));
        $subjectTargets = DB::table('subjects')->whereNotNull('school_id')
            ->get(['id', 'name', 'template_subject_id'])
            ->mapWithKeys(fn ($subject) => [
                $subject->id => $ready->get($subject->template_subject_id)?->id
                    ?? $readyByName->get(PlusSubjectRules::normalizeName($subject->name))?->first()->id
                    ?? $subject->id,
            ]);

        $skills = DB::table('skills')->orderBy('id')->get();
        $kept = $duplicates = [];
        foreach ($skills as $skill) {
            $subjectId = $subjectTargets->get($skill->subject_id, $skill->subject_id);
            $key = serialize([PlusSubjectRules::normalizeName($skill->name), $subjectId, $skill->term_number, $skill->deleted_at === null]);
            if (isset($kept[$key])) {
                $duplicates[$skill->id] = $kept[$key]->id;
            } else {
                $skill->subject_id = $subjectId;
                $kept[$key] = $skill;
            }
        }

        $minimums = [];
        foreach (self::PIVOTS as $pivot => $column) {
            $values = [];
            foreach (DB::table($pivot)->get(['skill_id', $column]) as $row) {
                $values[$duplicates[$row->skill_id] ?? $row->skill_id][$row->$column] = true;
            }
            foreach ($skills as $skill) {
                if ($skill->$column !== null) {
                    $values[$duplicates[$skill->id] ?? $skill->id][$skill->$column] = true;
                }
            }

            $rows = [];
            $now = now();
            foreach ($values as $skillId => $numbers) {
                $minimums[$skillId][$column] = min(array_keys($numbers));
                foreach (array_keys($numbers) as $number) {
                    $rows[] = ['skill_id' => $skillId, $column => $number, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table($pivot)->insertOrIgnore($chunk);
            }
        }

        DB::table('skills')->whereNotNull('school_id')->update(['school_id' => null]);
        $references = array_filter(['bank_questions', 'passages'], fn ($table) => Schema::hasTable($table) && Schema::hasColumn($table, 'skill_id'));
        foreach ($duplicates as $mergedId => $keptId) {
            foreach ($references as $table) {
                DB::table($table)->where('skill_id', $mergedId)->update(['skill_id' => $keptId]);
            }
        }
        foreach (array_chunk(array_keys($duplicates), 500) as $ids) {
            DB::table('skills')->whereIn('id', $ids)->delete();
        }
        foreach ($kept as $skill) {
            $data = ($minimums[$skill->id] ?? []) + ['subject_id' => $skill->subject_id, 'week_number' => null, 'grade_level' => null];
            DB::table('skills')->where('id', $skill->id)->update($data);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::PIVOTS) as $pivot) {
            Schema::dropIfExists($pivot);
        }
        if (! Schema::hasTable('skills')) {
            return;
        }
        if (Schema::hasIndex('skills', 'skills_external_platform_external_id_unique')) {
            Schema::table('skills', fn (Blueprint $table) => $table->dropUnique(self::LINK_INDEX));
        }
        $columns = array_values(array_intersect(self::LINK_COLUMNS, Schema::getColumnListing('skills')));
        if ($columns !== []) {
            Schema::table('skills', fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }
};
