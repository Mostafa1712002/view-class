<?php

namespace App\Modules\Lessons\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ClassRoom;
use App\Models\SchedulePeriod;
use App\Models\Subject;
use App\Models\User;
use App\Support\ActiveSchool;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * الجدول المتقدم — a visual, day-by-period board view of the lessons
 * (schedule_periods), filterable by class / teacher / subject.
 */
class LessonScheduleBoardController extends Controller
{
    protected function authorizeAccess(): void
    {
        $user = auth()->user();
        if (!$user || (!$user->isSuperAdmin() && !$user->isSchoolAdmin() && !\App\Modules\Users\Support\StaffAccess::actsAsSchoolAdmin($user))) {
            abort(403, trans('lessons_admin.errors.unauthorized'));
        }
    }

    public function index(Request $request): View
    {
        $this->authorizeAccess();

        $query = SchedulePeriod::query()
            ->with(['subject', 'teacher', 'substituteTeacher', 'schedule.classRoom.section']);

        if (!ActiveSchool::seesAllSchools()) {
            $query->whereHas('schedule.classRoom', fn ($q) => $q->forActiveSchool());
        }

        $filters = $request->only(['class_id', 'teacher_id', 'subject_id']);

        if (!empty($filters['class_id'])) {
            $query->whereHas('schedule', fn ($q) => $q->where('class_id', $filters['class_id']));
        }
        if (!empty($filters['teacher_id'])) {
            $query->where('teacher_id', $filters['teacher_id']);
        }
        if (!empty($filters['subject_id'])) {
            $query->where('subject_id', $filters['subject_id']);
        }

        // Grid keyed by "day-period".
        $lessons = $query->get();
        $grid = $lessons->groupBy(fn ($p) => $p->day_of_week . '-' . $p->period_number);

        // Number of period columns: largest period in the result, min 7.
        $maxPeriod = max(7, (int) $lessons->max('period_number'));

        $classes = ClassRoom::forActiveSchool()->with('section')->orderBy('name')->get();
        $teachers = User::forActiveSchool()->whereHas('roles', fn ($q) => $q->where('slug', 'teacher'))->orderBy('name')->get();
        $subjects = Subject::forActiveSchool()->orderBy('name')->get();
        $days = trans('lessons_admin.days');

        return view('admin.lessons.advanced', compact(
            'grid', 'maxPeriod', 'classes', 'teachers', 'subjects', 'days', 'filters'
        ));
    }
}
