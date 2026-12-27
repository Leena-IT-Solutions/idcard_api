<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveSchoolContext
{
    /**
     * Ensure an authenticated user always has a valid active_school_id in session,
     * including right after automatic re-authentication via Remember-Me cookies
     * or immediately after an organization revokes a printing press.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $request->hasSession()) {
            $activeSchoolId = (int) $request->session()->get('active_school_id', 0);
            $accessibleSchoolIds = $user->accessibleSchoolIds();

            if (! $activeSchoolId || ! in_array($activeSchoolId, $accessibleSchoolIds, true)) {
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
