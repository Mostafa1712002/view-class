# Design: split evaluators

## Data
- `evaluation_forms.settings.split_evaluators` (bool, JSON — no column).
- New table `evaluation_item_assignments`: id, form_id, subject_id (user id), item_id (live/snapshot item id), evaluator_id, submitted_at nullable, timestamps; unique(form_id, subject_id, item_id); index(form_id, evaluator_id).
- Evaluation row in split mode: one per (form, subject), `evaluator_id` NULL (same convention as shared_mode).
- Responses carry `filled_by` + `item_status` (draft/completed/pending_review) — reuses the Phase-E columns.

## Flow
- `SplitAssignments` service: ensureDefaults(form, subjectId), itemsFor(form, subject, evaluator), parts progress (submitted/total distinct evaluators), allSubmitted.
- StartEvaluation: split → find-or-create (form, subject) row; ensureDefaults.
- SaveEvaluationDraft / SubmitEvaluation: split branch reuses the shared-mode write path with responsible item ids = the caller's mapped items; submit stamps submitted_at on the caller's map rows; aggregate status = Completed/PendingApproval only when all map rows submitted, else Draft.
- Approval requestReview/reopen on a split eval clears submitted_at + resets item_status to draft.
- Execution view: editableItemIds = mine (unless submitted), readOnlyItemIds = others with assignee name + part status.
- Notifier: `partAssigned(form, subject, evaluatorIds)`.

## UI
- Evaluators page: toggle card + per-target table (criterion → evaluator select), one save form per target.

## Round 2 (Farouk 2026-12-06 13:32)

- The add/edit evaluator assignment modal places the split switch below the target picker and rebuilds its evaluator, target, and criteria rows as the selections change. The criteria pickers use active items and prefill stored selections. Empty means all active criteria. Submitted selections stay visible and locked, with hidden fields carrying their values.
- The modal posts selections and row markers by target user ID and evaluator ID. Store and update overlay the posted selections on the existing mappings for each posted target, then verify that the active criteria form an exact partition across all assigned evaluators for that target.
- The setting, evaluator assignments, and criterion mappings are saved in one transaction. Changed mappings trigger the existing part-assigned notifications after the save.
- The modal replaces the standalone split card, per-target tables, and their dedicated routes.
