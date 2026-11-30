<?php

namespace App\Modules\ViewClassSync\Actions;

use App\Models\Announcement;
use App\Models\VirtualClass;
use App\Modules\ViewClassSync\DTOs\SyncReport;
use App\Modules\ViewClassSync\Repositories\Contracts\ViewClassSyncRepository;
use App\Modules\ViewClassSync\Support\GradeMap;
use App\Modules\ViewClassSync\Support\SnapshotReader;
use Illuminate\Support\Facades\DB;

/**
 * History tables of the full crawl, into modules that already exist here:
 *   Lectures.index           → class_periods (natural unique key)
 *   attendees.period.report  → attendances, one row per student/class/date/period (unique key)
 *   attendees.day.report     → attendances with period NULL (daily; deduped against existing rows)
 *   smart_class.index        → virtual_classes  (source_links 'virtual_class')
 *   Advertisement.index      → announcements    (source_links 'announcement', per school)
 * One school at a time: the attendance files are too big to hold together.
 * Nothing here notifies anyone: notify flags off, attendance marked notified_parent.
 */
final class SyncHistoryAction
{
    /**
     * Source attendance_type → local status. Inferred from the data, the source has no labels:
     * the period report is a full roll call (~99% of enrolled students per session); type 2 is
     * the only type of students with no other row (= present), 1 is the only one ever excused
     * (= absent), 3 is rare (= late).
     */
    public const ATTENDANCE_STATUS = ['2' => 'present', '1' => 'absent', '3' => 'late'];

    /** Period names → ordinal («الحصة الثالثة», «الحصه الاولى», «3»). */
    private const ORDINALS = [
        'الاولي' => 1, 'الثانيه' => 2, 'الثالثه' => 3, 'الرابعه' => 4, 'الخامسه' => 5,
        'السادسه' => 6, 'السابعه' => 7, 'الثامنه' => 8, 'التاسعه' => 9, 'العاشره' => 10,
    ];

    /** Numbers for slots whose name gives no free ordinal start here (tinyint column). */
    private const FALLBACK_PERIOD = 21;

    public function __construct(private ViewClassSyncRepository $repo) {}

    public function execute(SnapshotReader $src, SyncReport $report, bool $dryRun = false, bool $withAttendance = true): void
    {
        if (! $src->fullLayout) {
            return;
        }
        foreach (array_keys($src->schools) as $sid) {
            $schoolId = $this->repo->linkedId('school', $sid);
            if (! $schoolId) {
                continue;
            }
            $lectures = $this->classPeriods($src, $sid, $schoolId, $report);
            if ($withAttendance) {
                $this->attendance($src, $sid, $schoolId, $lectures, $report, $dryRun);
            }
            DB::transaction(fn () => $this->virtualClasses($src, $sid, $schoolId, $report));
            DB::transaction(fn () => $this->announcements($src, $sid, $schoolId, $report));
        }
    }

    /** @return array<string, int> "subject|class" (source ids) => source teacher id */
    private function classPeriods(SnapshotReader $src, int $sid, int $schoolId, SyncReport $report): array
    {
        $lectures = [];
        $rows = [];
        foreach ($src->table($sid, 'Lectures.index') as $l) {
            $lectures[(int) $l['subect_id'].'|'.(int) $l['class_id']] = (int) $l['teacher_id'];
            $teacher = $this->repo->linkedId('user', (int) $l['teacher_id']);
            $class = $this->repo->linkedId('class', (int) $l['class_id']);
            $subject = $this->repo->linkedId('subject', (int) $l['subect_id']);
            $grade = GradeMap::resolve((string) ($src->classes[(int) $l['class_id']]['grade'] ?? ''));
            if (! $teacher || ! $class || ! $subject || ! $grade) {
                $report->note('class periods skipped (teacher/class/subject not imported)');

                continue;
            }
            $rows[] = ['school_id' => $schoolId, 'teacher_id' => $teacher, 'class_id' => $class, 'subject_id' => $subject,
                'grade_level' => max(0, $grade['grade_level']), 'created_at' => now(), 'updated_at' => now()];
        }
        $created = $this->repo->insertIgnore('class_periods', $rows);
        $report->add($sid, 'class_period', 'created', $created);
        $report->add($sid, 'class_period', 'unchanged', count($rows) - $created);

        return $lectures;
    }

