# Requirements: link «الأول» (ViewClass) with «الأول بلس» (alawal)

Trello card zewmFnee (Mohamed Farouk). Study: `~/www/claudedocs/viewclass/alawal-plus-sync-study-2026-12-08.md`.
Phase 0 (mapping report) and phase 1 (fixed term 1/2 + week 1–19) shipped in 45266806. This spec covers phases 2–5.

## Settled decisions (user, 2026-12-09)

| # | Decision |
|---|---|
| Pair | Demo first: viewclass.newaves ↔ alawol.newaves (same MySQL server). Production (rawaniedu ↔ alawal.online) later. |
| Terms | Two in the picker (1, 2). Stored third-term rows keep their label and are never offered. |
| 3 | Dated years/terms/weeks stay for the calendar only; materials use the fixed lists. |
| 4 | Existing school subjects are left alone. Only ready subjects (`school_id` NULL) are linked. |
| 5 | Plus special-program subjects (nafis, tahsili, qiyas, QL, QQ, islamic*) are excluded. |
| Skills | Edited only by the «الأول» super admin; Plus shows them read-only (small Plus code change, phase 3). |
| 7 | Question types Plus cannot store (essay, short, matching, fill-blank, passage, answer images) stay in «الأول» banks, are not sent, and the UI says so. |
| 8 | A Plus question on both terms or on several grades gets one linked copy per term/grade bank. Questions with no grade go to a «غير محدد الصف» bank. |
| 9 | Delete in «الأول» archives there and deletes in Plus only if no Plus exam used it (else kept and reported). Delete in Plus archives the «الأول» copy. |
| 10 | Same item edited on both sides between syncs: latest edit wins, the losing edit is logged. |
| 11 | «الأول» → Plus on save (write-through). Plus → «الأول» every 5 minutes plus a «مزامنة الآن» button. |
| 12 | Plus data issues are imported as is and listed in a report. |
| Code | Plus code is ours (`~/www/alawal`). Snapshot live into git before any Plus change. |
| Price | None. Part of regular work. |

## Transport (all phases)

- Direct DB connection `awwal_plus` with its own MySQL user and table-level grants only. No HTTP API.
- Everything is behind `AWWAL_PLUS_SYNC=true` (viewclass `.env` only). Rawaniedu has no flag: code inert, migrations Pending.

## US-2: Ready subjects ↔ Plus subjects (phase 2)

**As** the system admin **I want** ready subjects and the Plus subject list to be one linked list **so that** a subject added on either side appears on the other.

- WHEN a Plus regular subject exists that is not linked THE SYSTEM SHALL create (or adopt by same normalised name) a ready subject on the next pull, with `grade_levels` derived from its Plus classroom links (stage + class name → 1–12).
- WHEN a linked Plus subject is renamed or its classroom links change THE SYSTEM SHALL update the ready subject's name and grades on the next pull.
- WHEN a linked Plus subject is deleted (or becomes a special-program type) THE SYSTEM SHALL soft-delete the ready subject and leave school copies untouched.
- WHEN the super admin saves a new ready subject THE SYSTEM SHALL save it locally and in the same request create (or adopt by same name) the Plus subject plus one `classroom_subject` row for every Plus classroom whose grade is in the subject's grades.
- IF the Plus write fails THEN THE SYSTEM SHALL keep the local subject, mark it failed with the error, show it on the ready page, and retry it on every sync run.
- WHEN the super admin deletes a linked ready subject THE SYSTEM SHALL delete the Plus subject only if Plus has no questions, skills or program rows on it; otherwise keep it in Plus and show why.
- WHEN a ready subject was deleted in «الأول» THE SYSTEM SHALL NOT bring it back on a later pull.
- WHEN the super admin presses «مزامنة الآن» THE SYSTEM SHALL run the pull at once and show the counts; cron and button never run at the same time.
- Special-program Plus subjects SHALL never be pulled or pushed. School subjects SHALL never be touched.

## US-3: Skills (phase 3)

- THE SYSTEM SHALL make skills platform-wide (no school), writable by the super admin only, read-only for everyone else, with many weeks and many grades per skill.
- WHEN a skill is saved in «الأول» THE SYSTEM SHALL write it to Plus `skills` + `skill_weeks` + `skill_classroom`; Plus skills SHALL be pulled every run.
- Plus shows skills read-only (alawal code change, after snapshotting live into git).
- The 15 viewclass test skills are migrated or dropped; questions using them are re-pointed.

## US-4: Banks and questions (phase 4)

- THE SYSTEM SHALL import Plus regular questions into owner banks grouped by subject + grade + term (decision 8), with images.
- WHEN an approved MCQ/TF question in a «الأول بلس» bank is saved THE SYSTEM SHALL write it to Plus; other types/statuses stay local and are labelled.
- Deletes follow decision 9, conflicts decision 10, data issues decision 12.

## US-5: Operations (phase 5)

- THE SYSTEM SHALL keep a sync run log page (counts, errors, losing edits), alert on repeated failure, and have a runbook.

## Non-functional

- No Plus code change in phase 2.
- Plus connection timeout ≤ 5 s so a down Plus never blocks the ready-subject form.
- Backups of both demo DBs as root before the first live write.
