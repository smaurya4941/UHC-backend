<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Coarse route-level guard:  ->middleware('role:admin,receptionist')
 * Prefer ->middleware('can:<permission>') (App\Enums\Permission) for new routes.
 * Record-level checks (e.g. "own appointment") belong in Policies.
 */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user || ! $user->hasRole(...$roles)) {
            throw new ApiException(403, 'FORBIDDEN', 'You are not allowed to perform this action.');
        }

        return $next($request);
    }
}
