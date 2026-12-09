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
- The ready page supports editing. For linked subjects, name and grade edits are written to Plus first and saved locally only after Plus accepts them. The five-minute pull then reads the accepted changes. Classroom links follow the skills rule: add every classroom for newly selected grades, remove links for deselected mapped grades, and leave unmapped links intact. An empty grade list leaves the classroom links intact. Each pull still compares the full set because classroom_subject changes do not touch subjects.updated_at.

## UI (flag on only)

Ready page: column «الأول بلس» (مربوطة / فشل الإرسال + error), «مزامنة الآن» button, last run line. Store/delete flash a warning when the Plus side failed or kept the subject.

## Later phases

- Phase 3 skills: see «Phase 3 design» below.
- Phase 4 questions: owner banks per (Plus subject, grade or «غير محدد الصف», term); question link table (bank_question_id ↔ plus question id) since one Plus question → several copies; `updated_at` compare both sides, loser logged.
- Phase 5: see «Phase 5 design» below.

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

## Phase 4 design: question banks (2026-12-09)

Active only when `AWWAL_PLUS_SYNC` is on. The scheduled pull includes questions only after the initial import has finished (marker below). Rawaniedu: no flag, migration Pending.

### Identity

- Synced banks ("keyed banks"): `question_banks.external_platform = 'awwal_plus'`, `external_id = "s{plusSubjectId}-g{grade|x}-t{term}"` (grade 1–12 or `x` = «غير محدد الصف», term 1/2/3). Created by the sync: owner bank (`is_owner_bank`, visibility public, school_id NULL, status active, source `awwal_plus`, category NULL), `subject_id` + pivot row = the linked ready subject, `grade_level`, `term_number`, name «{المادة} - {الصف|غير محدد الصف} - {الفصل}». Only keyed banks sync. Manual owner banks (e.g. live bank 29) and special-program banks stay local.
- Local copies: `bank_questions.external_platform = 'awwal_plus'`, `external_id` = Plus `questions.id`. Unique (external_platform, external_id, question_bank_id). One Plus question → one copy per target bank (grades × terms; `both` → terms 1 and 2; no grade → `x`).
- Link table `awwal_plus_questions`, one row per Plus question: `plus_id` unique, `status` (linked / excluded / kept_in_plus / deleted_here / deleted_in_plus / pending_delete / failed), `reason` text, `issues` json, `plus_updated_at` (raw Plus string), `classroom_crc`, `plus_hash` (row + sorted classroom ids), `baseline` json (the Plus row mapped to local fields at last sync), `synced_at`, timestamps. Excluded rows are the report: passage rows (67 on the demo), regular rows on special-program subjects, rows on missing / unlinked subjects.

### Mapping Plus → «الأول»

| Plus | «الأول» copy |
|---|---|
| question_text (JSON array or JSON string; invalid JSON → raw text + issue) | body_ar (first entry, `<br />` → newline) |
| type multiple_choice / true_false | mcq / true_false |
| options `[{text,is_correct}]` | answer_data `{options:[...], correct:index}`; several correct → first + issue; none → null + issue |
| correct_answer 1/0 (TF) | answer_data `{correct:'true'|'false'}` |
| difficulty easy/medium/hard | 1/2/3 |
| week 1–19 (else NULL + issue) | week_number |
| skill_id | skill_id = local skill with that external_id (missing → NULL + issue) |
| question_image | file copied from `AWWAL_PLUS_PATH/<path>` to public disk `bank-questions/{bank}/plus-{id}-{name}` (one file per copy) when it exists; else issue `image_missing`, attachment NULL |
| — | status approved, source `awwal_plus`, points 1, question_content_type text/mixed |

Other issues flagged (imported as is): week not in the skill's weeks, duplicate fingerprint.

### Initial import and pull (one code path)

- `awwal-plus:import-questions {--chunk=500}`: preflight (every usage table readable, Plus path readable or flagged), takes the sync lock with a long TTL, walks Plus regular questions by id cursor in chunks, bulk-inserts copies, writes the link rows, prints time and peak memory. Resumable and idempotent: rows already linked with the same hash are skipped. At the end it stores the import-done marker.
- Scheduled pull / «مزامنة الآن» (after the marker only): reads `id, updated_at` of all Plus regular questions and a per-question classroom checksum (`BIT_XOR(CRC32(classroom_id))`, count); loads bodies only for new ids, changed `updated_at` or changed checksum; ids gone → copies archived (status archived, `archived_at`, link `deleted_in_plus`). A copy whose target bank changed (grade/term moved) is archived; it is restored if the target comes back.
- Copies deleted / archived here (local tombstone) are never resurrected; `kept_in_plus` / `deleted_here` link rows are skipped by the pull.
- Pull writes are muted for the push hook.

### Push «الأول» → Plus (write-through)

