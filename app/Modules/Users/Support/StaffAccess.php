<?php

namespace App\Modules\Users\Support;

use App\Models\User;
use Illuminate\Support\Facades\Route;

/**
 * Access for the «موظف» (staff) role: users whose only privileged role is
 * `staff` reach a school-admin page ONLY when their job title explicitly holds
 * the permission that page needs. Unmapped routes are denied (fail-closed).
 *
 * MODULES: permission group => [index route, route-name prefixes]. Read by
 * CheckRole (entry gate) and the sidebar (staff menu), so both always agree.
 * Deliberately absent (self-escalation / tenant-wide): users.admins, roles,
 * job titles, settings, impersonation, maintenance, activity logs, exports,
 * SMS provider setup (admin.sms-services, super-admin only).
 */
final class StaffAccess
{
    public const ROLE = 'staff';

    /** Job titles that stay school-admins (قائد/مدير مدرسة, وكيل); every other seeded staff title → staff. */
    public const STAFF_TITLE_SLUGS = [
        'system_assistant', 'supervisor', 'activity_lead', 'canteen', 'counselor',
        'admin_assistant', 'admissions_officer', 'coordinator', 'floor_supervisor',
    ];

    public const MODULES = [
        'students'           => ['admin.users.students.index', ['admin.users.students.']],
        'parents'            => ['admin.users.parents.index', ['admin.users.parents.']],
        'teachers'           => ['admin.users.teachers.index', ['admin.users.teachers.', 'admin.users.team.index']],
        'attendance'         => ['admin.attendance.index', ['admin.attendance.', 'admin.student-attendance.']],
        'teacher_attendance' => ['admin.teacher-attendance.daily', ['admin.teacher-attendance.']],
        'behavior'           => ['admin.behavior.records.index', ['admin.behavior.']],
        'certificates'       => ['admin.certificates.index', ['admin.certificates.', 'admin.certificate-templates.']],
        'educational_sites'  => ['admin.educational-sites.index', ['admin.educational-sites.']],
        'assignments'        => ['admin.assignments.index', ['admin.assignments.']],
        'grades'             => ['admin.grades.index', ['admin.grades.']],
        'policies'           => ['admin.policies.index', ['admin.policies.']],
        'class_visits'       => ['admin.class-visits.index', ['admin.class-visits.']],
        'qr'                 => ['admin.qr.cards.index', ['admin.qr.']],
        'question_banks'     => ['admin.question-banks.index', ['admin.question-banks.']],
        'reports'            => ['admin.reports.index', ['admin.reports.', 'admin.reports-center.']],
        'subjects'           => ['admin.subjects.index', ['admin.subjects.']],
        'support'            => ['admin.support.index', ['admin.support.']],
        'surveys'            => ['admin.surveys.index', ['admin.surveys.']],
        'whatsapp'           => ['admin.whatsapp.index', ['admin.whatsapp.']],
        'noor'               => ['admin.noor.form', ['admin.noor.']],
        'parents_contact'    => ['admin.parents-contact.index', ['admin.parents-contact.']],
        'evaluations'        => ['admin.evaluations.index', ['admin.evaluations.']],
        'admissions'         => ['admissions.index', ['admissions.']],
        'academic-years'     => ['manage.academic-years.index', ['manage.academic-years.']],
        'appointments'       => ['manage.appointments.index', ['manage.appointments.', 'manage.appointment-schedules.']],
        'books'              => ['manage.books.index', ['manage.books.']],
        'calendar'           => ['manage.school-calendar.index', ['manage.school-calendar.']],
        'discussion'         => ['manage.discussion-rooms.index', ['manage.discussion-rooms.']],
        'virtual_classes'    => ['manage.virtual-classes.index', ['manage.virtual-classes.']],
        'special_education'  => ['manage.special-education.index', ['manage.special-education.']],
        'special_programs'   => ['manage.special-programs.index', ['manage.special-programs.']],
        'weekly-plans'       => ['manage.weekly-plans.index', ['manage.weekly-plans.']],
        'exams'              => ['admin.exams.index', ['admin.exams.', 'admin.exam-schedule.', 'admin.qb.exams.']],
        'lessons'            => ['admin.lessons.index', ['admin.lessons.', 'admin.class-periods.']],
        'schedules'          => ['manage.schedules.index', ['manage.schedules.', 'admin.school-schedule.']],
        'libraries'          => ['admin.libraries.public.index', ['admin.libraries.']],
        'sms'                => ['admin.sms.send', ['admin.sms.']],
    ];

