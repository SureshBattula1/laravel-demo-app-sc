<?php

namespace App\Http\Middleware;

use App\Services\BranchFeatureService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPermissionAny
{
    /**
     * Allow the request when the user has any listed permission whose module is enabled.
     *
     * Laravel splits middleware parameters on commas, so each slug is its own argument.
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        if (! $request->user()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated',
            ], 401);
        }

        $features = app(BranchFeatureService::class);
        $slugs = [];
        foreach ($permissions as $permission) {
            foreach (explode(',', $permission) as $slug) {
                $slug = trim($slug);
                if ($slug !== '') {
                    $slugs[] = $slug;
                }
            }
        }
        $slugs = array_values(array_unique($slugs));
        $usable = [];

        foreach ($slugs as $slug) {
            if ($features->isPermissionEnabledForRequest($request, $slug)) {
                $usable[] = $slug;
            }
        }

        if ($usable === []) {
            return response()->json([
                'success' => false,
                'message' => 'This module is disabled for this branch',
            ], 403);
        }

        $user = $request->user();
        if ($user->isSuperAdmin() || $user->hasAnyPermission($usable)) {
            $features->rememberRequestPermissions($request, $usable !== [] ? $usable : $slugs, 'any');

            return $next($request);
        }

        return response()->json([
            'success' => false,
            'message' => 'You do not have permission to perform this action',
        ], 403);
    }
}
