<?php

namespace App\Http\Middleware;

use App\Models\Exam;
use App\Models\User;
use App\Modules\Users\Support\StaffAccess;
use App\Support\ActiveSchool;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may manage the {exam} in the route: super-admins any exam, school admins and
 * staff their active school's exams, teachers only their own exams in that school.
 * Attached to the exam controllers themselves, so every action is covered.
 */
class EnsureExamAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $exam = $request->route('exam');
        if ($exam instanceof Exam) {
            abort_unless(self::allows($request->user(), $exam), 403, 'لا يمكن الوصول إلى هذا الاختبار.');

            // A question or attempt in the URL must belong to that same exam.
            foreach (['question', 'studentExam'] as $child) {
                $model = $request->route($child);
                abort_if($model && (int) $model->exam_id !== (int) $exam->id, 404);
            }
        }

        return $next($request);
    }

    public static function allows(User $user, Exam $exam): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }
        $schoolId = ActiveSchool::id();
        if ($schoolId === null || $exam->schoolId() !== (int) $schoolId) {
            return false;
        }

        return self::managesSchool($user) || (int) $exam->teacher_id === (int) $user->id;
    }

    /** School admins and staff («موظف») the gate let in see every exam of their school; teachers only their own. */
    public static function managesSchool(User $user): bool
    {
        return $user->hasAnyRole(['super-admin', 'school-admin']) || StaffAccess::actsAsSchoolAdmin($user);
    }
}
