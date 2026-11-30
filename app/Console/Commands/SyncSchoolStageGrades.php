<?php

namespace App\Console\Commands;

use App\Models\School;
use Illuminate\Console\Command;

/**
 * Backfill: give every school the standard grades of its stage.
 * Idempotent and add-only; run with --dry-run first.
 */
class SyncSchoolStageGrades extends Command
{
    protected $signature = 'vc:sync-stage-grades {--dry-run : Report only, write nothing}';

    protected $description = 'Add missing standard grade levels for each school stage (never deletes or renames)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $added = 0;

        foreach (School::orderBy('id')->get() as $school) {
            $label = "#{$school->id} ".($school->name_ar ?: $school->name)." [stage={$school->stage}]";
            if (! in_array($school->stage, ['primary', 'intermediate', 'secondary'], true)) {
                $this->warn("$label SKIPPED: no/unknown stage");

                continue;
            }
            $r = $school->syncStageGrades($dry);
            $added += count($r['added']);
            if (! $r['added'] && ! $r['twin'] && ! $r['off_stage']) {
                continue;
            }
            $this->line($label);
            foreach ($r['added'] as $n) {
                $this->line('  + '.$n);
            }
            foreach ($r['twin'] as $n) {
                $this->line('  ~ unnumbered, needs standardization: '.$n);
            }
            foreach ($r['off_stage'] as $o) {
                $this->line("  ! off-stage: {$o['name']} (classes {$o['classes']}, students {$o['students']})");
            }
        }

        $this->info(($dry ? '[dry-run] would add ' : 'added ').$added.' grade levels');

        return self::SUCCESS;
    }
}
