# Tasks: «موظف» (staff) role

- [x] Staff role migration + backfill
- [x] StaffAccess map + CheckRole gate + strict canDo
- [x] Sidebar staff menu
- [x] Admin create: non-admin titles → staff
- [x] Importer comment + test assertion
- [x] Tests (tests/Feature/StaffRoleAccessTest.php, MySQL scratch DB)
- [x] Local browser check
- [ ] Deploy (migrate)

## Parity with my.viewclass.com role permissions
- [x] Capture source role matrix per school (30 schools, `schools.permissions`) — outside the repo
- [x] SourcePermissionMap (source group.action → local slugs, denylist, no-page groups dropped)
- [x] Importer step SyncRolePermissionsAction: `<snapshot>/roles/<school>.json` → staff title matrices (common part across schools)
- [x] Staff open exams / lessons / schedules / libraries / SMS (StaffAccess map, RolePermission, controller admin checks)
- [x] Tests + local browser check (supervisor + canteen)
- [ ] Deploy: put roles/*.json in the server snapshot dir, re-run vc:sync-viewclass
