# Tasks: awwal-plus-sync (phases 2–5)

Phases 0–1: done (45266806), see study §8.

## Phase 2: ready subjects ↔ Plus subjects
- [x] 2.1 Config flag `AWWAL_PLUS_SYNC` + connection `awwal_plus` (5 s timeout)
- [x] 2.2 Migration: link columns on subjects, `shouldRun()` = flag
- [x] 2.3 Shared Plus subject rules (special type, normalised name) used by the mapping report too
- [x] 2.4 Sync service: pull, push, delete, retry, cache lock
- [x] 2.5 Command `awwal-plus:sync` + schedule every 5 minutes when the flag is on
- [x] 2.6 Ready page: status column, «مزامنة الآن», warnings on store/delete
- [x] 2.7 Tests (sqlite, second in-memory Plus connection)
- [x] 2.8 Local browser test both directions
- [x] 2.9 Backups (alawol + viewclass), MySQL user, `.env`, deploy viewclass only
- [x] 2.10 Live test both directions, remove test subjects
- [x] 2.11 Card comment, study + memory update

## Phase 3: skills
- [x] 3.1 Migration: link columns, skill_weeks + skill_grades, global + merge + re-point the 15 test skills
- [x] 3.2 Skills form/index/import: super-admin write only, ready subject, multi-week/multi-grade, read-only for others
- [x] 3.3 Skill lookups in banks/questions/imports: template + same-name subject match, one item per week
- [x] 3.4 Sync service: pull, push, delete with loud usage check, data-issue counts; command + «مزامنة الآن»
- [x] 3.5 Tests (sqlite, second in-memory Plus connection); flag-off tests unchanged
- [x] 3.6 Plus: snapshot demo code into git, read-only patch for regular-subject skills
- [x] 3.7 Local browser test both directions
- [x] 3.8 Backups, grants, `.env`, deploy viewclass + Plus demo
- [x] 3.9 Live test both directions + Plus screen, remove test skills
- [x] 3.10 Card comment, study + memory update

## Phase 4: banks and questions
- [x] 4.1 Migration: keyed owner banks, copy link columns + unique index, `awwal_plus_questions` link table
- [x] 4.2 Initial import (chunked, resumable, idempotent by Plus id) into owner banks by subject + grade + term; images copied when the file exists, flagged when missing
- [x] 4.3 Incremental pull (checksums, ~0.6 s) inside the existing 5-min sync and «مزامنة الآن»
- [x] 4.4 Write-through on save for approved MCQ/TF in keyed banks; other types stay local with a label
- [x] 4.5 Delete rule (9) with loud usage check, conflict rule + log (10), data-issue report page (12)
- [x] 4.6 UI: Plus status column, form note, warnings, keyed banks locked, owner review copies into keyed banks only, picker shows keyed banks
- [x] 4.7 Tests (sqlite); local browser test both directions on a prod snapshot
- [x] 4.8 Backups, grants, `.env`, deploy viewclass; live import
- [x] 4.9 Live test both directions, remove test rows
- [x] 4.10 Card comment, study + memory update

## Phase 5: operations
- [x] 5.1 Run log table `awwal_plus_sync_runs` (one row per entity per run: trigger, status, pulled/pushed/conflicts, counts, losing values, error); 30-day prune
- [x] 5.2 Conflicts stored as data (question latest-edit-wins loser; skill Plus values overwritten by a local retry)
- [x] 5.3 Health check (connection, privilege probes, subject usage tables, images path, import marker, last ok run) + `awwal-plus:health` every 15 min
- [x] 5.4 Page «سجل مزامنة الأول بلس» (health, current state, Plus data issues, run log with filters + pagination, «مزامنة الآن» for all entities under the existing lock); sidebar item with alert badge
- [x] 5.5 Dashboard banner for the super admin (reads DB + cache only); no email (admins have no mail channel, only in-app)
- [x] 5.6 Runbook `docs/AWWAL_PLUS_SYNC_RUNBOOK.md` (operator part + developer part + production checklist)
- [x] 5.7 `phpunit.xml` forces `FIXED_TERMS_WEEKS=false` (ExamBankPickerTest = flag-off tests that read a dev `.env`)
- [x] 5.8 Local browser drills: Plus down, failed push retried, conflict, missing grant, recovery
- [x] 5.9 Backups, deploy viewclass, live checks
- [x] 5.10 Card comment, study + memory update

