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

- Phase 3 skills: see «Phase 3 design» below.
- Phase 4 questions: owner banks per (Plus subject, grade or «غير محدد الصف», term); question link table (bank_question_id ↔ plus question id) since one Plus question → several copies; `updated_at` compare both sides, loser logged.
- Phase 5: `awwal_plus_sync_runs` log table + page, failure alert, runbook in claudedocs.

## Phase 3 design: skills (2026-12-09)

Everything below is active only when `AWWAL_PLUS_SYNC` is on. With the flag off the old school-scoped, one-week/one-grade skills run unchanged (rawaniedu).

### Data (migration `2026_12_09_300000_platform_skills_awwal_plus`, `shouldRun()` = flag)

| change | meaning |
|---|---|
| `skills` + external_platform, external_id, sync_status, sync_error, last_synced_at | same link columns as subjects; unique (external_platform, external_id) |
| table `skill_weeks` (skill_id, week_number 1–19) unique pair | many weeks per skill |
| table `skill_grades` (skill_id, grade_level 1–12) unique pair | many grades per skill |
| data step | every skill → `school_id` NULL; pivots filled from week_number / grade_level; skill subject re-pointed to the ready subject (template_subject_id, else same normalised name) when one exists; skills with the same normalised name + subject + term + trashed state are merged into the lowest id (weeks/grades unioned, `bank_questions.skill_id` + `passages.skill_id` re-pointed, the others hard-deleted) |

The scalar `week_number` / `grade_level` columns stay and hold the lowest pivot value, so old readers keep a sane value.

### Rules

- Write (create / edit / delete / import / sync now): super admin only. Everyone else: read-only list, no buttons.
- New skills: `school_id` NULL, subject = a ready subject (required), term 1/2 required (a stored 3 is kept on edit), at least one week and one grade (grades limited to the subject's grades).
- Schools see every platform skill. Question/bank skill lookups match the bank subject id, its `template_subject_id`, and a ready subject with the same normalised name.
- Multi-week readers (bank question skill select, question Excel import) get one item per week; a skill with no weeks shows for every week, as before.

### Sync (`AwwalPlusSkillSync`, run by `awwal-plus:sync` after subjects, under the same lock)

- Plus tables: `skills` (name, subject_id, term enum first/second/third), `skill_weeks` (week), `skill_classroom` (classroom → grade via `AlAwwalLevelMap`).
- Pull: Plus skills on regular subjects (special-program subjects skipped). Full compare each run (Plus does not bump `updated_at` on pivot changes; the two apps also use different time zones, so `updated_at` is never compared across DBs). Linked + trashed here → skipped (no resurrection). Linked → update name/subject/term/weeks/grades if different, unless the local row has an unpushed edit (`failed`): then the local row wins, is pushed, and the Plus values it overwrote are logged. Unlinked → created (no adopt by name; names repeat). Linked and gone from Plus → archived (soft delete).
- Data issues (imported as is, counted in the run summary shown on the skills page): Plus skills whose subject no longer exists (imported with no subject), week/classroom rows of missing skills (ignored), questions on missing skills, weeks outside 1–19 (ignored).
- Push on save (write-through): needs a linked ready subject and a term. Insert or update the Plus row, then diff `skill_weeks` and `skill_classroom`: add rows for newly added weeks/grades, remove rows only for weeks/grades removed here; classrooms whose grade does not map are never touched. Plus timestamps are written in UTC. Failure → `failed` + message, the local row stays, retried every run.
- Delete here: local soft delete (archive). Plus row deleted only when no listed usage table references it; else `kept_in_plus` + reason. Usage tables come from `AWWAL_PLUS_SKILL_USAGE_TABLES` (per environment). Every listed table is queried directly; any error (missing grant or table) refuses the delete and keeps `pending_delete` with the error, so a missing grant is loud, never a silent skip.
- Volume: ~3.9k skills, ~6k week rows, ~35k classroom rows on the demo. Loaded in a few queries, written in chunks.

### Plus side (alawal code, demo copy only)

Skills of regular subjects are read-only in Plus: the skills page shows them without add/edit/delete, and `store` / `update` / `destroy` / `skills.import` refuse them server-side. Special-program skills (QL/QQ/nafis/islamic…) stay editable there because they are not linked. Question imports in Plus can still create a skill by name; the next pull brings it over.
