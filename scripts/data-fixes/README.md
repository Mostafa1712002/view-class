# One-off data fixes

Scripts that corrected live data once. They are kept for the record and for the undo; nothing runs them automatically.

Each takes the app root and a mode:

1. `snapshot` checks the rows and prints their old values as JSON. It changes nothing.
2. `apply` reads that JSON, stops if any row has changed since, then updates everything in one transaction.
3. `undo` reads the same JSON and puts the old values back. It stops if a row was edited after `apply`.

Take a database dump first, keep the JSON in a root-only file, and run PHP as the web user:

```bash
cp pause-unsolvable-questions.php /tmp/fix.php && chmod 644 /tmp/fix.php
run() { sudo -u www php /tmp/fix.php /path/to/app "$1"; }
(umask 077; run snapshot > /root/backups/pause.json)
run apply < /root/backups/pause.json
run undo  < /root/backups/pause.json   # only to reverse it
rm /tmp/fix.php
```

| Script | What it did |
|---|---|
| `pause-unsolvable-questions.php` | Paused 49 bank questions whose picture or options are missing. |
| `aptitude-bank-subjects.php` | Gave the 33 migrated aptitude banks and their 2,381 questions a subject, and linked the banks to «قدرات». |
| `plus-question-answers.php` | Runs on Awwal Plus: corrected ten questions whose right answer was lost. Use PHP 8.2 and the Plus app root. |
| `aptitude-bank-access.php` | Read-only: which aptitude banks each grade 12 teacher is offered, for a before/after comparison. |
