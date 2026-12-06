<?php

namespace App\Modules\Subjects\Repositories;

use App\Models\SchedulePeriod;
use App\Models\Subject;
use App\Modules\Subjects\Repositories\Contracts\SubjectRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class EloquentSubjectRepository implements SubjectRepository
{
    public function paginate(?int $schoolId, ?string $search = null, int $perPage = 25): LengthAwarePaginator
    {
        $query = Subject::query()
            ->with(['units' => fn ($q) => $q->withCount('lessons')])
            ->withCount('units');

        if ($schoolId !== null) {
            $query->where('school_id', $schoolId);
        }

        if ($search !== null && $search !== '') {
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle) {
                $q->where('name', 'like', $needle)
                    ->orWhere('name_en', 'like', $needle)
                    ->orWhere('code', 'like', $needle)
                    ->orWhere('section', 'like', $needle);
            });
        }

        return $query->orderBy('certificate_order')
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function findScoped(int $id, ?int $schoolId): ?Subject
    {
        $query = Subject::query()->with('units.lessons')->whereKey($id);

        if ($schoolId !== null) {
            $query->where('school_id', $schoolId);
        }

        return $query->first();
    }

    public function create(array $payload): Subject
    {
        return Subject::create($this->withoutNulls($payload));
    }

    public function update(Subject $subject, array $payload): Subject
    {
        $subject->fill($this->withoutNulls($payload));
        $subject->save();

        return $subject->refresh();
    }

    public function delete(Subject $subject): void
    {
        $subject->delete();
    }

    public function bulkSetCreditHours(?int $schoolId, array $creditHoursById): int
    {
        $count = 0;
        foreach ($creditHoursById as $id => $hours) {
            $query = Subject::query()->whereKey((int) $id);

            if ($schoolId !== null) {
                $query->where('school_id', $schoolId);
            }

            $count += $query->update(['credit_hours' => $hours === '' ? null : (int) $hours]);
        }

        return $count;
    }

    public function platformTemplates(): iterable
    {
        return Subject::query()->whereNull('school_id')->orderBy('name')->get();
    }

    public function subjectsForGradeLevel(?int $schoolId, int $level): iterable
    {
        $query = Subject::query();

        if ($schoolId !== null) {
            $query->where('school_id', $schoolId);
        }

        // subjects.grade_levels stores levels as JSON-stringified ints e.g. ["1","2"]
        // so we match the string form for accuracy with existing data.
        $query->where(function ($q) use ($level) {
            $q->whereRaw('JSON_CONTAINS(grade_levels, ?)', ['"' . $level . '"'])
              ->orWhereRaw('JSON_CONTAINS(grade_levels, ?)', [(string) $level]);
        });

        return $query->orderBy('certificate_order')->orderBy('name')->get();
    }

    public function bulkSetCreditValues(?int $schoolId, array $hoursById, array $activeById): int
    {
        $count = 0;
        $ids   = array_unique(array_map('intval', array_keys($hoursById + $activeById)));

        foreach ($ids as $id) {
            if ($id <= 0) {
                continue;
            }

            $query = Subject::query()->whereKey($id);
            if ($schoolId !== null) {
                $query->where('school_id', $schoolId);
            }

            $payload = [];
            if (array_key_exists($id, $hoursById)) {
                $h = $hoursById[$id];
                $payload['credit_hours'] = ($h === '' || $h === null) ? null : (int) $h;
            }
            // Toggle: the array only carries IDs whose switch was on. Missing => false.
            $payload['credit_hours_active'] = ! empty($activeById[$id]);

            $count += $query->update($payload);
        }

        return $count;
    }

    public function teacherSubjects(int $teacherId, ?int $schoolId): iterable
    {
        // Source 1: the timetable — periods this teacher is scheduled to teach
        // on an active schedule (mirrors ScheduleController::teacherSchedule()).
        $viaSchedule = SchedulePeriod::query()
            ->where('teacher_id', $teacherId)
            ->whereHas('schedule', fn ($q) => $q->active())
            ->pluck('subject_id');

        // Source 2: direct teacher↔subject assignment (subject_teacher pivot;
        // column is `user_id`, not `teacher_id` — see ResolvesTeacherStudents).
        $viaAssignment = DB::table('subject_teacher')
            ->where('user_id', $teacherId)
            ->pluck('subject_id');

        $subjectIds = $viaSchedule->merge($viaAssignment)->filter()->unique()->values();

        if ($subjectIds->isEmpty()) {
            return collect();
        }

        $query = Subject::query()->whereIn('id', $subjectIds)->where('is_active', true);

        if ($schoolId !== null) {
            $query->where('school_id', $schoolId);
        }

        return $query->orderBy('certificate_order')->orderBy('name')->get();
    }

    private function withoutNulls(array $payload): array
    {
        return array_filter($payload, static fn ($value, $key) => $value !== null || $key === 'master_subject_id', ARRAY_FILTER_USE_BOTH);
    }
}
