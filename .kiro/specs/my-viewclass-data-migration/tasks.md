# Tasks: my.viewclass.com → ViewClass sync

- [x] Inventory the snapshot (keys + counts only) and find the student rule (`graduated === null`)
- [x] Commit pull scripts + README (`scripts/viewclass-sync/`)
- [x] Migration `source_links`
- [x] SnapshotReader (load, filter graduated, dedupe by source id)
- [x] Repository (links, matching, upserts, pivots)
- [x] Sync structure: company, schools, year/term, sections, classes, subjects, books
- [x] Sync people: teachers, school admins, students, parents
- [x] Sync question banks + questions + images
- [x] Command `vc:sync-viewclass {dir} {--school=*} {--bank=*} {--skip-questions} {--dry-run}` with per-school report
- [x] Tests (synthetic fixtures): idempotency, password kept, parent linking, dry run — 6 pass on a scratch MySQL DB
- [x] Local E2E on `vc_sync_test` (fresh migrate + seed), 2026-11-30 snapshot:
      run 1 = 14,182 created / 0 failures (≈19 min, bcrypt dominates); run 2 = 0 created / 0 updated (47 s)
- [x] Drop local test DBs
- [x] Phase 2 (full crawl): layout support, graduates, all staff roles → job titles, full classes, years/terms,
      class periods, attendance, virtual classes, announcements; `SyncViewClassFullLayoutTest` (7/7 pass)
- [x] Local E2E on fresh `vc_sync_full_test`: 806,233 created / 0 failures; re-run 0 created / 0 updated (1.5 min)
      — teachers 350 · staff 109 · students 5,045 · graduates 1,032 · parents 1,274 · classes 247 · years 137 · terms 321
      · class periods 2,381 · attendance 793,726 · virtual classes 774 · announcements 161
- [ ] Confirm attendance codes 1/2/3 with the client (inferred: absent/present/late)
- [ ] rawaniedu: backup `rawani` → migrate → `storage:link` → dry run → real run (main session)
- [ ] Delete the snapshot after the import (minors' national ids)

## Local run 1 (counts only)
schools 30 · grades 121 · classes 213 · subjects 1,954 · books 27 · teachers 350 · school admins 45 (+7 who are also teachers)
· students 5,045 (every school = source students_count; 635 shows 17/18 because its one shared student's home is the other school)
· parents 1,274 (931 without national id → random card password) · parent links 519 · class enrolments 4,882
· banks 35 · questions 2,381 (1,470 full-image) · images 1,472 stored, 0 failed.
