<?php

namespace App\Modules\Users\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TeamController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $isAdmin = $user->isSuperAdmin() || $user->isSchoolAdmin();

        // Teachers are the only Team list available to the staff-only role.
        $tabs = array_keys(array_filter([
            'teachers' => $user->canViewModule('teachers'),
            'admins' => $isAdmin && $user->canViewModule('users'),
            'job-titles' => $isAdmin && $user->canDo('job_titles.view'),
            'roles' => $user->isSuperAdmin(),
        ]));
        abort_if($tabs === [], 403);

        $requestedTab = $request->query('tab');
        $tab = in_array($requestedTab, $tabs, true) ? $requestedTab : $tabs[0];

        $data = match ($tab) {
            'teachers' => app(TeacherController::class)->listData($request),
            'admins' => app(AdminController::class)->listData($request),
            'job-titles' => app(JobTitleController::class)->listData(),
            'roles' => ['roles' => Role::withCount('users')->orderBy('id')->get()],
        };

        return view('admin.users.team.index', compact('tabs', 'tab') + $data);
    }
}
