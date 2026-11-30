# Design: «الأول بلس» permissions

- Migration 2026_11_30_200000: schools.can_add_awwal_plus (bool, 0), users.is_awwal_plus_reviewer
  (bool, 0), bank_questions.copied_from_question_id (nullable, indexed). SQLite-safe.
- `App\Modules\QuestionBanks\Support\AwwalPlusAccess` — single gate:
  isReviewer(user), canWriteBank(user, bank, activeSchoolId), canModifyQuestion(user, question,
  activeSchoolId), canManageBank(user, bank).
- Every write path into bank_questions/passages in QuestionBanks + QuestionBankCore calls it
  (legacy BankQuestionController, QuestionImportController, QuestionBankController bank-level;
  QB-core QuestionController, PassageController, ImportController). Bank dropdowns of create
  forms list only writable banks.
- Visibility: one rule in EloquentQuestionBankRepository::baseQuery/findScoped and
  QB-core scopeBank: own OR owner-bank OR (public AND (no shares OR shared with me)).
- Reviewer per-user flag (not the job-title matrix: school admins can edit their job titles,
  which would let them self-grant a cross-school permission).
- Screens: admin/question-banks/awwal-plus-settings (super-admin), owner-review rebuilt as a
  question-level review list (auth + reviewer check, outside the admin role group),
  owner-review/copy, owner-review/questions/{id}/preview.
- Copy: repository copyQuestions() clears school-specific links (lesson/unit/week/skill/standard/
  domain/class/semester/subject, passage), import/sync fields, review fields; keeps question_code
  unless the destination already has it; dedupe on (dest bank, copied_from_question_id).
- Per-bank allow lists: skipped (optional in the ask); add when a school must be limited to some
  «الأول بلس» banks.
