<?php

namespace App\Http\Controllers\CompanyPortal;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\BranchFeatureService;
use Illuminate\Http\Request;

class PermissionAccessController extends Controller
{
    public function index(Request $request)
    {
        if (! $this->isCompanyAdmin($request)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        return response()->json([
            'success' => true,
            'data' => app(BranchFeatureService::class)->branchPermissionRows(),
        ]);
    }

    public function show(Request $request, $schoolId, $branchId)
    {
        if (! $this->isCompanyAdmin($request)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $branch = $this->findSchoolBranch($schoolId, $branchId);
        if (! $branch) {
            return response()->json([
                'success' => false,
                'message' => 'Branch not found for this school',
            ], 404);
        }

        $branch->load(['school.company']);
        $features = app(BranchFeatureService::class);

        return response()->json([
            'success' => true,
            'data' => [
                'school' => $branch->school?->only(['id', 'name', 'code']),
                'branch' => $branch->only(['id', 'name', 'code', 'school_id', 'status']),
                'company' => $branch->school?->company?->only(['id', 'name', 'code']),
                'permissions' => $features->permissionCatalogWithFlags($branch),
                'enabled_permissions' => $features->permissionEnabledMap($branch),
                'enabled_features' => $features->enabledMap($branch),
            ],
        ]);
    }

    public function update(Request $request, $schoolId, $branchId)
    {
        if (! $this->isCompanyAdmin($request)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $branch = $this->findSchoolBranch($schoolId, $branchId);
        if (! $branch) {
            return response()->json([
                'success' => false,
                'message' => 'Branch not found for this school',
            ], 404);
        }

        $payload = $request->input('permissions', $request->all());
        if (! is_array($payload)) {
            return response()->json([
                'success' => false,
                'message' => 'Permissions payload must be an object of permission flags',
            ], 422);
        }

        unset($payload['permissions']);
        $features = app(BranchFeatureService::class);
        $branch = $features->mergePermissions($branch, $payload);
        $branch->load(['school.company']);

        return response()->json([
            'success' => true,
            'message' => 'Branch permissions updated',
            'data' => [
                'school' => $branch->school?->only(['id', 'name', 'code']),
                'branch' => $branch->only(['id', 'name', 'code', 'school_id', 'status']),
                'company' => $branch->school?->company?->only(['id', 'name', 'code']),
                'permissions' => $features->permissionCatalogWithFlags($branch),
                'enabled_permissions' => $features->permissionEnabledMap($branch),
                'enabled_features' => $features->enabledMap($branch),
            ],
        ]);
    }

    private function isCompanyAdmin(Request $request): bool
    {
        $user = $request->user();

        return $user && $user->user_type === 'CompanyAdmin';
    }

    private function findSchoolBranch($schoolId, $branchId): ?Branch
    {
        $query = Branch::query()
            ->where('id', $branchId)
            ->where('school_id', $schoolId);

        $user = request()->user();
        if ($user && $user->user_type === 'CompanyAdmin' && $user->company_id) {
            $query->whereHas('school', function ($schoolQuery) use ($user) {
                $schoolQuery->where('company_id', $user->company_id);
            });
        }

        return $query->first();
    }
}
