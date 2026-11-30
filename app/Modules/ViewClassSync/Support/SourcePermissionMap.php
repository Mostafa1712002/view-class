<?php

namespace App\Modules\ViewClassSync\Support;

use App\Modules\Users\Support\PermissionCatalog;

/**
 * my.viewclass.com role permission ("group_key.permition") => local permission slugs.
 *
 * GROUPS: source group => [local group, action overrides]. Actions not overridden use
 * DEFAULT_ACTIONS (index → view, create, edit, delete). Only `index` opens a list: a source
 * `show`/`view` (one record) never grants our list `.view`. Results are filtered to slugs
 * that exist in PermissionCatalog, so a renamed local action can never invent a permission.
 *
 * Never mapped, whatever the source says (self-escalation / tenant-wide): schools, settings,
 * permissions, admins, job titles, user permissions, login-as, user transfers, the SMS
 * sub-account tree, account exports. Groups whose pages we do not have (rests/canteen,
 * clinics, gates, screens, branches, ready notes, forms, class/grade setup) map to nothing.
 */
final class SourcePermissionMap
{
    private const DEFAULT_ACTIONS = ['index' => ['view'], 'create' => ['create'], 'edit' => ['edit'], 'delete' => ['delete']];

    private const ATTENDANCE_RECORD = ['create', 'record_present', 'record_absent', 'record_late', 'record_excuse', 'edit',
        'add_excuse', 'add_note', 'bulk_present', 'bulk_absent', 'bulk_late'];

    private const TEACHER_RECORD = ['record_present', 'record_absent', 'record_late', 'record_excuse', 'record_period', 'edit'];