    /** Groups whose every route carries its own finer `permission:` / canDo check: the gate only needs `.view`. */
    private const VIEW_GATED = ['sms'];

    /** Menu entries whose index page needs more than `{group}.view`. */
    private const MENU_PERMISSION = ['sms' => 'sms.send'];

    /** Roles that bypass this gate (they keep their normal access). */
    private const PRIVILEGED = ['super-admin', 'school-admin', 'teacher', 'student', 'parent'];

    public static function isStaffOnly(User $user): bool
    {
        $slugs = $user->roles->pluck('slug'); // loaded once per request, canDo() calls this a lot

        return $slugs->contains(self::ROLE) && $slugs->intersect(self::PRIVILEGED)->isEmpty();
    }

    /**
     * A staff-only user inside a page the gate already let them into: controllers that
     * branch on "school admin vs own teacher data" treat them as the school's admin,
     * scoped to users.school_id (never null → never all schools).
     */
    public static function actsAsSchoolAdmin(User $user): bool
    {
        return $user->school_id !== null && self::isStaffOnly($user);
    }

    /** Strict: only what the job title explicitly holds — no default-allow, no role grants. */
    public static function granted(User $user, string $permission): bool
    {
        return (bool) $user->jobTitle?->hasPermission($permission);
    }

    /** Permission a route needs, or null when the route is not open to staff. */
    public static function permissionFor(?string $routeName, string $method): ?string
    {
        if (! $routeName) {
            return null;
        }
        $module = null;
        $best = 0;
        foreach (self::MODULES as $group => [, $prefixes]) {
            foreach ($prefixes as $p) {
                if (str_starts_with($routeName, $p) && strlen($p) > $best) {
                    [$module, $best] = [$group, strlen($p)];
                }
            }
        }
        if ($module === null) {
            return null;
        }
        if (in_array($module, self::VIEW_GATED, true)) {
            return "{$module}.view";
        }
        $action = substr($routeName, strrpos($routeName, '.') + 1);
        $read = in_array(strtoupper($method), ['GET', 'HEAD'], true);

        return $module.'.'.match (true) {
            in_array($action, ['create', 'store'], true) => 'create',
            in_array($action, ['edit', 'update'], true) => 'edit',
            $action === 'destroy' || strtoupper($method) === 'DELETE' => 'delete',
            $read => 'view',
            default => 'edit', // ponytail: other writes need .edit; map finer actions here if a title needs them
        };
    }

    public static function allows(User $user, ?string $routeName, string $method): bool
    {
        $perm = self::permissionFor($routeName, $method);

        return $perm !== null && self::isStaffOnly($user) && $user->school_id !== null && self::granted($user, $perm);
    }

    /** Sidebar items for a staff-only user: [label, url, active-patterns]. */
    public static function menu(User $user): array
    {
        $items = [];
        foreach (self::MODULES as $group => [$index, $prefixes]) {
            if (Route::has($index) && self::granted($user, self::MENU_PERMISSION[$group] ?? "{$group}.view")) {
                $items[] = $group === 'teachers'
                    ? [__('shell.nav_team'), route('admin.users.team.index', ['tab' => 'teachers']), ['admin.users.teachers.*', 'admin.users.team.*']]
                    : [PermissionCatalog::MODULES[$group]['label'] ?? $group, route($index), [$prefixes[0].'*']];
            }
        }

        return $items;
    }
}
