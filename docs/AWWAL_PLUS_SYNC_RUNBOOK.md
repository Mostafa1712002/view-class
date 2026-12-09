# Al-Awwal ↔ Al-Awwal Plus link: runbook (ربط «الأول» مع «الأول بلس»: دليل التشغيل)

Who this is for: the system admin and the people who run the platform. Part 1 uses only the names you see on screen. Part 2 is for developers.

---

# Part 1 — For the operator (للمشغّل)

## What the link is (ما هو الربط)

- **What:** «الأول» (the school platform) and «الأول بلس» (the question platform) share four things: the ready subjects, the skills, the question banks and their questions, and the fixed terms and weeks.
- **Why:** a subject, skill or question added on one side appears on the other, so nobody types it twice.
- **Who:**
  - The system admin of «الأول» manages ready subjects and skills, and watches the sync.
  - Plus users keep adding and editing questions in «الأول بلس».
  - Schools only read and use what arrives; they do not edit platform skills.
- **Flow:**
  - A save in «الأول» is sent to «الأول بلس» right away.
  - Changes made in «الأول بلس» are pulled into «الأول» every 5 minutes, or at once with «مزامنة الآن».
- **Pairs:**
  - Test pair: viewclass.newaves-systems.com ↔ alawol.newaves-systems.com. This pair is live.
  - Main pair: rawaniedu.com ↔ alawal.online. Not linked yet; see the production checklist below.

## Rules the link follows (قواعد الربط)

- **Subjects:** only the ready subjects (platform-wide) are linked. A school's own subjects are never touched. Special-program subjects (قدرات، تحصيلي، نافس، QL، QQ، islamic) stay out.
- **Skills:**
  - Skills belong to the platform, not to a school. Only the system admin adds, edits or deletes them.
  - Everyone else sees them read-only, in «الأول» and in «الأول بلس».
- **Questions:**
  - «الأول بلس» questions live in owner banks, one bank per subject + grade + term.
  - Only approved multiple-choice and true/false questions are sent to «الأول بلس». Other types stay in «الأول», and the screen says so.
- **Deleting:**
  - A delete in «الأول» removes the item from «الأول بلس» only if nothing there uses it. Otherwise it is kept there and the reason is shown.
  - A delete in «الأول بلس» archives the copy in «الأول».
- **Same item edited on both sides between two syncs:** the latest edit wins. The losing edit is kept in the sync log under «التعارضات».
- **Bad data coming from «الأول بلس»** (missing image, missing skill, duplicate question…) is imported as it is and listed, never silently dropped.

## Where to look (أين أتابع)

| Screen | Where | What you see |
|---|---|---|
| **Sync log page** «سجل مزامنة الأول بلس» | side menu of the system admin (a red number on it = open warnings); also a button on the question report page | link health, items waiting for retry, Plus data issues, and every sync run with its counts, errors and conflicts |
| Dashboard warning «تنبيه مزامنة الأول بلس» | top of the system admin's dashboard | appears only when something needs attention, with a link to the sync log page |
| Question report «مزامنة أسئلة الأول بلس» | question banks → owner banks tab | every Plus question, its status and its data issues; you can filter by issue (for example «الصورة مفقودة») |
| Ready subjects «إضافة مواد جاهزة» | subjects | column «الأول بلس» shows if each subject is linked |
| Skills «المهارات» | question bank settings | last sync line and the skills that were kept in «الأول بلس» |

## Sync log page (صفحة سجل المزامنة)

- **«حالة الربط» (link health):** one line per check, with a status of «سليم» (fine), «تنبيه» (look at it) or «خطأ» (fix it). The check runs again every time the page opens.
  - «الاتصال»: can «الأول» reach «الأول بلس»?
  - «الصلاحيات»: does the link account have every permission it needs? Missing ones are listed per list.
  - «جداول استخدام المواد»: lists checked before a subject is deleted in «الأول بلس». A missing one is only «تنبيه»; the test copy lacks three of them.
  - «مسار صور الأسئلة»: can the images folder be read and written?
  - «استيراد الأسئلة»: was the first question import done?
  - «آخر مزامنة ناجحة»: did a sync succeed in the last 30 minutes?