    private function attendance(SnapshotReader $src, int $sid, int $schoolId, array $lectures, SyncReport $report, bool $dryRun): void
    {
        $period = $src->table($sid, 'attendees.period.report');
        $daily = $src->table($sid, 'attendees.day.report');
        if (! $period && ! $daily) {
            return;
        }
        $periodNo = $this->periodNumbers($period, $report, $dryRun);
        $years = $this->repo->schoolYears($schoolId);
        $classTeachers = [];
        foreach ($lectures as $key => $teacher) {
            $classTeachers[(int) explode('|', $key)[1]] ??= $teacher;
        }

        $classIds = [];
        $rows = [];
        foreach ([[$period, true], [$daily, false]] as [$sourceRows, $isPeriod]) {
            foreach ($sourceRows as $r) {
                $status = self::ATTENDANCE_STATUS[(string) $r['attendance_type']] ?? null;
                $student = $this->repo->linkedId('user', (int) $r['user_id']);
                $class = $this->repo->linkedId('class', (int) $r['class_id']);
                $subjectSrc = $isPeriod ? (int) $r['subject_id'] : 0;
                $teacher = $this->repo->linkedId('user', (int) $r['author'])
                    ?? $this->repo->linkedId('user', $lectures[$subjectSrc.'|'.(int) $r['class_id']] ?? ($classTeachers[(int) $r['class_id']] ?? 0));
                $year = $this->yearFor($years, (string) $r['attendance_date']) ?? ($class ? $this->repo->classYearId($class) : null);
                if (! $status || ! $student || ! $class || ! $teacher || ! $year) {
                    $report->note('attendance rows skipped ('.(! $status ? 'unknown type' : (! $student || ! $class ? 'student/class not imported' : 'no teacher or year')).')');

                    continue;
                }
                $excused = (string) ($r['excused'] ?? '0') === '1';
                $classIds[$class] = true;
                $rows[] = [
                    'student_id' => $student, 'class_id' => $class,
                    'subject_id' => $subjectSrc ? $this->repo->linkedId('subject', $subjectSrc) : null,
                    'teacher_id' => $teacher, 'academic_year_id' => $year,
                    'date' => substr((string) $r['attendance_date'], 0, 10),
                    'period' => $isPeriod ? $periodNo[(int) $r['period_id']] : null,
                    'status' => $excused && $status === 'absent' ? 'excused' : $status,
                    'notes' => isset($r['note']) && trim((string) $r['note']) !== '' ? (string) $r['note'] : null,
                    'notified_parent' => true, // history: the absence messenger must not pick it up
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }

        // The unique key ignores period NULL (daily rows): dedupe against what is there.
        $seen = $this->repo->attendanceKeys(array_keys($classIds));
        $new = [];
        foreach ($rows as $row) {
            $key = $row['student_id'].'|'.$row['class_id'].'|'.$row['date'].'|'.$row['period'];
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $new[] = $row;
            }
        }
        $created = $dryRun ? count($new) : $this->repo->insertIgnore('attendances', $new);
        $report->add($sid, 'attendance', 'created', $created);
        $report->add($sid, 'attendance', 'unchanged', count($rows) - count($new));
        $report->note('attendance rows merged (same student/class/date/period)', count($new) - $created);
    }

    /**
     * Source period_id (a class's timetable slot, reused across dates) → local period number,
     * kept in source_links so a later snapshot reuses it. The ordinal from the slot name when
     * it is free in that class, else 21, 22, … (unnamed slots / two slots with one name).
     * ponytail: "free" is checked against this snapshot's slots of the class only.
     *
     * @return array<int, int>
     */
    private function periodNumbers(array $rows, SyncReport $report, bool $dryRun): array
    {
        $slots = [];
        foreach ($rows as $r) {
            $slots[(int) $r['class_id']][(int) $r['period_id']] ??= [$this->ordinal($r['period'] ?? null), (string) ($r['period_start_time'] ?? '99')];
        }
        $numbers = [];
        $new = [];
        foreach ($slots as $classSlots) {
            uksort($classSlots, fn ($a, $b) => [$classSlots[$a][0] ?? 99, $classSlots[$a][1], $a] <=> [$classSlots[$b][0] ?? 99, $classSlots[$b][1], $b]);
            $taken = [];
            foreach (array_keys($classSlots) as $pid) {
                if ($n = $this->repo->linkedId('period', $pid)) {
                    $numbers[$pid] = $taken[$n] = $n;
                }
            }
            foreach ($classSlots as $pid => [$ordinal]) {
                if (isset($numbers[$pid])) {
                    continue;
                }
                $n = $ordinal && ! isset($taken[$ordinal]) ? $ordinal : self::FALLBACK_PERIOD;
                while (isset($taken[$n])) {
                    $n++;
                }
                $numbers[$pid] = $new[$pid] = $taken[$n] = $n;
                if ($n >= self::FALLBACK_PERIOD) {
                    $report->note('attendance slots without a free period number → 21+');
                }
            }
        }
        if ($new && ! $dryRun) {
            $this->repo->linkMany('period', $new);
        }

        return $numbers;
    }

    private function ordinal(mixed $name): ?int
    {
        $name = trim(str_replace(['الحصة', 'الحصه', 'أ', 'إ', 'ة', 'ى'], ['', '', 'ا', 'ا', 'ه', 'ي'], (string) $name));
        if (preg_match('/^\d{1,2}$/', $name)) {
            return (int) $name ?: null;
        }

        return self::ORDINALS[$name] ?? null;
    }

    private function yearFor(array $years, string $date): ?int
    {
        $date = substr($date, 0, 10);
        foreach ($years as $y) {
            if ($date >= $y['start'] && $date <= $y['end']) {
                return $y['id'];
            }
        }

        return null;
    }

    private function virtualClasses(SnapshotReader $src, int $sid, int $schoolId, SyncReport $report): void
    {
        $classIndex = [];
        foreach ($src->classes as $cid => $c) {
            if ($c['school'] === $sid) {
                $classIndex[$c['grade'].'|'.$c['name']] = $cid;
            }
        }
        foreach ($src->table($sid, 'smart_class.index') as $v) {
            $teacher = $this->repo->linkedId('user', (int) $v['teacher_id']);
            if (! $teacher || empty($v['start_time'])) {
                $report->note('virtual classes skipped (teacher not imported)');

                continue;
            }
            // «الأول الابتدائي\n1 <br/> الحصة الثامنة» → grade + class name.
            $classIds = [];
            foreach ((array) ($v['classes'] ?? []) as $label) {
                [$grade, $name] = array_pad(array_map('trim', explode("\n", trim(explode('<br', (string) $label)[0]))), 2, '');
                if (($cid = $classIndex[$grade.'|'.$name] ?? null) && ($local = $this->repo->linkedId('class', $cid))) {
                    $classIds[] = $local;
                }
            }
            $start = substr((string) $v['start_time'], 0, 19);
            $platform = in_array($v['platform'] ?? '', ['zoom', 'teams'], true) ? $v['platform'] : 'external';
            [, $status] = $this->repo->syncLinked('virtual_class', (int) $v['id'], VirtualClass::class, [
                'school_id' => $schoolId, 'teacher_id' => $teacher, 'created_by' => $teacher,
                'title' => mb_substr(trim((string) $v['title']) ?: (string) ($v['subject'] ?? '-'), 0, 160),
                'class_id' => count($classIds) === 1 ? $classIds[0] : null,
                'scheduled_at' => $start, 'duration_minutes' => max(1, (int) ($v['class_period'] ?? 0) ?: 45),
                'status' => ! ($v['is_active'] ?? true) ? 'cancelled' : ($start < now()->format('Y-m-d H:i:s') ? 'ended' : 'scheduled'),
                'platform' => $platform,
                'zoom_meeting_id' => $platform === 'zoom' ? (mb_substr((string) ($v['zoom_meeting_id'] ?? ''), 0, 40) ?: null) : null,
                'join_url' => $v['class_url'] ?? null,
                'external_url' => $v['video_url'] ?? null,
                'target_type' => 'students',
                'class_ids' => $classIds ?: null,
            ]);
            $report->add($sid, 'virtual_class', $status);
        }
    }

    private function announcements(SnapshotReader $src, int $sid, int $schoolId, SyncReport $report): void
    {
        $today = now()->format('Y-m-d');
        foreach ($src->table($sid, 'Advertisement.index') as $a) {
            $end = $a['end_date'] ?? null;
            $live = ($a['is_active'] ?? false) && ($a['status'] ?? false) && (! $end || $end >= $today);
            $button = trim(implode(' ', array_filter([$a['button_text'] ?? null, $a['button_url'] ?? null])));
            // Ads repeat in every school they target: one announcement per school.
            [, $status] = $this->repo->syncLinked('announcement', $sid.':'.(int) $a['id'], Announcement::class, [
                'school_id' => $schoolId, 'title' => mb_substr(trim((string) $a['title']) ?: '-', 0, 255),
                'body' => $button ?: null, 'type' => 'normal', 'target_type' => 'all',
                'status' => $live ? 'published' : 'stopped',
                'starts_at' => $a['start_date'] ?: null, 'ends_at' => $end ?: null,
                'published_at' => $a['start_date'] ?: null,
            ], ['show_on_login' => false, 'require_read_ack' => false, 'notify_internal' => false, 'notify_sms' => false, 'notify_whatsapp' => false]);
            $report->add($sid, 'announcement', $status);
        }
    }
}
