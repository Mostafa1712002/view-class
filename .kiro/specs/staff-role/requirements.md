# Requirements: «موظف» (staff) role

Imported non-admin staff (supervisor, counselor, canteen, assistants…) have a job title but no role, so every admin page 403s.

- WHEN a user's only privileged role is `staff` THE SYSTEM SHALL open a school-admin page only if the job title explicitly holds that page's permission (no default-allow, no role grants).
- WHEN the route is not in the staff map, or is super-admin-only THE SYSTEM SHALL return 403.
- WHILE a staff user works THE SYSTEM SHALL scope data to `users.school_id`; no school → 403.
- THE SYSTEM SHALL show staff only the sidebar items their title grants.
- WHEN a school admin creates a user with a non-admin seeded title THE SYSTEM SHALL give the `staff` role (manager/vice/custom titles stay school-admin).
- WHEN the ViewClass importer (re-)runs THE SYSTEM SHALL attach `staff` to non-admin staff; the migration backfills titled users with no role.