    public const GROUPS = [
        'subjects' => ['subjects', []],
        'subjects_units' => ['subjects', ['create' => ['edit'], 'delete' => ['edit']]],
        'subjects_lectures' => ['subjects', ['create' => ['edit'], 'delete' => ['edit']]],
        'subjects_fields' => ['subjects', ['create' => ['edit'], 'delete' => ['edit']]],
        'subjects_standards' => ['standards', []],
        'study_weeks' => ['weeks', []],
        'questions_bank' => ['question_banks', []],
        'questions_banks_questions' => ['question_banks', []],
        'week_plan' => ['weekly-plans', []],
        'lectures' => ['lessons', ['timetable_import' => ['edit'], 'export_courses_students' => ['view'],
            'show_conflicts' => ['view'], 'reassign_lectures' => ['edit'], 'update_assign_lectures' => ['edit'],
            'delete_lecture_time' => ['delete']]],
        'lectures_relations' => ['lessons', []],
        'alternative_teachers' => ['lessons', ['link_teacher' => ['edit']]],
        'periods' => ['schedules', []],
        'lectures_table' => ['schedules', []],
        'exam_table' => ['exams', []],
        'special_library' => ['libraries', []],
        'special_library_permissions' => ['libraries', ['index' => [], 'create' => ['edit'], 'delete' => ['edit']]],
        'public_library' => ['libraries', []],
        'my_files' => ['libraries', []],
        'attendance_reports' => ['attendance', ['index' => ['view', 'view_reports']]],
        'student_report' => ['attendance', ['index' => ['view', 'view_reports']]],
        'absences_reports' => ['attendance', ['index' => ['view', 'view_reports', 'export', 'print']]],
        'subjects_reports' => ['attendance', ['index' => ['view_reports']]],
        'attendance_day_students' => ['attendance', ['update' => self::ATTENDANCE_RECORD]],
        'attendance_period_students' => ['attendance', ['update' => self::ATTENDANCE_RECORD]],
        'attendance_following_students' => ['attendance', ['index' => ['view', 'view_reports'], 'update' => ['notify_parent']]],
        'attendance_day_teachers' => ['teacher_attendance', ['update' => self::TEACHER_RECORD]],
        'attendance_period_teachers' => ['teacher_attendance', ['update' => self::TEACHER_RECORD]],
        'inmail' => ['mailbox', ['send' => ['send'], 'view' => ['view'], 'edit' => ['draft'], 'delete' => ['delete', 'archive']]],
        'sms' => ['sms', ['send' => ['view', 'send'], 'reports' => ['view', 'messages.reports']]],
        'sms_templates' => ['messages', ['index' => ['templates', 'sms.view'], 'create' => ['templates'], 'edit' => ['templates'], 'delete' => ['templates']]],
        'reports_sms_templates' => ['messages', ['index' => ['templates'], 'update' => ['templates']]],
        'extra_services' => ['messages', ['index' => [], 'sms' => ['sms.view', 'sms.send', 'send_excel', 'reports'],
            'whatsapp' => ['whatsapp.view', 'whatsapp.send'], 'charge_request' => ['credit'], 'buy_package' => ['credit'],
            'set_default_sender' => ['sender_name'], 'activated_senders' => ['sender_name'], 'sender_request' => ['sender_name']]],
        'years' => ['academic-years', []],
        'books' => ['books', []],
        'teachers' => ['teachers', []],
        'parents' => ['parents', []],
        'parents_students' => ['parents', ['index' => ['view']]],
        'students' => ['students', []],
        'students_parents' => ['students', ['index' => ['view']]],
        'students_advanced' => ['students', ['index' => ['view', 'view_details']]],
        'behaviors' => ['behavior', []],
        'behaviors_groups' => ['behavior', []],
        'behaviors_actions' => ['behavior', []],
        'dynamic_reports' => ['grades', ['dynamic_reports_set_behaviours' => ['edit'], 'degree_blocking' => ['edit'], 'final_grades' => ['edit']]],
        'dynamic_reports_estimates' => ['grades', ['delete' => ['edit']]],
        'calender' => ['calendar', ['create' => ['create_event'], 'edit' => ['edit_event'], 'delete' => ['delete_event']]],
        'advertisements' => ['announcements', ['create' => ['create', 'publish']]],
        'support_tickets' => ['support', ['edit' => ['edit', 'reply']]],
        'academic_guidance' => ['counseling', ['create' => ['manage'], 'edit' => ['manage'], 'delete' => ['manage']]],
        'register_forms' => ['admissions', ['view' => ['view'], 'edit' => ['edit', 'change_status']]],
        'discussion_rooms' => ['discussion', []],
        'smart_class' => ['virtual_classes', ['edit' => ['start'], 'attendances' => ['view_attendance'], 'delete' => []]],
        'assessments' => ['evaluations', ['assignUsers' => ['edit']]],
        'assessments_objects' => ['evaluations', []],
        'assessments_indices' => ['evaluations', []],
        'assessting' => ['evaluations', ['index' => ['view', 'approve']]],
        'assessments_reports' => ['evaluations', ['index' => ['view', 'export']]],
        'cert_templates' => ['certificates', ['index' => ['view'], 'create' => ['template_create'], 'edit' => ['template_edit'], 'delete' => ['template_delete']]],
        'classes_visits' => ['class_visits', []],
        'clients_complaints' => ['parents_contact', ['update' => ['view', 'manage']]],
        'clients_visits' => ['parents_contact', ['update' => ['view', 'manage']]],
        'clients_connections' => ['parents_contact', ['update' => ['view', 'manage']]],
        'users_reports' => ['reports', ['index' => ['view'], 'teachers_reports' => ['view'], 'students_reports' => ['view'],
            'parents_reports' => ['view'], 'send_sms' => ['sms.send']]],
        'users_students_reports' => ['reports', ['absence_reports' => ['view'], 'behaviours_reports' => ['view'],
            'lates_reports' => ['view'], 'marks_reports' => ['view'], 'points_reports' => ['points.view']]],
    ];

    /**
     * @param  iterable<array{0:string,1:string}>  $granted  [source group_key, source permition] pairs
     * @return list<string> local permission slugs, sorted, unique
     */
    public static function map(iterable $granted): array
    {
        $valid = array_flip(PermissionCatalog::allSlugs());
        $out = [];
        foreach ($granted as [$group, $action]) {
            if (! isset(self::GROUPS[$group])) {
                continue;
            }
            [$local, $overrides] = self::GROUPS[$group];
            foreach ($overrides[trim($action)] ?? self::DEFAULT_ACTIONS[trim($action)] ?? [] as $a) {
                $slug = str_contains($a, '.') ? $a : "{$local}.{$a}";
                if (isset($valid[$slug])) {
                    $out[$slug] = true;
                }
            }
        }
        $out = array_keys($out);
        sort($out);

        return $out;
    }

    /** Source groups with at least one granted action that maps to nothing locally (for the report). */
    public static function unmapped(iterable $granted): array
    {
        $out = [];
        foreach ($granted as [$group, $action]) {
            if (self::map([[$group, $action]]) === []) {
                $out[] = "{$group}.".trim($action);
            }
        }

        return array_values(array_unique($out));
    }
}
