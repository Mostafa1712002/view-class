# Tasks: my.viewclass.com → ViewClass sync

- [x] Inventory the snapshot (keys + counts only) and find the student rule (`graduated === null`)
- [x] Commit pull scripts + README (`scripts/viewclass-sync/`)
- [ ] Migration `source_links`
- [ ] SnapshotReader (load, filter graduated, dedupe by source id)
- [ ] Repository (links, matching, upserts, pivots)
- [ ] Sync structure: company, schools, year/term, sections, classes, subjects, books
- [ ] Sync people: teachers, school admins, students, parents
- [ ] Sync question banks + questions + images
- [ ] Command `vc:sync-viewclass {dir} {--school=*} {--bank=*} {--dry-run}` with per-school report
- [ ] Tests (synthetic fixtures): idempotency, password kept, parent linking
- [ ] Local E2E on `vc_sync_test`: full run, re-run = 0 creates / 0 updates
- [ ] Drop local test DBs
