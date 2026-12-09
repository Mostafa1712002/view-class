# Design: «الأول» ↔ «الأول بلس» sync

## Shape

```
viewclass app ──(default conn)──> viewclass DB
      │
      └──(conn awwal_plus, own MySQL user)──> alawol DB (demo) / alawal_prod (later)

pull:  schedule everyFiveMinutes (only when AWWAL_PLUS_SYNC) + «مزامنة الآن»  → awwal-plus:sync
push:  write-through in the controller request; failures stay as sync_status on the row
lock:  Cache::lock('awwal-plus-sync') shared by command and button
```

## Config

- `config/awwal_plus.php`: `sync` = env `AWWAL_PLUS_SYNC` (false), `connection` = `awwal_plus`.
- `config/database.php` connection `awwal_plus`: env `AWWAL_PLUS_DB_HOST/PORT/DATABASE/USERNAME/PASSWORD`, `PDO::ATTR_TIMEOUT` 5.
- Live MySQL user `viewclass_plus` @ localhost, table grants on the Plus DB:
  - phase 2: SELECT on subjects, classrooms, grades, classroom_subject, questions, skills, qiyas_exam_subjects, student_program_questions; INSERT, UPDATE, DELETE on subjects and classroom_subject.
  - later phases add skills/skill_weeks/skill_classroom/questions/classroom_question.

## Phase 2 data

Migration `2026_12_09_200000_add_awwal_plus_link_to_subjects` (`shouldRun()` = flag):

| column | type | meaning |
|---|---|---|
| external_platform | varchar(32) NULL | `awwal_plus` when linked |
| external_id | bigint unsigned NULL | Plus `subjects.id` |
| sync_status | varchar(20) NULL | `linked`, `failed`, `pending_delete`, `kept_in_plus` |
| sync_error | text NULL | last error / why kept |
| last_synced_at | timestamp NULL | |

Unique (external_platform, external_id).

Grade mapping: Plus classroom → `grades.school_type_id` + `classrooms.Name_Class` → `AlAwwalLevelMap` → 1–12. A subject's grades = set over its `classroom_subject` rows. `grade_levels` is stored as JSON strings (`["1","7"]`), like the form.

Special rule (shared with the mapping report): type in nafis/tahsili/qiyas/ql/qq (case-insensitive) or starts with `islamic` → special, excluded.

## Phase 2 flows

- **Pull** (`AwwalPlusSubjectSync::pull`):
  1. Plus regular subjects + grades.
  2. Local ready subjects withTrashed, keyed by external_id.
  3. Linked + trashed → skip (no resurrection). Linked → update name/grades if different. Unlinked → adopt a not-linked, not-trashed ready subject with the same normalised name, else create.
  4. Linked, not trashed, external_id not in the Plus regular set → soft delete.
  5. Retry: not-trashed ready subjects with no external_id → push; trashed with `pending_delete` → delete in Plus.
  6. Return counts; store last run summary in cache for the page.
- **Push** (`push(Subject)`): Plus transaction. Adopt the Plus regular subject with the same exact name if it is not linked to another ready subject, else insert. Add missing `classroom_subject` rows for the subject's grades (never remove in push). Save link. Any Throwable → `failed` + message; the local row stays.
- **Delete** (`deleteInPlus(Subject)`): after local soft delete. Usage in Plus (questions, skills, qiyas_exam_subjects, student_program_questions) > 0 → `kept_in_plus` + reason. Else delete classroom_subject rows and the subject. Connection error → `pending_delete`.
- Conflicts: the ready page has no edit, so Plus is the only editor of name/grades after creation. Full compare each run (classroom_subject changes don't touch subjects.updated_at, ~60 rows).

## UI (flag on only)

Ready page: column «الأول بلس» (مربوطة / فشل الإرسال + error), «مزامنة الآن» button, last run line. Store/delete flash a warning when the Plus side failed or kept the subject.

## Later phases

- Phase 3 skills: skills.school_id NULL + pivots skill_weeks/skill_grades; external_id link; Plus read-only patch.
- Phase 4 questions: owner banks per (Plus subject, grade or «غير محدد الصف», term); question link table (bank_question_id ↔ plus question id) since one Plus question → several copies; `updated_at` compare both sides, loser logged.
- Phase 5: `awwal_plus_sync_runs` log table + page, failure alert, runbook in claudedocs.