- **«الحالة الحالية» (current state):** subjects, skills and questions that failed to send and are waiting for retry, waiting to be deleted, or kept in «الأول بلس» because they are used there.
- **«مشكلات بيانات الأول بلس» (Plus data issues):**
  - Problems found in «الأول بلس» data.
  - «الصور المفقودة» (missing images) is listed first. On the test pair it is 3,373 questions, because that copy has no image files.
  - Each line opens the question report filtered to that problem.
- **«سجل التشغيل» (run log):** every run of subjects, skills and questions.
  - Each run shows when it ran and what started it: «مجدول» (every 5 minutes), «زر» (someone pressed «مزامنة الآن») or «أمر» (a developer).
  - It also shows the counts from «الأول بلس» and to «الأول بلس», the conflicts, the time taken and the error if any.
  - Open «التفاصيل» on a run to see each conflict: which side won («التعديل المعتمد») and the values that lost («القيم المستبعدة»).
  - Filter by type, status, trigger and dates. Runs older than 30 days are removed automatically.
- **«مزامنة الآن» (sync now):** runs subjects, skills and questions together.
  - If a sync is already running, the button says so and does nothing, so two syncs never overlap.

## When the dashboard shows a warning (ماذا أفعل عند ظهور تنبيه)

Open «سجل مزامنة الأول بلس» from the link in the warning, then:

| Warning | What it means | What to do |
|---|---|---|
| A sync run failed | the last run of subjects, skills or questions stopped with an error | Read the error in the run log, then press «مزامنة الآن». If it fails again with the same error, send the error text to the developer. |
| «الأول بلس» cannot be reached | «الأول» could not open the «الأول بلس» database | Check that alawal is up. Nothing is lost: saves in «الأول» are kept and resent automatically when the link is back. If it lasts more than an hour, call the developer (server or database password issue). |
| Missing permissions | the link account cannot read or write some «الأول بلس» lists | Developer job (Part 2: "Grants"). Until it is fixed, sends or deletes on those lists fail and wait. |
| First question import marker lost | the record saying "the first question import is done" was cleared, so question sync stopped | Developer job (Part 2: "Import marker lost"). The questions themselves are safe. |
| No successful sync for 30 minutes | the 5-minute timer stopped, or every run fails | If the run log shows failed runs, treat it as "a sync run failed". If it shows no runs at all, the server timer is off: developer job (Part 2: "Scheduler"). |

The warning disappears by itself after the next successful run and a clean health check.

Missing images, missing skills and other data issues do **not** raise a dashboard warning. They are facts about «الأول بلس» data, and they are fixed in «الأول بلس», then pulled on the next sync.

## Turning the link on and off (تشغيل الربط وإيقافه)

- The link has one main switch in the server settings of «الأول». A developer changes it; there is no screen for it.
- **Off:**
  - Nothing is sent or pulled.
  - The sync log page, the «الأول بلس» columns and the dashboard warning disappear.
  - The data already copied stays where it is.
- **On:** the 5-minute sync starts by itself.
- Fixed terms and weeks have their own switch. It must be on before the link is turned on.

## First-time setup order (ترتيب التشغيل لأول مرة)

1. Backups of both databases.
2. Turn on fixed terms and weeks.
3. Turn on the link. The first run brings the ready subjects, then the skills.
4. Run the first question import (a developer runs it once; about 10 seconds for 30,000 questions).
5. Open the sync log page and check that every health line is «سليم».
6. Test once in each direction:
   - add a test question in a linked bank and see it in «الأول بلس»;
   - edit a question in «الأول بلس», press «مزامنة الآن» and see the change in «الأول»;
   - then delete the test rows.

## Running again or resuming (إعادة التشغيل والاستكمال)

- «مزامنة الآن» or the 5-minute run is always safe to repeat. Unchanged items are skipped.
- The first question import can be stopped and started again. It continues where it stopped and never creates duplicates.
- Items that failed to send are retried on every run without anyone pressing anything.