| Phase | Status |
|---|---|
| 2 | Done (f6bb926a, d1a0e5fc, 94256447; live viewclass ↔ alawol) |
| 3 | Done (e98720a1, 300da18a; live viewclass ↔ alawol; Plus patch on demo only) |
| 4 | Done (49eb5cd4, a27e739c, 37eb0379, 1b2ffd69; live viewclass ↔ alawol) |
| 5 | Done (live viewclass ↔ alawol) |
| Production | Done 2026-12-09 (rawaniedu.com ↔ alawal.online; see notes below) |

## Phase 2 notes (2026-12-09)
- Live viewclass `.env`: `AWWAL_PLUS_SYNC=true` + `AWWAL_PLUS_DB_*` → DB `alawol`, user `viewclass_plus` (table grants only; password generated on the box, only in `.env`). Rawaniedu: no flag, migration Pending.
- First pull created the 43 regular Plus subjects as ready subjects (kept). Test subjects removed on both sides.
- Demo Plus has no `qiyas_exam_subjects`; the delete check skips missing usage tables (d1a0e5fc).
- Backups: `/root/backups/{alawol,viewclass}-pre-plus-subjects-20261209_082712.sql.gz`, `.env` copy `viewclass-env-pre-plus-subjects-20261209_082712`.
- Production pair later needs: grants on `alawal_prod` (incl. `qiyas_exam_subjects`), the same env on rawani, and a current check that no ready subjects exist there yet.
- Delete guard (94256447) checks every Plus table with `subject_id` (no FKs in Plus): teacher_section_subject alone held 1,556 rows for regular subjects with no questions/skills. `viewclass_plus` has SELECT on each existing one; a table it cannot see is skipped, so grant every new usage table on production.
- Verified on live: cron tick 11:30 ran the sync, rename + new grade in Plus updated the ready subject, page shows the status column (43 linked).

## Phase 3 notes (2026-12-09)
- Live viewclass `.env`: `AWWAL_PLUS_SKILL_USAGE_TABLES=questions,student_training_details,nafis_exam_skill_distribution` (the demo has no qiyas/islamic skill tables). `viewclass_plus` got SELECT/INSERT/UPDATE/DELETE on skills, skill_weeks, skill_classroom and SELECT on student_training_details, nafis_exam_skill_distribution.
- Checked as `viewclass_plus`: a missing table and an ungranted table both give error 1142, so the app cannot tell them apart. That is why the usage list is explicit per environment and every listed table must be readable.
- Migration: the 15 test skills (all already deleted by Farouk) became 9 global skills; duplicates merged; subjects re-pointed to the ready «الرياضيات»/«اللغة العربية» by name; questions 31–35 still point to skills 8, 9, 13.
- First pull: 3,884 skills in 4.7 s. Data issues on the demo: 3 skills on missing subjects, 52 week rows and 40 classroom rows on missing skills, 231 questions on missing skills.
- Plus read-only patch: branch `alawol-demo-snapshot-2026-12-09` in `~/www/alawal` (snapshot 21d202c + patch 8b06b7c). Push to GitHub MostafaElshafey97/Exams is refused (403 for Mostafa1712002), so the branch is local only. Copied the 7 files to the demo; originals in `/root/backups/alawol-code-pre-skills-ro-20261209_092342/`. alawal.online is untouched.
- Scope note: only skills of regular subjects are read-only in Plus. Special-program skills (QL/QQ/nafis/islamic) stay editable there because they are not linked.
- Backups: `/root/backups/{alawol,viewclass}-pre-plus-skills-20261209_092304.sql.gz`, `.env` copy `viewclass-env-pre-plus-skills-20261209_092304`.
- Live verified with server-side render checks: the test skill was saved in «الأول» and appeared in Plus with weeks 3,4 and 12 classroom rows. A Plus rename plus a new week was pulled. A school admin sees a read-only list (create gets 403). The Plus page shows the notice, regular skills have no edit link, and edit redirects. Deleting the skill removed its Plus rows. Test rows were removed; Plus is back to 4,736 / 5,985 / 35,108.
- Production pair later needs: the Plus patch on alawal.online (its code differs from the demo), the usage list with all six tables, and grants on `alawal_prod`.

