<?php

namespace App\Http\Middleware;

use App\Models\School;
use App\Models\SchoolUserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveSchoolContext
{
    /**
     * Ensure an authenticated user always has a valid active_school_id in session,
     * including right after automatic re-authentication via Remember-Me cookies.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $request->hasSession()) {
            $activeSchoolId = $request->session()->get('active_school_id');

            $accessibleSchoolIds = $user->hasRole('saas_admin')
                ? School::orderBy('name', 'asc')->pluck('id')->all()
                : SchoolUserRole::where('user_id', $user->id)->pluck('school_id')->unique()->values()->all();

            if (! $activeSchoolId || ! in_array($activeSchoolId, $accessibleSchoolIds)) {
                if (count($accessibleSchoolIds) > 0) {
                    $request->session()->put('active_school_id', $accessibleSchoolIds[0]);
                } else {
                    $request->session()->forget('active_school_id');
                }
            }
        }

        return $next($request);
    }
}
