<?php

namespace App\Console\Commands;

use App\Modules\ViewClassSync\Actions\SyncHistoryAction;
use App\Modules\ViewClassSync\Actions\SyncPeopleAction;
use App\Modules\ViewClassSync\Actions\SyncQuestionBanksAction;
use App\Modules\ViewClassSync\Actions\SyncRolePermissionsAction;
use App\Modules\ViewClassSync\Actions\SyncStructureAction;
use App\Modules\ViewClassSync\DTOs\SyncReport;
use App\Modules\ViewClassSync\Repositories\Contracts\ViewClassSyncRepository;
use App\Modules\ViewClassSync\Support\SnapshotReader;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Imports / re-syncs a my.viewclass.com snapshot (scripts/viewclass-sync/pull.py).
 * Idempotent: a second run with the same snapshot creates and updates nothing.
 * Output carries ids and counts only, never personal data.
 */
class SyncViewClassCommand extends Command
{
    protected $signature = 'vc:sync-viewclass
        {dir : snapshot directory (e.g. ~/vc-snapshot/2026-11-30)}
        {--school=* : only these source school ids}
        {--bank=* : only these source question bank ids}
        {--skip-questions : do not touch question banks}
        {--skip-history : full-crawl snapshot: skip attendance / class periods / virtual classes / announcements}
        {--skip-attendance : full-crawl snapshot: import every history table except attendance}
        {--dry-run : count what would change, write nothing}';

    protected $description = 'Import/sync schools, users, subjects, question banks from a my.viewclass.com snapshot';

    public function handle(): int
    {
        // One repository per run: its link cache must not outlive a (rolled back) dry run.
        $repo = app(ViewClassSyncRepository::class);
        $structure = app(SyncStructureAction::class, ['repo' => $repo]);
        $people = app(SyncPeopleAction::class, ['repo' => $repo]);
        $banks = app(SyncQuestionBanksAction::class, ['repo' => $repo]);
        $history = app(SyncHistoryAction::class, ['repo' => $repo]);
        $rolePerms = app(SyncRolePermissionsAction::class, ['repo' => $repo]);

        $dir = (string) preg_replace('#^~#', (string) getenv('HOME'), (string) $this->argument('dir'));
        $dryRun = (bool) $this->option('dry-run');
        $src = new SnapshotReader($dir, array_map('intval', $this->option('school')), array_map('intval', $this->option('bank')));
        $report = new SyncReport;

        $this->info(($dryRun ? '[dry-run] ' : '').'Snapshot: '.count($src->schools).' schools, '.count($src->people).' people, '
            .count($src->banks).' banks');

        $run = function () use ($structure, $people, $banks, $history, $rolePerms, $src, $report, $dryRun) {
            $this->line('· structure');
            DB::transaction(fn () => $structure->execute($src, $report));
            $this->line('· people');
            $people->execute($src, $report, $dryRun);
            $this->line('· staff title permissions (roles/*.json)');
            $rolePerms->execute($src, $report);
            if (! $this->option('skip-questions')) {
                $this->line('· question banks');
                $banks->execute($src, $report, $dryRun);
            }
            if ($src->fullLayout && ! $this->option('skip-history')) {
                $this->line('· history (class periods, attendance, virtual classes, announcements)');
                $history->execute($src, $report, $dryRun, ! $this->option('skip-attendance'));
            }
        };

        // No model events fire during the import (no mails / notifications to anyone).
        Model::withoutEvents(function () use ($run, $dryRun) {
            if (! $dryRun) {
                $run();

                return;
            }
            DB::beginTransaction();
            try {
                $run();
            } finally {
                DB::rollBack();
            }
        });

        $this->printReport($src, $report);

        return $report->failures ? self::FAILURE : self::SUCCESS;
    }

    private function printReport(SnapshotReader $src, SyncReport $report): void
    {
        $entities = ['school', 'grade', 'class', 'subject', 'book', 'teacher', 'school-admin', 'student', 'parent', 'parent_link', 'teaching_link'];
        $fmt = fn (array $s) => implode('/', [$s['created'] ?? 0, ($s['updated'] ?? 0) + ($s['linked'] ?? 0), $s['unchanged'] ?? 0]);

        $rows = [];
        foreach (array_keys($src->schools) as $sid) {
            $c = $report->counts[$sid] ?? [];
            $students = array_sum($c['student'] ?? []);
            $rows[] = array_merge([$sid], array_map(fn ($e) => $fmt($c[$e] ?? []), $entities), [
                $src->sourceCounts[$sid]['students_count'].($students === $src->sourceCounts[$sid]['students_count'] ? ' ✓' : ' ≠'),
            ]);
        }
        $this->newLine();
        $this->line('Per school (source id): created/updated+linked/unchanged. Users counted under their home school.');
        $this->table(array_merge(['school'], $entities, ['source students_count']), $rows);

        $global = [];
        foreach ($report->counts['global'] ?? [] as $entity => $s) {
            $global[] = [$entity, json_encode($s)];
        }
        foreach (['teacher', 'school-admin', 'staff', 'student', 'graduate', 'parent', 'grade', 'class', 'academic_year', 'term',
            'class_period', 'attendance', 'virtual_class', 'announcement', 'title_permissions'] as $e) {
            $global[] = ["{$e} (all)", json_encode($report->entityTotals($e))];
        }
        $this->table(['entity', 'counts'], $global);

        $notes = array_merge(
            array_map(fn ($k, $n) => [$k, $n], array_keys($src->skipped), $src->skipped),
            array_map(fn ($k, $n) => [$k, $n], array_keys($report->notes), $report->notes),
        );
        if ($notes) {
            $this->table(['note', 'n'], $notes);
        }
        if ($src->fullLayout) {
            // No target module here (clinic tables were dropped; no CRM / report-archive / coaching module).
            $this->line('Archived only (kept in the snapshot, not imported): clinics.medicalReports, Coaching, Support,'
                .' CustomerRM, adminreport.getReports, templates (certificates), rests, special_libraries, question banks (no questions in this layout).');
        }
        foreach (array_slice($report->failures, 0, 50) as $f) {
            $this->error($f);
        }
        $this->info(sprintf('Totals: %d created, %d updated, %d linked to existing users, %d failures.',
            $report->total('created'), $report->total('updated'), $report->total('linked'), count($report->failures)));
    }
}
