# Requirements: نقل بيانات آفاق من my.viewclass.com إلى rawaniedu.com

## Overview
User 2026-11-30: copy all of the client's data from the reference platform my.viewclass.com
(account `tamer`, role «مساعد مدير نظام», company «شركة آفاق التعليمية») into rawaniedu.com,
next to the al_awwal question banks already there. Data belongs to the client (user confirmed).

## Inventory (read-only, 2026-11-30)
Source my.viewclass.com — LIVE and in daily use (students active today):
- 25 schools · 124 grades · 212 classes · 4,071 students (first 25-row page of the schools table; full table: 32 schools, 30 in the picker, students_count total 5,046 for the 30)
- Every list is scoped by the header's selected school + term (current term: الفصل الأول 2026-08-23 → 2027-01-07)
- Lists use DataTables, «تصدير إلى» = Copy / Excel / CSV / PDF / Print of the VISIBLE columns only
  (students: name, national id, grade, class, gender, last activity — no username/phone/parent link)
- Teachers list, parents list, question bank, courses, books, library, attendance, grades, clinics, behaviour all per school
- Never click on source: «تسجيل دخول كمستخدم», «حذف المحدد», SMS/Zoom buttons. Switching header school changes the user's live session.

Target rawaniedu.com (DB `rawani`) — nearly empty:
- schools 2 (test + «مشتركو باقات رواني»), sections 3, classes 3, subjects 1, users 15
- question_banks 9 (al_awwal) / bank_questions 7,799
- no `companies` table · disk 21G free

## User stories (EARS)
- WHEN a source school is imported THE SYSTEM SHALL create it with its grades, classes, subjects and current term.
- WHEN staff/students/parents are imported THE SYSTEM SHALL keep the national_id password convention and never overwrite an existing user's password.
- WHEN the import is re-run THE SYSTEM SHALL not duplicate rows (source id / national id as key).
- THE SYSTEM SHALL import data to rawaniedu only and send no notifications during import.

## NFR
- Export files contain minors' national ids → kept outside the repo, never on Trello, deleted after import.
- Backup the rawani DB before every import batch; pilot one small school first.
- Check: imported students per school = source `students_count` (non-graduated students; 5,046 rows = 5,045 unique for the 30 schools).

## Decisions (user 2026-11-30)
- Pull from the source UI/API ourselves (we are the client) — no vendor export request.
- Build a re-runnable SYNC script (source data keeps changing) → idempotent upserts keyed by source id.
- Scope default = current state (schools, grades, classes, subjects, staff, students, parents, question banks, books); no history.

## Source API (discovered 2026-11-30, read-only)
- Session-scoped: POST `setFirst` {role,school_groups,schools,seasons} switches school/term; POST `getMainSelect` lists them (schools 30 options, seasons 2).
- DataTables JSON (GET, `start`/`length` paging, `recordsTotal`):
  `/api/table/schools.all`, `/api/table/student.getAll` (full student incl. father/mother id/username/mobile, class_id, grade_id),
  `/api/table/users.teacher_datatable`, `/api/table/users.parent_datatable`, `/api/table/users.users_list` (admins),
  `/api/table/materials.schoolsMaterials` (subjects), `/api/table/QuestionBank.index`, `/api/table/books.index`.
  Grades/classes + questions-inside-bank endpoints: still to find (module JS on cdn1.viewclass.com is public).
- Login page has reCAPTCHA ON → the script can NOT log in with username/password (and we never bypass captcha).
  Auth = session cookies the user exports from his own logged-in browser (log in with «تذكرني» so the remember cookie lasts).
- The script shares the user's session: switching school via setFirst also switches it in his open browser tab.

## Open (waiting on user)
- Cookie export for my.viewclass.com → ~/.config/cookie-store/my.viewclass.com.json
