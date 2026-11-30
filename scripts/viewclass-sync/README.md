# my.viewclass.com → ViewClass sync

Copies the client's data from the old platform (company «شركة آفاق التعليمية») into this app.
Re-run any time: both steps are idempotent.

## 1. Pull a snapshot (read-only on the source)

The source login has reCAPTCHA, so the scripts reuse the session of your own browser:
log in to my.viewclass.com with «تذكرني», export its cookies (JSON) to
`~/.config/cookie-store/my.viewclass.com.json` (or set `VC_COOKIE_FILE`).

```bash
python3 scripts/viewclass-sync/pull.py ~/vc-snapshot/$(date +%F)            # schools, users, subjects, banks, books
python3 scripts/viewclass-sync/pull_questions.py ~/vc-snapshot/$(date +%F)  # questions of every bank
```

The scripts switch the selected school of that session (your open tab follows) and put it back at the end.
The snapshot holds minors' national ids: keep it outside the repo (dir is created `chmod 700`) and delete it after the import.

### Staff role permissions

The old platform's per-role permission matrix (المدارس → إدارة صلاحيات المدرسة) is read per school with
`GET /api/request/schools.permissions`: `python3 scripts/viewclass-sync/pull_roles.py <snapshot>` saves each school's raw
answer as `<snapshot>/roles/<source school id>.json`. On import, every «موظف» job title (supervisor, counselor, assistants…)
gets exactly what its source role grants, mapped by `app/Modules/ViewClassSync/Support/SourcePermissionMap.php`
(schools that differ → only the common part; managers/vices keep their school-admin role access). Groups we have no page for
(canteen/المقصف, clinics, gates, screens) and admin-only groups (permissions, admins, job titles, login-as) map to nothing.

## 2. Import

```bash
php artisan vc:sync-viewclass ~/vc-snapshot/<date> --dry-run      # per-school create/update/skip counts, writes nothing
php artisan vc:sync-viewclass ~/vc-snapshot/<date>                # real run
php artisan vc:sync-viewclass ~/vc-snapshot/<date> --school=416   # one school (repeatable); --bank=<id> limits question banks
```

A full-crawl snapshot (`<school>/table__*.json` + `data__*.json`) is detected automatically and also brings
graduates, every staff role (job titles), the full class list, past years/terms, class periods, attendance history,
virtual classes and announcements (`--skip-history` leaves the history out, `--skip-attendance` only attendance). It has no questions: import banks from a
pull.py snapshot.

Rules (details: `.kiro/specs/my-viewclass-data-migration/design.md`): graduates are imported inactive with
`graduated_at`; existing users are matched by national id / username and never get a new password; question images are
downloaded to the public disk (`php artisan storage:link` must exist); nothing is sent to anyone.
