# Requirements: bank question copy keeps classification + «الأول بلس» tab filters

Trello r2jSqQJz «مشاكل في نسخ السؤال من بنك الي بنك» and jlQHVilu round 2 (Farouk 2026-12-09 12:42 UTC).

- WHEN a question is copied/moved to another bank (super-admin «نقل الأسئلة المحددة», owner-review copy to «الأول بلس», public bank «نسخ إلى مدرستي») THE SYSTEM SHALL keep term, week, difficulty, points, answers and media (own file copies, incl. answer images).
- WHEN the skill is not valid for the destination bank (subject/grade/term/week, same rule as the question form) THE SYSTEM SHALL leave the skill empty; the week is always kept in fixed-term mode.
- WHEN old copies lost week/term/skill THE SYSTEM SHALL repair them only through a stored source id, or a single exact content match in the same school (`question-banks:backfill-copies`, dry-run by default, fills NULLs only).
- WHEN the «الأول بلس» tab is opened inside a school with a stage THE SYSTEM SHALL list only Plus banks whose grade is in that stage (banks with no grade stay); no school or NULL stage → all.
- THE banks list SHALL have a «المادة» filter (school subjects; ready subjects for super admin without school) placed before «الصف الدراسي», replacing the bank-name search; tab counts follow it.
