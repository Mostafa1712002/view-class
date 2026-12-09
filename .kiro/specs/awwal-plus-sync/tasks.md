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
- [ ] 2.9 Backups (alawol + viewclass), MySQL user, `.env`, deploy viewclass only
- [ ] 2.10 Live test both directions, remove test subjects
- [ ] 2.11 Card comment, study + memory update

## Phase 3: skills
- [ ] Platform skills, super-admin write, multi-week/multi-grade, link + pull/push, Plus read-only patch, migrate 15 test skills

## Phase 4: banks and questions
- [ ] Initial import into owner banks (decision 8) + images
- [ ] Write-through for approved MCQ/TF in «الأول بلس» banks; labels for local-only types
- [ ] Delete rule (9), conflict rule + log (10), data-issue report (12)

## Phase 5: operations
- [ ] Sync run log page, failure alert, runbook

| Phase | Status |
|---|---|
| 2 | In progress |
| 3 | Not started |
| 4 | Not started |
| 5 | Not started |
