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
- [ ] 3.8 Backups, grants, `.env`, deploy viewclass + Plus demo
- [ ] 3.9 Live test both directions + Plus screen, remove test skills
- [ ] 3.10 Card comment, study + memory update

## Phase 4: banks and questions
- [ ] Initial import into owner banks (decision 8) + images
- [ ] Write-through for approved MCQ/TF in «الأول بلس» banks; labels for local-only types
- [ ] Delete rule (9), conflict rule + log (10), data-issue report (12)

## Phase 5: operations
- [ ] Sync run log page, failure alert, runbook

| Phase | Status |
|---|---|
| 2 | Done (f6bb926a, d1a0e5fc, 94256447; live viewclass ↔ alawol) |
| 3 | In progress (code + local test done) |
| 4 | Not started |
| 5 | Not started |

## Phase 2 notes (2026-12-09)
- Live viewclass `.env`: `AWWAL_PLUS_SYNC=true` + `AWWAL_PLUS_DB_*` → DB `alawol`, user `viewclass_plus` (table grants only; password generated on the box, only in `.env`). Rawaniedu: no flag, migration Pending.
- First pull created the 43 regular Plus subjects as ready subjects (kept). Test subjects removed on both sides.
- Demo Plus has no `qiyas_exam_subjects`; the delete check skips missing usage tables (d1a0e5fc).
- Backups: `/root/backups/{alawol,viewclass}-pre-plus-subjects-20261209_082712.sql.gz`, `.env` copy `viewclass-env-pre-plus-subjects-20261209_082712`.
- Production pair later needs: grants on `alawal_prod` (incl. `qiyas_exam_subjects`), the same env on rawani, and a current check that no ready subjects exist there yet.
- Delete guard (94256447) checks every Plus table with `subject_id` (no FKs in Plus): teacher_section_subject alone held 1,556 rows for regular subjects with no questions/skills. `viewclass_plus` has SELECT on each existing one; a table it cannot see is skipped, so grant every new usage table on production.
- Verified on live: cron tick 11:30 ran the sync, rename + new grade in Plus updated the ready subject, page shows the status column (43 linked).