## Undo / rollback (التراجع)

1. Turn the link off (developer). From that moment nothing more is written on either side.
2. If data must go back, the developer restores the backups taken before the change. Backups are made before every step that writes data.
3. Turning the link off does not delete anything. Turning it back on resumes from where it was.

## Moving to production: rawaniedu.com ↔ alawal.online (الانتقال للإنتاج)

This waits for a go-ahead. Items marked **(owner)** need the platform owner; the rest is developer work.

1. **(owner)** Go-ahead to link rawaniedu.com with alawal.online.
2. **(owner)** Decision on fixed terms and weeks on rawaniedu.com. The link needs it on. The «الفصل الحالي لكل المدارس» card already lets the system admin switch the term for all schools.
3. **(owner)** Skills on rawaniedu.com become platform-wide when the link is turned on. Existing school skills with the same name, subject and term are merged into one. The developer first counts what would merge and shows it before anything changes.
4. **(owner)** Access to the «الأول بلس» code repository on GitHub. Our account is refused (403), so the read-only skills change cannot be pushed.
5. Copy of the live alawal.online code into git, then the read-only skills change ported onto it. The live code differs from the test copy, so it cannot be copied over as is.
6. Backups of both production databases.
7. A link account on the alawal.online database, with only the permissions listed in Part 2. The health check on the sync log page must show every line as «سليم».
8. Images: point the link at the alawal.online folder that holds the question images, and let «الأول» write new question images there. The server holds two image folders (885 and 6,749 files); confirm which one the question paths use. There is about 16 GB free disk.
9. Check that rawaniedu.com has no ready subjects yet, or that their names match «الأول بلس», so nothing is duplicated.
10. Follow "First-time setup order" above. The server timer for rawaniedu.com is already on.

---

# Part 2 — For developers (للمطوّرين)

## Settings (`.env` of «الأول» only)

| Key | Meaning |
|---|---|
| `AWWAL_PLUS_SYNC` | main switch (`true` / `false`). Off = code inert, and the gated migrations stay Pending. |
| `FIXED_TERMS_WEEKS` | fixed term 1/2 + week 1–19; must be `true` before the link |
| `AWWAL_PLUS_DB_HOST/PORT/DATABASE/USERNAME/PASSWORD` | connection `awwal_plus` (PDO timeout 5 s) |
| `AWWAL_PLUS_PATH` | Plus web root; question images are read from `<path>/<question_image>` and new ones written to `<path>/uploads/questions` |
| `AWWAL_PLUS_SKILL_USAGE_TABLES` | Plus tables checked before deleting a skill there (comma list; every table must be readable) |
| `AWWAL_PLUS_QUESTION_USAGE_TABLES` | same for questions |

After a change: `php artisan config:clear` (as the web user).

Demo values: DB `alawol`, user `viewclass_plus`, path `/var/www/alawol.newaves-systems.com`.
- Skill usage tables: questions, student_training_details, nafis_exam_skill_distribution.
- Question usage tables: answers, degrees, diagnostic_exam_questions, exam_questions, exam_student_questions, nafis_exam_student_questions, parent_level_test_questions, print_exam_questions, student_answers, student_program_questions, tahsili_exam_student_questions, teacher_exam_answers, teacher_exam_questions.

## Grants (Plus DB user, table-level only)

- SELECT, INSERT, UPDATE, DELETE: `subjects`, `classroom_subject`, `skills`, `skill_weeks`, `skill_classroom`, `questions`, `classroom_question`.
- SELECT: `classrooms`, `grades`, every table in the two usage lists above.
- SELECT on the subject usage tables when they exist (18): questions, skills, teacher_section_subject, teachers, exams, teacher_exams, quizzes, diagnostic_exams, print_exams, parent_level_tests, student_trainings, solved_trainings, student_program_progress, student_program_questions, qiyas_exam_subjects, nafis_exam_subjects, tahsili_exam_subjects, islamic_exam_subjects.
  - The subject delete check skips a table it cannot see.
  - Missing ones show as «تنبيه» on the health card.
  - The demo has no qiyas_exam_subjects, islamic_exam_subjects or solved_trainings.
