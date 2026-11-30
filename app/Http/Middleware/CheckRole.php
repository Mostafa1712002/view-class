<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckRole
{
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
        if (!$request->user()) {
            return redirect()->route('login');
        }

        $user = $request->user();
        // Staff («موظف») ride on school-admin pages only, and only where their
        // job title grants the page's permission (StaffAccess, fail-closed).
        $staffOk = in_array('school-admin', $roles, true)
            && \App\Modules\Users\Support\StaffAccess::allows($user, $request->route()?->getName(), $request->method());

        if (!$staffOk && !$user->hasAnyRole($roles)) {
            abort(403, 'غير مصرح لك بالوصول إلى هذه الصفحة');
        }

        return $next($request);
    }
}
