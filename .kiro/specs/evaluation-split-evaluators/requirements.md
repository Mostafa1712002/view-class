# Requirements: تقسيم التقييم على المقيّمين (Split one evaluation across evaluators)

Source: Trello FGvJbv5T, Farouk 2026-12-06 12:13 — «عاوز خيار لإمكانية تقسم التقييم علي المقييمين. يعني كل مقييم احدد له هيقييم في جزء ايه… اريد تحكم كامل. مكانها في اضافة تكليف مقيّم (/admin/evaluations/{id}/evaluators)». Option 1 approved: split per criterion (معيار = evaluation item).

## US-1 Toggle
- WHEN the admin turns on «تقسيم التقييم على المقيّمين» on the evaluators page THE SYSTEM SHALL store `settings.split_evaluators = true` on the form.
- IF evaluations already exist for the form THEN the toggle SHALL be refused with a clear message.
- WHILE the option is off THE SYSTEM SHALL behave exactly as before (one evaluation per evaluator × subject).
- The option is not available for shared_mode (role-based) forms.

## US-2 Per-target criterion assignment
- WHEN split is on THE SYSTEM SHALL show, per target, every active criterion with a select of the evaluators assigned to that target.
- Default: all criteria to the first evaluator assigned to the target.
- WHEN saving THE SYSTEM SHALL validate every active criterion is assigned exactly once to an evaluator assigned to that target.
- A criterion whose part was already submitted cannot be moved.
- WHEN saved THE SYSTEM SHALL notify each evaluator of their part (app notifications table).

## US-3 Evaluation page
- One evaluation row per (form, subject) in split mode.
- An evaluator edits only their criteria; other criteria show read-only with «يقيّمه: <اسم>» and status (لم يبدأ / مسودة / تم التسليم).
- Draft save writes only the evaluator's own criteria.

## US-4 Submission and completion
- Each evaluator submits their part (completeness/evidence gates on their criteria only); their part is then locked.
- The evaluation is complete (completed / pending_approval) only when all parts are submitted.
- Final score = combined score of all parts computed by the snapshot scorer (level-percentage scoring; legacy snapshots unchanged).
- Progress «2 من 3 أجزاء» shown on the evaluation page, subject picker and approvals.
- Approver review/reopen re-opens all parts.

## NFR
- School scope enforced on every new endpoint; evaluator may only act on their own part.

## Round 2 (Farouk 2026-12-06 13:32)

- The add/edit evaluator assignment modal shows the split switch under the target picker on forms without role-based shared mode. The switch shows the saved value and is locked once any evaluation exists, including soft-deleted evaluations.
- With split enabled, the modal shows one criteria picker per checked target and evaluator, including evaluators already assigned to the target. An empty selection assigns all active criteria to that evaluator.
- The final selections across all evaluators for each target must form an exact partition of its active criteria. The save reports the criterion and target for overlaps or omissions, names the evaluators involved in overlaps, and preserves submitted criterion ownership.
- The modal saves the setting, evaluator assignments, and criterion mappings together. The evaluators page no longer contains a standalone split card or per-target criterion tables.
