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
Graduated students, staff roles other than the two admin roles, bank↔subject link (bank subjects are company-level and match no school subject), book files/covers (URL only), history (marks, attendance, …).
