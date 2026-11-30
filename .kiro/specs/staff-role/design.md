# Design: «موظف» (staff) role

- `App\Modules\Users\Support\StaffAccess` — one map: permission group → [index route, route-name prefixes]. Used by `CheckRole` (entry gate on groups that list `school-admin`) and the sidebar.
- Required permission: GET/HEAD → `.view`; create/store → `.create`; edit/update → `.edit`; destroy → `.delete`; other writes → `.edit`.
- `User::canDo()` is strict for staff-only users (job title only), so nested `permission:` middleware and Blade checks agree.
- Not mapped (fail-closed): users.admins, roles, job titles, settings, impersonation, maintenance, activity logs, exports, libraries (role_permission-gated), exams/lessons/sms/schedules (controllers deny non-admins internally), teacher.* pages.
- Migration `2026_12_01_100000_add_staff_role`: creates the role (no permission_role rows) + backfills `role_user` for titled users with no role. Idempotent; fine on a fresh install (RoleSeeder does not touch `staff`).
- Importer already calls `ensureRole('staff')` for non-admin staff — a no-op until the role existed.
- Gap: canteen has no permission group in `PermissionCatalog`, so a canteen title has nothing to grant yet.
