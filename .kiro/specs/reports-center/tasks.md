# Tasks: مركز التقارير

## Run 1 — framework + first report
- [x] Module skeleton, routes, catalog, sidebar group above «التقارير», lang ar/en
- [x] Landing pages (students/teachers) with tabs, group chips, pins, cards, coming-soon
- [x] Shared JS table component (toolbar, sort, paging, totals, export, print, prefs, drill panel)
- [x] user_preferences migration + prefs endpoints
- [x] Login listener + API login log
- [x] S1 تقرير الغياب end to end (daily + range + drill + send modal/preview/send)
- [x] Local seed script (throwaway, /tmp) with realistic data
- [x] Feature tests: access/scope, S1 data, send gating

## Run 2 — remaining student reports
- [x] S2 presence, S3 aggregate, S4 absence list, S5 late, S6 status
- [x] S7 behavior, S8 points (4 types), S9 performance (+ drill, student picker), S11 logins (+ drill)

## Run 3 — teacher reports
- [x] T1 performance (+ 8 drills), T2 lesson prep (3 tabs), T3 weekly (+ drills)
- [x] T4 absence, T5 period recording, T6 virtual attendance, T7 evaluated, T8 points, T10 logins

## Ship
- [x] Browser check desktop + mobile (super-admin null school + school-admin)
- [x] Grammar review of new Arabic strings
- [x] Commit, push, deploy viewclass + rawaniedu, verify live, Trello comment + move

## Run 4 — tester round 1 (Farouk 11-30: «نفس هوية الموقع») + demo data
- [x] Restyle to the dashboard design system: content-header + breadcrumb, card/card-body, form-row filters, btn-primary/btn-outline-secondary,
      nav-tabs (audience), nav-pills (groups/siblings), btn-group period toggle, table table-hover ds-table-tight (gray thead), badge ds-badge-*,
      ds-empty, pagination, BS4 modal; reports-center.css = layout only (design tokens, no own colours); assets cache-busted by filemtime
- [x] `php artisan vc:reports-demo [--remove] [--force]` — creates «مدرسة رواني النموذجية (تجريبي)» (24 students, 4 teachers, 2 parents,
      own year/term, 4 school weeks of activity for every report); inventory storage/app/reports-demo.json; remove deletes only inventory rows
- [x] Demo seeded on rawaniedu only (never viewclass); every report non-empty

| Run | Tasks | Done | Status |
|-----|-------|------|--------|
| 1 | 8 | 8 | Complete |
| 2 | 2 | 2 | Complete |
| 3 | 2 | 2 | Complete |
| Ship | 3 | 3 | Complete |
| 4 | 3 | 3 | Complete |
