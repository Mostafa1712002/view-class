# Requirements: Master Subjects (توحيد المواد على مستوى النظام)

## Overview
Every school adds its own subjects (`subjects.school_id`, per-school since the first subjects migration, 2025-11-30).
«عربي» in school A and «اللغة العربية» in school B are different rows, so cross-school question work (Al-Awwal Plus review/copy)
cannot tell they are the same subject. A super-admin-managed master subject list fixes this. Trello 1ouemEwp (Farouk, 2026-12-06).

## US-001: Master subject list
As a super-admin I want to add/edit/deactivate master subjects (name ar/en, active).
- WHEN a super-admin opens «المواد الموحدة» THE SYSTEM SHALL list master subjects with mapped-subject counts.
- WHEN a master subject has mapped school subjects THE SYSTEM SHALL refuse to delete it (deactivate instead).
- Non-super-admins SHALL get 403.

## US-002: Map school subjects to master subjects
- WHEN a super-admin opens «ربط مواد المدارس» THE SYSTEM SHALL list every school subject (school, name, question count, master) paginated, filterable by school and unmapped-only.
- WHEN a subject is unmapped and a master's normalised name equals the subject's normalised name THE SYSTEM SHALL pre-select that master as a suggestion (marked «مقترح»), never saved until the admin submits.
- Normalisation: strip diacritics/tatweel, unify أإآ→ا ى→ي ة→ه, drop words «اللغة»/«مادة», drop leading «ال», collapse spaces.
- WHEN the admin submits THE SYSTEM SHALL save each row's master (empty = unmapped). Bulk: select rows + one master → map all.
- Matching SHALL NOT happen automatically without admin confirmation.

## US-003: School subject form
- WHEN a school creates/edits a subject THE SYSTEM SHALL offer an optional «المادة الموحدة» select (active masters).

## US-004: Cross-school logic uses the master
- Owner-review subject filter: options deduped by master (mapped) else by trimmed name; selecting a master matches all its mapped subjects.
- Mixing check (UI + server copy): same master + same grade = allowed across schools; unmapped subjects compare by subject id (existing behaviour; blocked across schools with the existing modal reason).
- Copy to Al-Awwal Plus bank: the copy's `subject_id` = destination bank subject with the same master, else null (as today).
- Copy SHALL be refused when the destination bank has mapped subjects and none share the selection's master.

## NFR
- Additive migration only; no data deleted; unmapped subjects behave exactly as before.
