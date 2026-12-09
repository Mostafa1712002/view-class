# Design
- `EloquentQuestionBankRepository::copyQuestionInto()` — one per-question helper used by `copyQuestions()` and `copyToSchool()`. Week/skill validity via `QuestionBankClassification` of the destination (cached per week). Subject kept when the destination's subjects (or `QbScopeService::skillSubjectIds`) contain it. Lesson/unit/standard/domain/passage stay cleared.
- Stage rule: controller passes `stage_grades` (from `StandardGrades::optionsForStage(schools.stage)`) into the filters; `applyCommonFilters` applies `is_owner_bank = 0 OR grade_level IS NULL OR grade_level IN (...)`, so list and tab counts agree. `baseQuery()` / exam picker untouched.
- Subject filter maps a school subject to the ready subject of «الأول بلس» banks with `QbScopeService::skillSubjectIds()`.
