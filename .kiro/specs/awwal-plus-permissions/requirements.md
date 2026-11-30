# Requirements: «الأول بلس» permissions (Trello lQlMoVWR, Farouk 2026-11-30)

Source comment: schools may not all add to «الأول بلس»; schools add to private + public banks;
«الأول بلس» content is chosen by the platform admin; reviewers pick school questions and copy
them into «الأول بلس». «عام» = every school sees it; «خاص» = only the owning school.

## US-A Allowed schools
- WHEN a super-admin opens «صلاحيات الأول بلس» THE SYSTEM SHALL list every school with an
  on/off switch «مسموح لها بالإضافة في الأول بلس» and save it per school.
- WHEN a school that is NOT allowed tries to add, import, edit or delete questions in a
  «الأول بلس» bank (any screen, any route) THE SYSTEM SHALL refuse with 403 and hide the buttons.
- WHEN an allowed school adds a question to a «الأول بلس» bank THE SYSTEM SHALL save it; that
  school may edit/delete only questions its own users added.
- Special-program owner banks (category_type=special_program) stay managed only by the
  البرامج الخاصة module; the switch does not open them through the question-bank screens.
- Editing/deleting/approving a «الأول بلس» BANK itself stays super-admin only.

## US-B Visibility
- THE SYSTEM SHALL show a private bank only to its school.
- THE SYSTEM SHALL show a public bank to every school; an explicit share list narrows it to
  the listed schools (plus the owning school). Same rule in the legacy and the QB-core screens.

## US-C Reviewers
- WHEN a super-admin adds users to «مراجعو أسئلة الأول بلس» THE SYSTEM SHALL let those users
  (any staff role) open «مراجعة أسئلة المدارس»; super-admins have it by default; school admins
  cannot grant it.
- THE review screen SHALL list questions of private and public (non-owner) banks across all
  schools with filters school / subject / grade / type / text, a preview, row selection and
  «نسخ إلى الأول بلس» into a chosen owner bank.
- THE copy SHALL be a copy (source untouched), keep `copied_from_question_id`, record who/when
  (created_by/created_at of the copy), skip questions already copied into the same bank, and
  skip passage questions.
