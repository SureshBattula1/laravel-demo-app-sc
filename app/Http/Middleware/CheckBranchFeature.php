<?php

namespace App\Http\Middleware;

use App\Services\BranchFeatureService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckBranchFeature
{
    public function handle(Request $request, Closure $next, string $moduleSlug): Response
    {
        if (! $request->user()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated',
            ], 401);
        }

        if (! app(BranchFeatureService::class)->isModuleEnabledForRequest($request, $moduleSlug)) {
            return response()->json([
                'success' => false,
                'message' => 'This module is disabled for this branch',
            ], 403);
        }

        return $next($request);
    }
}
