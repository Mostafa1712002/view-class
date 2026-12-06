# Design: Master Subjects

## Schema (migration 2026_12_06_170000_create_master_subjects)
- `master_subjects`: id, name_ar, name_en nullable, is_active bool default 1, timestamps.
- `subjects.master_subject_id` nullable unsignedBigInteger, index (no FK constraint: sqlite tests + soft-delete safety).

## Code
- `App\Models\MasterSubject` (hasMany subjects), `Subject::masterSubject()`, fillable `master_subject_id`.
- `App\Support\SubjectKey`: `normalize(string)`, `crossSchoolKey(?Subject)` → `m{master}` or `s{id}`.
- Super-admin screens: `App\Modules\Subjects\Controllers\MasterSubjectController` (index/store/update/destroy, mapping, saveMapping)
  under the `role:super-admin` admin group; sidebar link in «إدارة الاختبارات» for super-admin only.
- Owner review: `data-subject` = cross-school key; `copy()` groups by the key; `reviewSubjects()` dedupes by master then name;
  `subject_id` filter accepts `m{id}` (master) or plain id (name group fallback).
- `copyQuestions`: when called from review, copy.subject_id = destination subject with the source master.

## Interpretation notes
- "Al-Awwal Plus bank subject": owner banks keep their subjects via `question_bank_subjects`; master links those subjects to schools'
  subjects for copy targeting and destination validation.