- One after-commit hook on BankQuestion saved / deleted / restored (covers the form, Excel import, review-copy, QB-core actions). Eligible = in a keyed bank, approved, type mcq/true_false, no passage, no answer images. Not eligible but linked → treated as a delete of that copy.
- New: insert Plus row (`exam_type` regular, `fingerprint` md5 like Plus, `question_text` JSON array with unescaped unicode, MCQ `options`, TF `options` NULL + `correct_answer` 1/0, subject = bank subject external_id, term = bank term, week, skill external_id, `is_independent` independent, image copied into `AWWAL_PLUS_PATH/uploads/questions/`) + classroom_question rows for every Plus classroom of the bank grade (none for `x`). Timestamps in UTC.
- Existing: field diff against the link baseline; only changed fields are written, so a plain re-save never nulls a Plus image/skill or rewrites text. Classrooms are never removed; the bank grade's classrooms are added only if the question has none of that grade. After the write the Plus row is re-read, the link baseline/hash updated and sibling copies refreshed in the same request.
- Failure → copy `sync_status = failed` + error, retried by every pull.

### Delete

- Delete (or un-approve / type change) of a copy here: archived here. If other live copies of the same Plus question remain, Plus is not touched. With the last copy: the Plus row is deleted only if no table in `AWWAL_PLUS_QUESTION_USAGE_TABLES` references it (every listed table queried; any error → `pending_delete`, loud); else link `kept_in_plus` with the tables and counts (shown in the report).
- Delete in Plus: copies archived here (above).

### Conflicts

A copy with an unpushed local edit (`failed`) and a Plus row whose hash changed since the baseline: compare local `updated_at` (Asia/Riyadh) and Plus `updated_at` (UTC) as instants; the newer side wins; the losing values are logged (`Log::warning`) and counted in the run summary.

### UI

- Keyed bank question list: column «الأول بلس» (مرتبط / لا يُرسل: نوع غير مدعوم / غير معتمد / فشل الإرسال + خطأ / محفوظ في الأول بلس). Question form in an owner bank: one line saying only approved MCQ/TF are sent, other types stay here; a manual owner bank says it is not linked.
- Keyed banks: subject / grade / term cannot be changed and the bank cannot be deleted.
- Owner review copy: with the flag on, destinations are keyed banks only.
- Report page `admin/question-banks/awwal-plus-sync` (super admin): last run, counts, the link rows by status / reason / issue, «مزامنة الآن».

## Phase 5 design: operations (2026-12-10)

Active only with `AWWAL_PLUS_SYNC`. Migration `2026_12_10_200000_create_awwal_plus_sync_runs` (`shouldRun()` = flag). Runbook: `docs/AWWAL_PLUS_SYNC_RUNBOOK.md`.

- **Run log.** `AwwalPlusSubjectSync::pull($withSkills, $trigger)` is the single entry point (cron `--trigger=schedule`, the four «مزامنة الآن» buttons `button`, CLI `command`). `AwwalPlusSyncLog::run()` wraps each stage (subjects, skills, questions) and writes one `awwal_plus_sync_runs` row: status ok/failed, pulled (Plus → «الأول»), pushed, conflicts, full counts JSON, up to 50 conflict entries, error. A failing stage writes its row and rethrows (later stages do not run). Busy lock → no row. Rows > 30 days are pruned after each run. Recording errors are reported, never break a sync.
- **Conflicts as data.** Question latest-edit-wins: the loser's values. Skills: when a local `failed` edit is retried over Plus values that differ from it, the Plus values. Both still go to the Laravel log too.
- **Health** (`AwwalPlusHealth::check()`, cached forever under `awwal-plus-sync:health`): connection `select 1`; privileges by probes in a rolled-back Plus transaction (`select … where 1 = 0`, `insert into t select * from t where 1 = 0`, `update t set c = c where 1 = 0`, `delete … where 1 = 0`; any error = missing, since 1142 means no grant or no table) on the 7 written tables (S/I/U/D) and classrooms, grades + both usage lists (S); the 18 subject usage tables (warning only); images path readable + `uploads/questions` writable (warning); import marker (error when links exist without it); no ok subjects run in 30 min (error). Command `awwal-plus:health` (exit 1 on error), scheduled every 15 min; the log page runs it live.
- **Alerts** (`AwwalPlusSyncAlerts::current()`): latest run of an entity failed, cached health connection/grants/import errors, stale sync. Reads DB + cache only (a down Plus never slows the dashboard); flag off → no query. Shown as a banner on the super-admin dashboard and a badge on the sidebar item. No email: admin notifications in this app are in-app only.
- **Page** `admin/awwal-plus/sync-log` (super admin, 404 flag off): health, current blocked items per entity (failed / pending_delete / kept_in_plus), Plus data issues (missing images first, linked to the question report filter), run log (entity/status/trigger/date filters, 25 per page, conflict details), «مزامنة الآن».
