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

## 2. Import

```bash
php artisan vc:sync-viewclass ~/vc-snapshot/<date> --dry-run      # per-school create/update/skip counts, writes nothing
php artisan vc:sync-viewclass ~/vc-snapshot/<date>                # real run
php artisan vc:sync-viewclass ~/vc-snapshot/<date> --school=416   # one school (repeatable); --bank=<id> limits question banks
```

Rules (details: `.kiro/specs/my-viewclass-data-migration/design.md`): students with `graduated = null` only;
existing users are matched by national id / username and never get a new password; question images are
downloaded to the public disk (`php artisan storage:link` must exist); nothing is sent to anyone.
