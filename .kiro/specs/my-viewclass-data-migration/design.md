# Design: my.viewclass.com → ViewClass sync (`vc:sync-viewclass`)

## Flow
```
scripts/viewclass-sync/pull.py + pull_questions.py   (browser cookies, read-only)
        └─► ~/vc-snapshot/<date>/  (chmod 700, never in the repo)
php artisan vc:sync-viewclass <dir> [--school=*] [--bank=*] [--dry-run]
        └─► SnapshotReader (pure PHP: load, filter, dedupe)  ─► SyncStructure ─► SyncPeople ─► SyncQuestionBanks
                                                              (all writes through ViewClassSyncRepository)
```
Module: `app/Modules/ViewClassSync/` (Support, Actions, Repositories, DTOs). Command: `app/Console/Commands/SyncViewClassCommand.php`.

## Keys / idempotency
- New table `source_links (platform, entity, external_id, local_id, owned)` unique on (platform, entity, external_id).
  `platform = 'viewclass'`; entities: `company, school, grade, class, subject, user, book`.
  No FK to `users.id` (its type differs between installs).
- Question banks / questions use their existing columns `external_platform='viewclass'` + `external_id` (same as the al_awwal banks).
- `owned = 1` when the sync created the row. Only owned rows get their fields updated on re-run.
  A pre-existing user matched by national id / username is only *linked* (roles, pivots); its school, profile and password are never touched.
- Updates use `fill()` + `isDirty()` → only changed fields are written; a re-run reports 0 creates / 0 updates.
- `--dry-run` runs everything inside one DB transaction that is rolled back; no password hashing, no image download.
- Model events are muted for the run (`Model::withoutEvents`). There are no observers/listeners on users, class_student or parent_student today; pivots are written with the query builder.

## Mapping
| Source | Target |
|---|---|
| schools_groups 116 «شركة آفاق التعليمية» | `educational_companies` |
| schools.all (30 in selector) | `schools` (code `VC-<id>`, gender male/female/both → boys/girls/mixed, level 1/2/3 → stage, 99 → track international) |
| current season (selector) | per school: `academic_years` (current, reused if the school already has one; the source has no dates → Aug 1 → Jun 30 of the season's years) + current `academic_terms` (season title without the years) |
| grade name (students + subjects) | `sections` keyed by source school + grade name. Standard name → `grade_number` 1–12 (StandardGrades). «… دولي» N → grade_number N, name kept. KG1/2/3 → grade_number NULL |
| class_id (students, subjects.teacherLecture) | `classes` (grade_level = ordinal; KG1 −2, KG2 −1, KG3 0 so the three KG grades stay distinct and ordered) |
| subjects (per grade rows) | `subjects` 1:1, `grade_levels=["<grade_level>"]`, `source='viewclass'` |
| subjects.teacherLecture | `subject_teacher` (section + year) and `class_teacher` |
| teachers | users + role `teacher`, school = lowest source school id, `teacher_assignments` for every school |
| staff users | role `مدير نظام مدرسة`(16) / `قائد مدرسة`(4) → `school-admin` + `admin_school` per `roles[].school_id`; every other role skipped and counted. Never super-admin |
| students where `graduated === null` | users + role `student`, `student_profiles`, section/class + `class_student` |
| parents.json + students.father_id/mother_id | users + role `parent`, `parent_student` (father/mother/parent) |
| question_banks + questions | `question_banks` (public, `source='import'`, shared via `question_bank_schools` with the schools that list it) + `bank_questions` + `question_answers` (MapAnswerData) |
| books (school 417) | `books` metadata, `source='external_url'` pointing at the source file |

### Student rule (the «4,071» figure)
4,071 / 124 grades / 212 classes = the first 25-row page of the source schools table, not a flag rule.
The rule that reproduces the source per-school `students_count` in all 30 schools is **`graduated === null`**
(5,046 rows, 5,045 unique). Adding `is_licensed = 1` gives `licensed_students_count` (5,043) — not used as a filter.
A student active in two schools is enrolled in both classes; `users.school_id` = lowest source school id.
Non-graduated students with no grade/class (schools 437/439/440 have no classes in the source) are imported to the school without a class.

### Users
- Match order: source link → national id (global, withTrashed) → username (only when national ids agree). A username owned by someone else → new user with a suffixed username, reported.
- New users: password = national id, else random 10 chars; `plain_password_for_card = encrypt(plain)` (same convention as StudentImport / the user controllers); bcrypt cost 10.
- Email = source email when valid and free, else `<username>@viewclass.local`.
- Parents missing from parents.json are built from the child's row (father name = child's father + grandfather + family name).

