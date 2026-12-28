<?php

namespace App\Http\Controllers;

use App\Exports\UsersExport;
use App\Models\User;
use App\Services\CsvExportService;
use App\Services\ExportService;
use App\Services\PdfExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class UserController extends Controller
{
    /**
     * Get all users with pagination
     */
    public function index(Request $request)
    {
        $perPage = $request->get('per_page', 10);
        $query = $this->buildUserQuery($request);

        if ($request->filled('branch_id') && ! $this->canAccessBranch($request, (int) $request->branch_id)) {
            return $this->forbiddenResponse('You do not have access to this branch');
        }

        $users = $query->latest()->paginate($perPage);

        // OPTIMIZED: Cache roles array to avoid N+1 queries
        $rolesMap = DB::table('roles')->pluck('id', 'name')->toArray();

        // Map enum values to role table names
        $roleMapping = [
            'SuperAdmin' => 'Super Admin',
            'BranchAdmin' => 'Branch Admin',
            'Teacher' => 'Teacher',
            'Student' => 'Student',
            'Parent' => 'Parent',
            'Staff' => 'Staff',
            'Accountant' => 'Accountant',
        ];

        // Transform user data to ensure proper serialization
        $usersData = collect($users->items())->map(function ($user) use ($rolesMap, $roleMapping) {
            $roleName = $roleMapping[$user->role] ?? $user->role;

            return [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'full_name' => $user->full_name, // Use the accessor from User model
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role,
                'role_id' => $rolesMap[$roleName] ?? null,
                'branch_id' => $user->branch_id,
                'branch' => $user->branch ? [
                    'id' => $user->branch->id,
                    'name' => $user->branch->name,
                    'code' => $user->branch->code,
                ] : null,
                'avatar' => $user->avatar,
                'is_active' => $user->is_active,
                'last_login' => $user->last_login,
                'created_at' => $user->created_at,
                'updated_at' => $user->updated_at,
            ];
        })->toArray();

        return response()->json([
            'success' => true,
            'message' => 'Users retrieved successfully',
            'data' => [
                'data' => $usersData,
                'total' => $users->total(),
                'per_page' => $users->perPage(),
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'from' => $users->firstItem(),
                'to' => $users->lastItem(),
            ],
        ]);
    }

    /**
     * Export users using the same filters as the list screen (role, branch, status, etc.).
     */
    public function export(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'format' => 'required|in:excel,pdf,csv',
                'columns' => 'nullable|array',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            if ($request->filled('branch_id') && ! $this->canAccessBranch($request, (int) $request->branch_id)) {
                return $this->forbiddenResponse('You do not have access to this branch');
            }

            $users = \App\Support\ExportSelection::constrain($this->buildUserQuery($request)->latest()->get(), $request);

            $exportData = $users->map(function ($user) {
                return [
                    'full_name' => $user->full_name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'role' => $user->role,
                    'branch_name' => $user->branch->name ?? '',
                    'is_active' => $user->is_active ? 'Active' : 'Inactive',
                    'last_login' => $user->last_login,
                ];
            });

            $format = $request->format;
            $columns = $request->columns;

            return match ($format) {
                'excel' => $this->exportExcel($exportData, $columns),
                'pdf' => $this->exportPdf($exportData, $columns),
                'csv' => $this->exportCsv($exportData, $columns),
            };
        } catch (\Exception $e) {
            Log::error('Export users error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to export users',

            ], 500);
        }
    }

    protected function buildUserQuery(Request $request)
    {
        $query = User::with(['branch']);
        $this->applyUserTenantFilter($query, $request);
        $this->applyManageableUserFilter($query, $request);

        if ($request->filled('search')) {
            $search = strip_tags($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "{$search}%")
                    ->orWhere('last_name', 'like', "{$search}%")
                    ->orWhere('email', 'like', "{$search}%");
            });
        }

        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }

        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('email')) {
            $email = strip_tags($request->email);
            $query->where('email', 'like', "{$email}%");
        }

        if ($request->has('is_active') && $request->is_active !== '') {
            $isActive = filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isActive !== null) {
                $query->where('is_active', $isActive ? 1 : 0);
            }
        }

        return $query;
    }

    protected function exportExcel($data, ?array $columns)
    {
        $export = new UsersExport(collect($data), $columns);
        $filename = (new ExportService('users'))->generateFilename('xlsx');

        return Excel::download($export, $filename);
    }

    protected function exportPdf($data, ?array $columns)
    {
        $pdfService = new PdfExportService('users');

        if ($columns) {
            $pdfService->setColumns($columns);
        }

        $filename = (new ExportService('users'))->generateFilename('pdf');

        return $pdfService->generate(collect($data), $filename);
    }

    protected function exportCsv($data, ?array $columns)
    {
        $csvService = new CsvExportService('users');

        if ($columns) {
            $csvService->setColumns($columns);
        }

        $filename = (new ExportService('users'))->generateFilename('csv');

        return $csvService->generate(collect($data), $filename);
    }

    /**
     * Get all users without pagination
     */
    public function all(Request $request)
    {
        $query = User::with(['branch']);
        $this->applyUserTenantFilter($query, $request);
        $this->applyManageableUserFilter($query, $request);
        $users = $query->get();

        // OPTIMIZED: Cache roles array to avoid N+1 queries
        $rolesMap = DB::table('roles')->pluck('id', 'name')->toArray();

        // Map enum values to role table names
        $roleMapping = [
            'SuperAdmin' => 'Super Admin',
            'BranchAdmin' => 'Branch Admin',
            'Teacher' => 'Teacher',
            'Student' => 'Student',
            'Parent' => 'Parent',
            'Staff' => 'Staff',
            'Accountant' => 'Accountant',
        ];

        // Transform user data to ensure proper serialization
        $usersData = $users->map(function ($user) use ($rolesMap, $roleMapping) {
            $roleName = $roleMapping[$user->role] ?? $user->role;

            return [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'full_name' => $user->full_name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role,
                'role_id' => $rolesMap[$roleName] ?? null,
                'branch_id' => $user->branch_id,
                'branch' => $user->branch ? [
                    'id' => $user->branch->id,
                    'name' => $user->branch->name,
                    'code' => $user->branch->code,
                ] : null,
                'avatar' => $user->avatar,
                'is_active' => $user->is_active,
                'last_login' => $user->last_login,
                'created_at' => $user->created_at,
                'updated_at' => $user->updated_at,
            ];
        })->toArray();

        return response()->json([
            'success' => true,
            'message' => 'Users retrieved successfully',
            'data' => $usersData,
        ]);
    }

    /**
     * Get single user
     */
    public function show(Request $request, $id)
    {
        $user = User::with(['branch'])->findOrFail($id);
        if (! $this->canAccessManagedUser($request, $user)) {
            return $this->forbiddenResponse('You do not have access to this user');
        }

        // OPTIMIZED: Single query for role_id with enum to role name mapping
        $roleMapping = [
            'SuperAdmin' => 'Super Admin',
            'BranchAdmin' => 'Branch Admin',
            'Teacher' => 'Teacher',
            'Student' => 'Student',
            'Parent' => 'Parent',
            'Staff' => 'Staff',
            'Accountant' => 'Accountant',
        ];

        $roleName = $roleMapping[$user->role] ?? $user->role;
        $roleRecord = DB::table('roles')->where('name', $roleName)->select('id')->first();
        $user->role_id = $roleRecord ? $roleRecord->id : null;

        return response()->json([
            'success' => true,
            'message' => 'User retrieved successfully',
            'data' => $user,
        ]);
    }

    /**
     * Create new user
     */
    public function store(Request $request)
    {
        if ($request->filled('branch_id') && ! $this->canAccessBranch($request, (int) $request->branch_id)) {
            return $this->forbiddenResponse('You do not have access to this branch');
        }

        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => ['required', 'string', 'min:8', 'confirmed', 'regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[@$!%*?&])[A-Za-z\d@$!%*?&]+$/'],
            'role_id' => 'required|exists:roles,id',
            'branch_id' => 'nullable|exists:branches,id',
            'is_active' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Get role name from role_id
        $role = DB::table('roles')->where('id', $request->role_id)->first();
        if (! $this->canAssignRole($request, $role)) {
            return $this->forbiddenResponse('You cannot assign a role above your own level');
        }
        $roleMapping = [
            'Super Admin' => 'SuperAdmin',
            'Branch Admin' => 'BranchAdmin',
            'Teacher' => 'Teacher',
            'Staff' => 'Staff',
            'Accountant' => 'Accountant',
            'Student' => 'Student',
            'Parent' => 'Parent',
            'Driver' => 'Driver',
            'Admin' => 'SuperAdmin',
            'BranchAdmin' => 'BranchAdmin',
            'SuperAdmin' => 'SuperAdmin',
        ];
        $roleName = $role ? ($roleMapping[$role->name] ?? $role->name) : 'Student';

        $user = User::createExplicit([
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => $roleName,
            'branch_id' => $request->branch_id,
            'company_id' => $request->user()?->company_id,
            'is_active' => $request->get('is_active', true),
            'email_verified_at' => now(),
        ]);

        if ($role) {
            DB::table('user_roles')->insert([
                'user_id' => $user->id,
                'role_id' => $role->id,
                'is_primary' => true,
                'branch_id' => $request->branch_id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Add role_id to response for frontend
        $userData = $user->toArray();
        $userData['role_id'] = $request->role_id;

        return response()->json([
            'success' => true,
            'message' => 'User created successfully',
            'data' => $userData,
        ], 201);
    }

    /**
     * Update user
     */
    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);
        if (! $this->canAccessManagedUser($request, $user)) {
            return $this->forbiddenResponse('You do not have access to this user');
        }

        if ($request->filled('branch_id') && ! $this->canAccessBranch($request, (int) $request->branch_id)) {
            return $this->forbiddenResponse('You do not have access to this branch');
        }

        $validator = Validator::make($request->all(), [
            'first_name' => 'sometimes|string|max:255',
            'last_name' => 'sometimes|string|max:255',
            'email' => ['sometimes', 'email', Rule::unique('users')->ignore($id)],
            'password' => ['sometimes', 'string', 'min:8', 'confirmed', 'regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[@$!%*?&])[A-Za-z\d@$!%*?&]+$/'],
            'role_id' => 'sometimes|exists:roles,id',
            'branch_id' => 'nullable|exists:branches,id',
            'is_active' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $request->only(['first_name', 'last_name', 'email', 'branch_id', 'is_active']);

        // Convert role_id to role name and update user_roles pivot
        if ($request->has('role_id')) {
            $role = DB::table('roles')->where('id', $request->role_id)->first();
            if (! $this->canAssignRole($request, $role)) {
                return $this->forbiddenResponse('You cannot assign a role above your own level');
            }
            if ($role) {
                // Map role name to the enum values allowed in users table
                $roleMapping = [
                    'Super Admin' => 'SuperAdmin',
                    'Branch Admin' => 'BranchAdmin',
                    'Teacher' => 'Teacher',
                    'Staff' => 'Staff',
                    'Accountant' => 'Accountant',
                    'Student' => 'Student',
                    'Parent' => 'Parent',
                    'Driver' => 'Driver',
                    'Admin' => 'SuperAdmin',
                    'BranchAdmin' => 'BranchAdmin',
                    'SuperAdmin' => 'SuperAdmin',
                ];
                $data['role'] = $roleMapping[$role->name] ?? $role->name ?? $user->role;

                // Sync user_roles pivot table so role-based queries and permissions remain in sync
                DB::table('user_roles')->where('user_id', $user->id)->delete();
                DB::table('user_roles')->insert([
                    'user_id' => $user->id,
                    'role_id' => $role->id,
                    'is_primary' => true,
                    'branch_id' => $request->branch_id ?? $user->branch_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if ($request->has('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->forceFill($data)->save();

        $userData = $user->fresh()->toArray();
        // Add role_id to response
        if ($request->has('role_id')) {
            $userData['role_id'] = $request->role_id;
        }

        return response()->json([
            'success' => true,
            'message' => 'User updated successfully',
            'data' => $userData,
        ]);
    }

    /**
     * Delete user
     */
    public function destroy(Request $request, $id)
    {
        $user = User::findOrFail($id);
        if (! $this->canAccessManagedUser($request, $user)) {
            return $this->forbiddenResponse('You do not have access to this user');
        }

        // Prevent deleting yourself
        if ($user->id === auth()->id()) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot delete your own account',
            ], 403);
        }

        $user->delete();

        return response()->json([
            'success' => true,
            'message' => 'User deleted successfully',
        ]);
    }

    /**
     * Toggle user active status
     */
    public function toggleStatus(Request $request, $id)
    {
        $user = User::findOrFail($id);
        if (! $this->canAccessManagedUser($request, $user)) {
            return $this->forbiddenResponse('You do not have access to this user');
        }

        // Prevent toggling your own status
        if ($user->id === auth()->id()) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot toggle your own status',
            ], 403);
        }

        $user->is_active = ! $user->is_active;
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'User status updated successfully',
            'data' => $user,
        ]);
    }

    /**
     * Reset user password
     */
    public function resetPassword(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'password' => ['required', 'string', 'min:8', 'confirmed', 'regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[@$!%*?&])[A-Za-z\d@$!%*?&]+$/'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::findOrFail($id);
        if (! $this->canAccessManagedUser($request, $user)) {
            return $this->forbiddenResponse('You do not have access to this user');
        }
        $user->password = Hash::make($request->password);
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Password reset successfully',
        ]);
    }

    /**
     * Get user's permissions showing role permissions + user-specific overrides
     *
     * Returns:
     * - from_role: true if permission comes from user's role(s)
     * - overridden: true if user has specific override for this permission
     * - granted: final status (true if user has the permission)
     */
    public function getPermissions(Request $request, $id)
    {
        $user = User::with(['roles'])->findOrFail($id);
        if (! $this->canAccessManagedUser($request, $user)) {
            return $this->forbiddenResponse('You do not have access to this user');
        }

        // Get ALL available permissions in the system
        $allPermissions = DB::table('permissions')
            ->join('modules', 'permissions.module_id', '=', 'modules.id')
            // Invoice module is unused in the current school app. Fees and Accounts cover finance.
            ->whereNotIn('modules.slug', \App\Support\UnusedSchoolModules::SLUGS)
            ->select(
                'permissions.id',
                'permissions.name',
                'permissions.slug',
                'permissions.action',
                'modules.name as module_name',
                'modules.slug as module_slug',
                'modules.icon as module_icon',
                'modules.order as module_order'
            )
            ->orderBy('modules.order')
            ->orderBy('permissions.id')
            ->get();

        // Get permissions from user's roles (what user gets by default)
        $rolePermissionIds = DB::table('role_permissions')
            ->join('user_roles', 'role_permissions.role_id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $id)
            ->distinct()
            ->pluck('role_permissions.permission_id')
            ->toArray();

        // Get user-specific permission overrides
        $userOverrides = DB::table('user_permissions')
            ->where('user_id', $id)
            ->get()
            ->keyBy('permission_id');

        // Build permission list with detailed status
        $permissionsData = [];
        foreach ($allPermissions as $permission) {
            $fromRole = in_array($permission->id, $rolePermissionIds);
            $userOverride = $userOverrides->get($permission->id);

            // Calculate final granted status:
            // 1. If user has override, use override value
            // 2. Otherwise, use role permission
            $granted = $fromRole; // Default: from role
            $overridden = false;

            if ($userOverride) {
                $granted = (bool) $userOverride->granted;
                $overridden = true; // User has explicit override
            }

            $permissionsData[] = [
                'id' => $permission->id,
                'name' => $permission->name,
                'slug' => $permission->slug,
                'action' => $permission->action,
                'module_name' => $permission->module_name,
                'module_slug' => $permission->module_slug,
                'module_icon' => $permission->module_icon,
                'module_order' => $permission->module_order,
                'granted' => $granted,           // Final status (what user actually has)
                'from_role' => $fromRole,        // Does role give this permission?
                'overridden' => $overridden,     // Does user have explicit override?
            ];
        }

        // Group by module for easier UI display
        $groupedPermissions = [];
        foreach ($permissionsData as $perm) {
            $moduleSlug = $perm['module_slug'];
            if (! isset($groupedPermissions[$moduleSlug])) {
                $groupedPermissions[$moduleSlug] = [
                    'module_name' => $perm['module_name'],
                    'module_slug' => $moduleSlug,
                    'module_icon' => $perm['module_icon'],
                    'module_order' => $perm['module_order'],
                    'permissions' => [],
                ];
            }
            $groupedPermissions[$moduleSlug]['permissions'][] = $perm;
        }

        // Sort by module order
        usort($groupedPermissions, function ($a, $b) {
            return $a['module_order'] <=> $b['module_order'];
        });

        return response()->json([
            'success' => true,
            'message' => 'User permissions retrieved successfully',
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->full_name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'roles' => $user->roles->map(function ($role) {
                        return [
                            'id' => $role->id,
                            'name' => $role->name,
                            'slug' => $role->slug,
                        ];
                    }),
                ],
                'permissions' => $permissionsData,
                'grouped_permissions' => array_values($groupedPermissions),
            ],
        ]);
    }

    /**
     * Assign/Update user-specific permission overrides
     * Only saves permissions that override the role permissions
     */
    public function updatePermissions(Request $request, $id)
    {
        $target = User::findOrFail($id);
        if (! $this->canAccessManagedUser($request, $target)) {
            return $this->forbiddenResponse('You do not have access to this user');
        }

        $validator = Validator::make($request->all(), [
            'permissions' => 'required|array',
            'permissions.*.permission_id' => 'required|exists:permissions,id',
            'permissions.*.granted' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::findOrFail($id);

        DB::beginTransaction();
        try {
            // Clear existing user-specific permission overrides
            DB::table('user_permissions')->where('user_id', $id)->delete();

            // Insert only the permission overrides (changes from role permissions)
            $permissionsToInsert = [];
            foreach ($request->permissions as $perm) {
                // Always insert the override as sent from frontend
                // Frontend will only send permissions that are different from role permissions
                $permissionsToInsert[] = [
                    'user_id' => $id,
                    'permission_id' => $perm['permission_id'],
                    'granted' => (bool) $perm['granted'], // true = grant override, false = revoke override
                    'branch_id' => $user->branch_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if (! empty($permissionsToInsert)) {
                DB::table('user_permissions')->insert($permissionsToInsert);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'User permission overrides updated successfully',
                'data' => [
                    'overrides_count' => count($permissionsToInsert),
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to update permissions: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Assign roles to user
     */
    public function assignRoles(Request $request, $id)
    {
        $target = User::findOrFail($id);
        if (! $this->canAccessManagedUser($request, $target)) {
            return $this->forbiddenResponse('You do not have access to this user');
        }

        $validator = Validator::make($request->all(), [
            'role_ids' => 'required|array',
            'role_ids.*' => 'exists:roles,id',
            'primary_role_id' => 'nullable|exists:roles,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::findOrFail($id);
        $assignableRoles = DB::table('roles')->whereIn('id', $request->role_ids)->get();
        foreach ($assignableRoles as $role) {
            if (! $this->canAssignRole($request, $role)) {
                return $this->forbiddenResponse('You cannot assign a role above your own level');
            }
        }
        $primaryRoleId = $request->primary_role_id ?? $request->role_ids[0];

        DB::beginTransaction();
        try {
            // Clear existing user roles
            DB::table('user_roles')->where('user_id', $id)->delete();

            // Insert new roles
            $rolesToInsert = [];
            foreach ($request->role_ids as $roleId) {
                $rolesToInsert[] = [
                    'user_id' => $id,
                    'role_id' => $roleId,
                    'is_primary' => $roleId == $primaryRoleId,
                    'branch_id' => $user->branch_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            DB::table('user_roles')->insert($rolesToInsert);

            // Update user's role field with primary role name
            $primaryRole = DB::table('roles')->where('id', $primaryRoleId)->first();
            if ($primaryRole) {
                $user->role = $primaryRole->name;
                $user->save();
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'User roles updated successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to update roles',
            ], 500);
        }
    }
}
