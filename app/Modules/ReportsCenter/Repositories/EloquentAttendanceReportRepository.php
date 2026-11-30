<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\InternalMail;
use App\Models\User;
use App\Modules\Mail\Repositories\Contracts\MailboxRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\AttendanceReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentAttendanceReportRepository implements AttendanceReportRepository
{
    private const ABSENT = "attendances.status IN ('absent', 'excused')";

    private const PRESENT = "attendances.status IN ('present', 'late')";

    private const LATE = "attendances.status = 'late'";

    private const EXCUSED = "(attendances.status = 'excused' OR COALESCE(attendances.excuse_status, '') = 'accepted')";

    private const DAY = 'attendances.period IS NULL';

    private const PERIOD = 'attendances.period IS NOT NULL';

    public function __construct(private MailboxRepository $mailbox, private StudentQuery $students) {}

    public function records(ReportFilters $filters, ?int $studentId = null, string $kind = 'absence'): Collection
    {
        return $this->attendance($filters, $kind)
            ->when($studentId !== null, fn ($query) => $query->where('attendances.student_id', $studentId))
            ->leftJoin('subjects as subject', function ($join) {
                $join->on('subject.id', '=', 'attendances.subject_id')->on('subject.school_id', '=', 'section.school_id');
            })->leftJoin('users as teacher', function ($join) {
                $join->on('teacher.id', '=', 'attendances.teacher_id')->on('teacher.school_id', '=', 'section.school_id')
                    ->whereNull('teacher.deleted_at');
            })
            ->orderBy('attendances.date')->orderBy('attendances.period')->orderBy('student.name')->orderBy('attendances.id')
            ->limit(ReportFilters::LIMIT)
            ->get([
                'attendances.*', 'student.name as student_name', 'subject.name as subject_name',
                'teacher.name as teacher_name', 'class.name as class_name', 'class.division as class_division',
            ]);
    }

    public function counts(ReportFilters $filters, string $kind): Collection
    {
        $query = $this->attendance($filters, $kind)->select('attendances.student_id', 'student.name as student_name')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('attendances.student_id', 'student.name')
            ->orderBy('student.name')->orderBy('attendances.student_id')
            ->limit(ReportFilters::LIMIT);

        if ($kind !== 'presence') {
            $query->selectRaw('SUM(CASE WHEN '.self::EXCUSED.' THEN 1 ELSE 0 END) as excused');
        }

        return $query->get();
    }

    public function aggregate(ReportFilters $filters): Collection
    {
        $day = self::DAY;
        $period = self::PERIOD;
        $present = self::PRESENT;
        $absent = self::ABSENT;
        $excused = self::EXCUSED;
        $late = self::LATE;
        $measures = [
            'day_presence' => "$day AND $present",
            'day_excused' => "$day AND $absent AND $excused",
            'day_unexcused' => "$day AND $absent AND NOT $excused",
            'day_absent' => "$day AND $absent",
            'day_late' => "$day AND $late",
            'period_late' => "$period AND $late",
            'period_excused' => "$period AND $absent AND $excused",
            'period_unexcused' => "$period AND $absent AND NOT $excused",
            'period_absent' => "$period AND $absent",
            'notified_count' => "$absent AND attendances.notified_parent = 1",
        ];
        $query = $this->attendance($filters, 'all')
            ->select('attendances.student_id', 'student.name as student_name')
            ->groupBy('attendances.student_id', 'student.name')
            ->orderBy('student.name')->orderBy('attendances.student_id')
            ->limit(ReportFilters::LIMIT);
        foreach ($measures as $key => $predicate) {
            $query->selectRaw("SUM(CASE WHEN $predicate THEN 1 ELSE 0 END) as $key");
        }

        $query = match ($filters->get('measure')) {
            'unexcused' => $query->havingRaw('day_unexcused + period_unexcused > 0'),
            'excused' => $query->havingRaw('day_excused + period_excused > 0'),
            'late' => $query->having('period_late', '>', 0),
            'present' => $query->having('day_presence', '>', 0),
            default => $query,
        };

        return $query->get();
    }

    public function placements(Collection $studentIds, ReportFilters $filters): Collection
    {
        $query = $this->students->query($filters)->whereIntegerInRaw('users.id', $studentIds->unique()->all());

        return $this->students->withPlacement($query, $filters)->get()
            ->mapWithKeys(fn (User $student) => [$student->id => $this->students->placement($student)]);
    }

    public function messageTargets(ReportFilters $filters, string $kind, string $selection, array $ids, array $audiences): Collection
    {
        $field = $selection === 'students' ? 'student_id' : 'id';
        $records = $this->attendance($filters, $kind)->whereIntegerInRaw("attendances.$field", $ids)
            ->when($filters->get('student_id'), fn ($q, $id) => $q->where('attendances.student_id', $id))
            ->orderBy('attendances.id')
            ->get(['attendances.id', 'attendances.student_id', 'attendances.date', 'attendances.status',
                'attendances.excuse_status', 'class.name as class_name', 'class.division as class_division'])
            ->groupBy('student_id');

        $students = $this->students->query($filters)->whereIntegerInRaw('users.id', $records->keys()->all());
        if (in_array('parents', $audiences, true)) {
            $students->with(['parents' => fn ($q) => $q->where('parent_student.can_receive_notifications', true)
                ->whereIn('users.school_id', array_keys($filters->schoolRanges))
                ->whereHas('roles', fn ($r) => $r->where('slug', 'parent'))]);
        }

        return $students->orderBy('name')->get()->map(function (User $student) use ($records, $audiences) {
            $recipients = collect();
            if (in_array('parents', $audiences, true)) {
                $recipients = $student->parents->where('school_id', $student->school_id)->values();
            }
            if (in_array('students', $audiences, true)) {
                $recipients->push($student);
            }

            return [
                'student' => $student,
                'records' => $records[$student->id],
                'recipients' => $recipients->unique('id')->values(),
            ];
        })->values();
    }

    public function sendMessages(int $senderId, ReportFilters $filters, callable $resolveMessages): int
    {
        return DB::transaction(function () use ($senderId, $filters, $resolveMessages) {
            $messages = $resolveMessages();
            $recordIds = [];
            foreach ($messages as $message) {
                $mail = InternalMail::create($message['mail'] + ['sender_id' => $senderId, 'is_draft' => false]);
                $this->mailbox->syncRecipients($mail, $message['recipients'], false);

                array_push($recordIds, ...$message['records']);

                ActivityLog::log('reports_center.message', __('reports_center.message_audit'), $mail, null, [
                    'student_id' => $mail->related_student_id,
                    'school_id' => $mail->school_id,
                    'records' => count($message['records']),
                ]);
            }

            sort($recordIds, SORT_NUMERIC);
            foreach (array_chunk($recordIds, 1000) as $batch) {
                Attendance::query()->whereIntegerInRaw('id', $batch)
                    ->whereIn('class_id', $this->scopedClasses($filters))->update(['notified_parent' => true]);
            }

            return count($messages);
        }, 3);
    }

    private function attendance(ReportFilters $filters, string $kind): Builder
    {
        $query = Attendance::query()
            ->whereIn('attendances.class_id', $this->scopedClasses($filters))
            ->join('classes as class', 'class.id', '=', 'attendances.class_id')
            ->join('sections as section', 'section.id', '=', 'class.section_id')
            ->join('users as student', function ($join) {
                $join->on('student.id', '=', 'attendances.student_id')->on('student.school_id', '=', 'section.school_id');
            })
            ->whereIn('attendances.student_id', $this->students->query($filters)->select('users.id'))
            ->when($filters->get('section_id'), fn ($q, $id) => $q->where('section.id', $id))
            ->when($filters->get('class_id'), fn ($q, $id) => $q->where('class.id', $id));
        $this->students->constrainDates($query, $filters, 'section.school_id', 'attendances.date');

        if ($kind === 'all') {
            return $query;
        }

        return $query->whereRaw(match ($kind) {
            'presence' => self::PRESENT,
            'late' => self::LATE,
            'absence' => self::ABSENT,
        })->whereRaw($filters->get('type', 'period') === 'day' ? self::DAY : self::PERIOD);
    }

    private function scopedClasses(ReportFilters $filters): QueryBuilder
    {
        return DB::table('classes')->join('sections', 'sections.id', '=', 'classes.section_id')
            ->whereIn('sections.school_id', array_keys($filters->schoolRanges))->select('classes.id');
    }
}
