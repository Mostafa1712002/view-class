<?php

namespace App\Modules\ViewClassSync\Actions;

use App\Modules\Users\Support\StaffAccess;
use App\Modules\ViewClassSync\DTOs\SyncReport;
use App\Modules\ViewClassSync\Repositories\Contracts\ViewClassSyncRepository;
use App\Modules\ViewClassSync\Support\SnapshotReader;
use App\Modules\ViewClassSync\Support\SourcePermissionMap;

/**
 * Staff job titles get the permissions their source role had on my.viewclass.com
 * (snapshot `roles/<school>.json`, see SourcePermissionMap).
 *
 * Job titles are global while the source matrix is per school: when schools differ,
 * a title keeps only what EVERY school grants (fail-closed) and the report notes it.
 * Only «موظف» titles (StaffAccess::STAFF_TITLE_SLUGS) are touched: school managers and
 * vices are school-admins whose access comes from their role, not from the title.
 * The title's matrix is replaced, so a re-sync restores the source state.
 */
final class SyncRolePermissionsAction
{
    public function __construct(private ViewClassSyncRepository $repo) {}

    public function execute(SnapshotReader $src, SyncReport $report): void
    {
        $matrices = $src->roleMatrices();
        if (! $matrices) {
            $report->note('role permissions: no roles/*.json in snapshot');

            return;
        }

        foreach (SnapshotReader::STAFF_ROLES as $roleId => $slug) {
            if (! in_array($slug, StaffAccess::STAFF_TITLE_SLUGS, true)) {
                continue;
            }
            $perSchool = [];
            foreach ($matrices as $roles) {
                if (isset($roles[$roleId])) {
                    $perSchool[] = SourcePermissionMap::map($roles[$roleId]);
                }
            }
            if (! $perSchool) {
                continue;
            }
            $slugs = array_values(array_intersect(...$perSchool));
            if (count(array_unique(array_map('serialize', $perSchool))) > 1) {
                $report->note("role permissions: «{$slug}» differs between schools, kept the common part");
            }
            $titleId = $this->repo->jobTitleId($slug);
            if (! $titleId) {
                $report->note("role permissions: no job title «{$slug}»");

                continue;
            }
            $report->add('global', 'title_permissions', $this->repo->syncJobTitlePermissions($titleId, $slugs) ? 'updated' : 'unchanged');
        }
    }
}
