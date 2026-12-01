<?php

namespace App\Console\Commands;

use App\Models\School;
use Illuminate\Console\Command;

/**
 * Backfill: give every school the standard grades of its stage.
 * Use --dry-run to report changes without adding or removing grades.
 */
class SyncSchoolStageGrades extends Command
{
    protected $signature = 'vc:sync-stage-grades {--dry-run : Report only, no grades are added or removed}';

    protected $description = 'Add missing standard grade levels and remove empty off-stage grades';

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
            if (! $r['added'] && ! $r['twin'] && ! $r['off_stage'] && ! $r['removed']) {
                continue;
            }
            $this->line($label);
            foreach ($r['added'] as $n) {
                $this->line('  + '.$n);
            }
            foreach ($r['twin'] as $n) {
                $this->line('  ~ unnumbered, needs standardization: '.$n);
            }
            foreach ($r['removed'] as $n) {
                $this->line('  - removed empty off-stage: '.$n);
            }
            foreach ($r['off_stage'] as $o) {
                $this->line("  ! off-stage: {$o['name']} (classes {$o['classes']}, students {$o['students']})");
            }
        }

        $this->info(($dry ? '[dry-run] would add ' : 'added ').$added.' grade levels');

        return self::SUCCESS;
    }
}