- Production usage lists: all six skill tables (questions, student_training_details, nafis_exam_skill_distribution, qiyas_exam_skill_distribution, qiyas_exam_student_questions, islamic_exam_student_questions) and the 13 question tables, after checking each exists in `alawal_prod`.
- MySQL/MariaDB return error 1142 both for "no grant" and "no table". The health check probes each privilege with `… WHERE 1 = 0` statements inside a rolled-back transaction, so a missing grant and a missing table both show as missing.

## Commands

| Command | Use |
|---|---|
| `php artisan awwal-plus:sync [--trigger=command]` | one full run (subjects → skills → questions) under the lock `awwal-plus-sync`; scheduled every 5 min with `--trigger=schedule` |
| `php artisan awwal-plus:import-questions [--chunk=500]` | first question import; resumable and idempotent; stores the import marker at the end |
| `php artisan awwal-plus:health` | health check; prints each item; exit 1 on error; scheduled every 15 min; refreshes the cached result the dashboard reads |
| `php artisan awwal-plus:mapping-report` | read-only dry run of the mapping (phase 0) |

Run them as the web user (`sudo -u www-data` on viewclass, `sudo -u www /www/server/php/84/bin/php` on rawani), never as root.

## Scheduler

Cron line per app: `* * * * * cd <app> && sudo -u <web user> php artisan schedule:run`. viewclass and rawaniedu.com already have it. `php artisan schedule:list` must show `awwal-plus:sync` and `awwal-plus:health` when the flag is on.

## Import marker lost

The question pull runs only when the cache key `awwal-plus-questions:imported-at` exists (database cache store). `php artisan cache:clear` deletes it, so **do not run `cache:clear` on a linked instance**; use `config:clear` / `view:clear`. If it is lost, run `awwal-plus:import-questions` again: it skips everything already linked (seconds) and writes the marker back.

## Run log storage

- Table `awwal_plus_sync_runs`: one row per stage per run, with trigger, status, pulled/pushed/conflicts, the full counts JSON, up to 50 conflict entries with losing values, and the error.
- Rows older than 30 days are deleted at the end of each run.
- Conflicts are also written to the Laravel log (`Awwal Plus question conflict`, `Awwal Plus skill values before retrying a local edit`).

## Backups before any write

As root on the DB server, `set -e`, both DBs and the `.env`, stop if any dump fails:
`mysqldump --single-transaction <db> | gzip > /root/backups/<db>-<step>-<stamp>.sql.gz`.
Demo backups so far are in `/root/backups/{alawol,viewclass}-pre-plus-*`.

## Rollback

1. `AWWAL_PLUS_SYNC=false` + `config:clear`. This stops the schedule, pages and write-through.
2. Restore the step's backups if data must go back.
3. On the Plus side, restore the copied code files from their backup folder (demo: `/root/backups/alawol-code-pre-skills-ro-*`).

## Production specifics

- rawaniedu.com: `/www/wwwroot/rawaniedu.com`, PHP `/www/server/php/84/bin/php`, user `www`, DB `rawani`, MariaDB 11.4. It does not have the phase 4 and 5 code yet (it is at 5eb561a4); with the flag off the gated migrations stay Pending.
- alawal.online: `/www/wwwroot/alawal.online`, DB `alawal_prod`, same server.
  - The live git tree is dirty (deployed by copy), so snapshot it into a new branch first.
  - The read-only skills patch is commit 8b06b7c on branch `alawol-demo-snapshot-2026-12-09` in `~/www/alawal` (local only; GitHub push gives 403).
  - Question images exist in both `uploads/questions` (6,749 files) and `public/uploads/questions` (885). `AWWAL_PLUS_PATH` must be the root under which the stored `question_image` paths resolve. Check a sample before the import, and make `uploads/questions` there writable by `www`.
- The DB root login on that box needs its password (socket auth is off).