### Questions
All 2,381 are MCQ (4 options, one correct). The app renders `body_ar` escaped and shows images from `attachment_path`, so:
image-only HTML → `is_full_image_question=1`, `question_content_type='image'`, image downloaded to the public disk
`bank-questions/viewclass/…` (`data:` images decoded to files); text HTML → plain text. `question_code = VC-<id>`.
Existing files are not downloaded again; failures are counted and retried on the next run.

## Failures and privacy
A person that fails is rolled back alone (own transaction) and reported as `entity source#id: ExceptionClass SQLSTATE at file:line` —
exception messages are never printed (Laravel's QueryException embeds the bindings = names / national ids).
Free-text person fields are cut to 255 chars (one source English name is 511 chars).

## Tests
`tests/Feature/ViewClassSync/SyncViewClassCommandTest.php`, synthetic fixture written to a temp dir.
The migrations don't run on sqlite, so run against a scratch MySQL DB (RefreshDatabase wipes it):
`DB_CONNECTION=mysql DB_DATABASE=<scratch> php artisan test --filter=SyncViewClassCommandTest`.

## Not imported
Bank↔subject link (bank subjects are company-level and match no school subject), book files/covers (URL only).
Phase 1 skipped graduates, other staff roles and history; phase 2 below imports them.

## Phase 2 — full crawl (`snap-2026-11-30-full`, user: «عاوز كل حاجة تتنقل، حتى المتخرجين»)
Layout: `<school>/table__<endpoint>.json` (DataTables rows) + `data__<endpoint>.json` (`[ok, payload]`), no `schools.json`,
no `questions/`. `SnapshotReader` detects it and maps the old names (`students.json` → `table__student.getAll#graduated.json`, …);
the old layout keeps working. Banks are not read from this layout (bank list only, no questions).
Tests: `SyncViewClassFullLayoutTest` (same scratch-DB rule).

| Source | Target | Key |
|---|---|---|
| student.getAll#graduated rows with `graduated` set | user + role student, `graduated_at` = source graduation date, `is_active=0`, `status=inactive`, no class (the app's graduate = Promotion's `graduated_at`; inactive keeps them out of active counts). Graduated in one school but active in another → stays an active student | source_links `user` |
| users.users_list#all roles | role ids 4,16 (مدير/قائد) and 14 (وكيل) → `school-admin` + `admin_school`; every staff role (3,4,5,6,7,9,13,14,16,19,23,25) → `users.job_title_id`; the others get NO role (admin routes are role-gated, so they only reach the school dashboard) (most senior by `roles.full_list` power) + one `teacher_assignments` row per school/title (the app's staff model, AdminController). 6 الموجه الطلابي → `counselor`. 13/23/25/7 have no seeded title → created global by slug (`admin_assistant`, `admissions_officer`, `coordinator`, `floor_supervisor`). 8 معلم → teacher; 11 ولي أمر → ignored (parents list). Never super-admin | source_links `user`; job_titles slug |
| schools.getClasses (empty classes too) | sections + classes (capacity, is_active) | `grade` / `class` |
| years.getList | past `academic_years` (non-current, Aug 1–Jun 30) + `academic_terms`; the source current year/term is linked to the local current ones (never moved) | `year` / `term` |
| Lectures.index | `class_periods` | unique (school, teacher, class, subject) |
| attendees.period.report | `attendances` (period rows) | unique (student, class, date, period) |
| attendees.day.report | `attendances` period NULL (= the app's daily attendance) | deduped in code (NULL escapes the unique key) |
| smart_class.index | `virtual_classes` (target: students of the parsed classes; past → ended) | `virtual_class` |
| Advertisement.index | `announcements` per school (published only if active and not ended; every notify flag off) | `announcement` = `<school>:<id>` |

Attendance:
- `attendance_type` has no labels in the source. Inferred: 2 present, 1 absent, 3 late (the period report is a full roll call,
  ~99% of enrolled per session; many students have only type-2 rows; only type 1 is ever excused). `excused=1` → `excused`.
  Constant `SyncHistoryAction::ATTENDANCE_STATUS` — **to confirm with the client**.
- `period_id` = a class timetable slot reused across dates. Its number = the ordinal in its name when free in that class,
  else 21, 22, … (105k rows have no slot name). Kept in source_links `period` so later snapshots reuse it.
- teacher = row author, else the Lectures teacher of subject+class; year = the school year containing the date.
- `notified_parent = 1` so `attendance:send-daily-absence-messages` never picks history up. 1,000-row batch inserts.

Archived only (no target module, or not meaningful here): clinics.medicalReports (clinic tables were dropped 2026-06-15; health
data is not moved into free-text notes), Coaching (training programs, no per-student shape for counseling_cases), Support (tickets
to the old vendor), CustomerRM (same parents + call counters), adminreport.getReports (generated letters), templates (2 certificate
backgrounds on the old CDN), rests (2), special_libraries (1). Empty in the source: behavior, assessments, preparations (weekly
plans), registerforms, canteen, the other clinic lists.
