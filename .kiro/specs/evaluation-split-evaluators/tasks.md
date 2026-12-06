# Tasks: split evaluators
- [x] 1 Migration + model EvaluationItemAssignment + SplitAssignments service
- [x] 2 Evaluators page: toggle + per-target assignment UI, validation, notifications
- [x] 3 Start/draft/submit split branches, completion, score
- [x] 4 Execution view read-only parts with assignee + status, progress «س من ص أجزاء»
- [x] 5 Subject picker + approvals progress; review/reopen resets parts
- [x] 6 Feature tests (validation, partial submit, completion, score sum, unsplit unchanged)
- [x] 7 Local browser check
- [ ] 8 Deploy viewclass + rawaniedu (DB backup, migrate), verify
- [ ] 9 Trello comment → testing, Farouk assigned

## Round 2 (Farouk 2026-12-06 13:32)

- [x] Move the split switch and live evaluator, target, and criteria rows below the target picker in the add/edit evaluator assignment modal.
- [x] Remove the standalone split card, per-target tables, and their save routes.
- [x] Save the split setting and target mappings through store/update, interpreting empty criteria as all and validating the exact partition across every evaluator assigned to each posted target.
- [x] Cover modal placement, toggle, empty selection, multi-evaluator assignment, and transactional rollback for overlap and missing criteria in feature tests.
