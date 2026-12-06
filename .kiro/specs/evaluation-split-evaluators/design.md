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