## Phase 4 notes (2026-12-09)
- Local run on a prod snapshot (alawal_local, 27,473 regular questions): 25,276 imported into 147 banks (25,399 copies), 2,197 excluded (special program 2,127, passage 67, missing subject 3). 15 s, 81 MB RSS. Re-run skips everything. Incremental pull 0.5–0.7 s with no changes.
- Data issues on the snapshot: duplicate fingerprint 3,117, week outside skill weeks 1,201, missing skill 567, missing image 23, no correct answer 4, invalid text 1. Imported as they are and listed on the report page.
- Browser test (local): a question added in bank «لغتي - الثاني الابتدائي - الفصل الدراسي الأول» appeared in Plus with week, term and 6 classrooms; a Plus edit came back with «مزامنة الآن»; a local edit changed only the text in Plus; delete of an unused question removed it from Plus; a new Plus question landed in the grade 2 / term 2 bank; the exam picker listed the keyed banks and added 5 questions; an owner-review copy into a keyed bank created the Plus row.
- `Eloquent\Collection::except()` filters by model key, not array key. Copies keyed by bank id need `toBase()->except()` (regression test added).
- No Plus code change was needed for phase 4.
- Live (demo pair): backups `/root/backups/{alawol,viewclass}-pre-plus-questions-20261209_103227.sql.gz` + `.env` copy. `viewclass_plus` got SELECT/INSERT/UPDATE/DELETE on questions and classroom_question, SELECT on the 13 usage tables. `.env`: `AWWAL_PLUS_PATH=/var/www/alawol.newaves-systems.com`, `AWWAL_PLUS_QUESTION_USAGE_TABLES=<13 tables>`. Created `uploads/questions` in the alawol web root (www-data).
- Live import: 21,127 linked + 1,276 excluded (special program 1,206, passage 67, missing subject 3) = 22,403; 21,242 copies in 146 banks; 7.2 s, 81 MB RSS. Issues: image missing 3,373 (the demo has no image files), duplicate fingerprint 2,308, week outside skill weeks 1,240, missing skill 230, no correct answer 4, invalid text 1. Re-pull 0.36 s, 0 changes.
- Live verified with a CLI script as www-data: create → Plus row with week, term and 6 classrooms; local edit → Plus text; Plus edit → local after sync; new Plus question → copy in the right bank; report page and bank list render 200 for the super admin; unused local delete → Plus row removed; Plus delete → copy archived. Test rows removed; totals back to 22,403 links / 21,242 copies.

## Production notes (2026-12-09): rawaniedu.com ↔ alawal.online
- [x] P.1 Access: root SSH + MariaDB root (password; socket auth off). `viewclass_plus` on `localhost` + `127.0.0.1`, table grants on `alawal_prod` (S/I/U/D on 7, SELECT on 35). MariaDB listens on 127.0.0.1 only → no firewall change.
- [x] P.2 Plus code: live tree snapshot a186579 (`live-snapshot-2026-12-09`) + read-only skills patch 65cf746 (`prod-skills-readonly-2026-12-09`, one blade conflict resolved by Codex), deployed by git checkout on the server; same branches in `~/www/alawal`.
- [x] P.3 Images: `AWWAL_PLUS_PATH=/www/wwwroot/alawal.online` (stored paths are `uploads/questions/...` under the web root); 23 of 4,450 regular image files missing.
- [x] P.4 rawani on main 87aae4ad, `FIXED_TERMS_WEEKS=true`: 0 rows backfilled, 31 school pages byte-identical before/after.
- [x] P.5 Subjects: 43 linked; school subjects (1,957) untouched; test subject both directions, removed.
- [x] P.6 Skills: rawani had 0 skills → 0 duplicates, nothing merged; 3,907 imported and linked; school admin sees a read-only list.
- [x] P.7 Questions: 25,826 linked into 148 banks (11 s, 69 MB); re-run 2.7 s with 0 changes; test question both directions, removed.
- [x] P.8 Ops: health all OK, no banner, schedule on.
- Local rehearsal first on copies of both prod DBs (same counts as prod). Backups and details: runbook «Production rollout log».

## Round after production (2026-12-09, Farouk 11:34)
- [x] R.1 Fixed term labels «الفصل الأول/الثاني/الثالث» (`FixedTermWeek`). The calendar names written by the term switch (`schools.switch_term.names`) are left unchanged.
- [x] R.2 The «الأول بلس» tab of the banks list hides «المدرسة المنشئة» and «منشئ المحتوى». The creator filter is kept.
- [x] R.3 A keyed bank's name is its subject's name: `AwwalPlusQuestionSync::renameBanksToSubject()`, migration `2026_12_10_300000`, and a rename on subject name change (pull + ready-subject edit). Grade and term show as a second line where the name alone is ambiguous: exam picker, access requests, promote select and bank header. Identity checksum unchanged on both pairs (148 / 146), and the next sync added 0 banks.
- [x] R.4 `Paginator::useBootstrapFour()`, site-wide: every `links()` was rendering unstyled Tailwind markup. All paginated views extend `layouts.app`, which loads design-system.css.
- Fixed terms for books/exams: study only, `claudedocs/viewclass/fixed-terms-everything-plan-2026-12-09.md`. Waiting for the owner.
