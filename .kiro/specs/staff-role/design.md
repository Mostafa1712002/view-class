# Design: «موظف» (staff) role

- `App\Modules\Users\Support\StaffAccess` — one map: permission group → [index route, route-name prefixes]. Used by `CheckRole` (entry gate on groups that list `school-admin`) and the sidebar.
- Required permission: GET/HEAD → `.view`; create/store → `.create`; edit/update → `.edit`; destroy → `.delete`; other writes → `.edit`.
- `User::canDo()` is strict for staff-only users (job title only), so nested `permission:` middleware and Blade checks agree.
- Not mapped (fail-closed): users.admins, roles, job titles, settings, impersonation, maintenance, activity logs, exports, libraries (role_permission-gated), exams/lessons/sms/schedules (controllers deny non-admins internally), teacher.* pages.
- Migration `2026_12_01_100000_add_staff_role`: creates the role (no permission_role rows) + backfills `role_user` for titled users with no role. Idempotent; fine on a fresh install (RoleSeeder does not touch `staff`).
- Importer already calls `ensureRole('staff')` for non-admin staff — a no-op until the role existed.
- Gap: canteen has no permission group in `PermissionCatalog`, so a canteen title has nothing to grant yet.

## Source parity (my.viewclass.com)
- Source matrix: `GET /api/request/schools.permissions` per school → `<snapshot>/roles/<school>.json`.
- `SourcePermissionMap::GROUPS` maps source group/action to catalog slugs; only `index` grants a list `.view`. Never mapped: schools, settings, permissions, admins, job titles, user permissions, login-as, transfers, SMS sub-account tree, exports. No local page: rests (canteen, routes disabled by card #313), clinics, gates, screens, branches, ready notes, forms.
- `SyncRolePermissionsAction` replaces the matrix of each «موظف» title (STAFF_TITLE_SLUGS) with the intersection over schools. Manager/vice titles untouched (school-admin role).
- Staff now reach exams, lessons, schedules, libraries, SMS: `StaffAccess::MODULES` entries; `RolePermission` accepts the staff title; controllers that split admin/teacher use `StaffAccess::actsAsSchoolAdmin()` (school_id required). SMS routes gate on `sms.view` and keep their own `messages.*`/`sms.send` checks. DELETE always needs `.delete`.
- Per-user overrides: not captured (source per-user page answers 500 to API clients); our app has no per-user permission rows anyway.
