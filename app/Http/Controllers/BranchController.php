<?php

namespace App\Http\Controllers;

use App\Exports\BranchesExport;
use App\Http\Traits\PaginatesAndSorts;
use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use App\Services\BranchClassSeedService;
use App\Services\BranchFeatureSeedService;
use App\Services\BranchFeatureService;
use App\Services\BranchGradeService;
use App\Services\CsvExportService;
use App\Services\ExportService;
use App\Services\PdfExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;

class BranchController extends Controller
{
    use PaginatesAndSorts;

    /**
     * Get all branches with filters and server-side pagination/sorting
     */
    public function index(Request $request)
    {
        try {
            // 🚀 OPTIMIZED: Select only needed columns to reduce data transfer
            $query = Branch::select([
                'id', 'name', 'code', 'branch_type', 'city', 'state', 'region',
                'parent_branch_id', 'status', 'is_active', 'total_capacity',
                'current_enrollment', 'established_date', 'created_at', 'updated_at',
                'phone', 'email', 'principal_name', 'principal_contact', 'principal_email', 'logo',
            ])
            // NOTE: childBranches is intentionally NOT eager-loaded for the list — the UI
            // never reads it, and `has_children` is derived from the single childCounts
            // query below. Eager-loading it just adds a query + payload that nobody uses.
                ->with([
                    'parentBranch:id,name,code',
                ]);

            // Filter by active status
            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }

            // Filter by status
            if ($request->has('status')) {
                $query->where('status', $request->status);
            }

            // Filter by branch type
            if ($request->has('branch_type')) {
                $query->where('branch_type', $request->branch_type);
            }

            // Filter by region
            if ($request->has('region')) {
                $query->where('region', $request->region);
            }

            // Filter by city (moved to advanced search section below)

            // Filter by parent branch
            if ($request->has('parent_id')) {
                if ($request->parent_id === 'null' || $request->parent_id === '0') {
                    $query->whereNull('parent_branch_id');
                } else {
                    $query->where('parent_branch_id', $request->parent_id);
                }
            }

            $this->applyBranchListScope($query, $request);

            // Search functionality
            if ($request->has('search')) {
                $search = strip_tags($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', '%'.$search.'%')
                        ->orWhere('code', 'like', '%'.$search.'%')
                        ->orWhere('city', 'like', '%'.$search.'%')
                        ->orWhere('region', 'like', '%'.$search.'%');
                });
            }

            // Individual field filters from advanced search
            if ($request->has('name') && $request->name !== '') {
                $query->where('name', 'like', '%'.strip_tags($request->name).'%');
            }

            if ($request->has('code') && $request->code !== '') {
                $query->where('code', 'like', '%'.strip_tags($request->code).'%');
            }

            if ($request->has('branch_type') && $request->branch_type !== '') {
                $query->where('branch_type', $request->branch_type);
            }

            if ($request->has('city') && $request->city !== '') {
                $query->where('city', 'like', '%'.strip_tags($request->city).'%');
            }

            if ($request->has('status') && $request->status !== '') {
                $query->where('status', $request->status);
            }

            // Hierarchical view (nested structure) - returns all without pagination
            if ($request->boolean('hierarchical')) {
                // Apply school filter for hierarchical view
                $schoolId = $this->getCurrentSchoolId($request);
                if ($schoolId) {
                    $query->where('school_id', $schoolId);
                }

                $branches = $query->whereNull('parent_branch_id')
                    ->with('allDescendants')
                    ->orderBy('name')
                    ->get();

                // ✅ OPTIMIZED: Get all child counts in one query
                $allBranchIds = $branches->pluck('id')->toArray();
                // Also collect IDs from all descendants
                $branches->each(function ($branch) use (&$allBranchIds) {
                    $this->collectDescendantIds($branch, $allBranchIds);
                });

                $childCounts = DB::table('branches')
                    ->select('parent_branch_id', DB::raw('COUNT(*) as child_count'))
                    ->whereIn('parent_branch_id', $allBranchIds)
                    ->whereNull('deleted_at')
                    ->groupBy('parent_branch_id')
                    ->pluck('child_count', 'parent_branch_id');

                // Add computed fields for hierarchical view
                $branches->each(function ($branch) use ($childCounts) {
                    $this->addComputedFields($branch, $childCounts);
                });

                return response()->json([
                    'success' => true,
                    'data' => $branches,
                    'count' => $branches->count(),
                ]);
            }

            // Define sortable columns for security
            $sortableColumns = [
                'id',
                'name',
                'code',
                'branch_type',
                'city',
                'state',
                'region',
                'status',
                'is_active',
                'total_capacity',
                'current_enrollment',
                'established_date',
                'created_at',
                'updated_at',
            ];

            // Apply pagination and sorting (default: 25 per page, sorted by name asc)
            $branches = $this->paginateAndSort($query, $request, $sortableColumns, 'name', 'asc');

            // ✅ OPTIMIZED: Get child counts in a single query to avoid N+1
            $branchIds = collect($branches->items())->pluck('id')->toArray();

            $childCounts = DB::table('branches')
                ->select('parent_branch_id', DB::raw('COUNT(*) as child_count'))
                ->whereIn('parent_branch_id', $branchIds)
                ->whereNull('deleted_at')
                ->groupBy('parent_branch_id')
                ->pluck('child_count', 'parent_branch_id');

            // Add computed fields to paginated results
            $branchesData = collect($branches->items())->map(function ($branch) use ($childCounts) {
                $branch->capacity_utilization = $branch->getCapacityUtilization();
                $branch->has_children = isset($childCounts[$branch->id]) && $childCounts[$branch->id] > 0;

                return $branch;
            })->toArray();

            // Return standardized paginated response
            return response()->json([
                'success' => true,
                'message' => 'Branches retrieved successfully',
                'data' => $branchesData,
                'meta' => [
                    'current_page' => $branches->currentPage(),
                    'per_page' => $branches->perPage(),
                    'total' => $branches->total(),
                    'last_page' => $branches->lastPage(),
                    'from' => $branches->firstItem(),
                    'to' => $branches->lastItem(),
                    'has_more_pages' => $branches->hasMorePages(),
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Get branches error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch branches',

            ], 500);
        }
    }

    public function store(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                // Basic Information
                'name' => 'required|string|max:255',
                'code' => 'required|string|max:50|unique:branches',
                'branch_type' => 'required|in:HeadOffice,RegionalOffice,School,Campus,SubBranch',
                'parent_branch_id' => 'nullable|exists:branches,id',
                'school_id' => 'nullable|exists:schools,id',

                // Location
                'address' => 'required|string|max:500',
                'city' => 'required|string|max:100',
                'state' => 'required|string|max:100',
                'country' => 'required|string|max:100',
                'region' => 'nullable|string|max:100',
                'pincode' => 'required|string|max:10',
                'latitude' => 'nullable|numeric|between:-90,90',
                'longitude' => 'nullable|numeric|between:-180,180',
                'timezone' => 'nullable|string|max:50',

                // Contact Information
                'phone' => 'required|string|max:20|unique:branches',
                'email' => 'required|email|max:255|unique:branches',
                'website' => 'nullable|url|max:255',
                'fax' => 'nullable|string|max:20',
                'emergency_contact' => 'nullable|string|max:20',

                // Principal Information
                'principal_name' => 'required|string|max:255',
                'principal_contact' => 'required|string|max:20',
                'principal_email' => 'required|email|max:255',

                // Dates
                'established_date' => 'nullable|date|before_or_equal:today',
                'opening_date' => 'nullable|date',
                'closing_date' => 'nullable|date|after:opening_date',

                // Academic Information
                'board' => 'nullable|string|max:100',
                'affiliation_number' => 'nullable|string|max:100',
                'accreditations' => 'nullable|array',
                'grades_offered' => 'nullable|array',
                'academic_year_start' => 'nullable|string|max:5',
                'academic_year_end' => 'nullable|string|max:5',
                'current_academic_year' => 'nullable|string|max:20',

                // Capacity
                'total_capacity' => 'nullable|integer|min:0',
                'facilities' => 'nullable|array',

                // Financial
                'tax_id' => 'nullable|string|max:50',
                'bank_name' => 'nullable|string|max:100',
                'bank_account_number' => 'nullable|string|max:50',
                'ifsc_code' => 'nullable|string|max:20',

                // Flags
                'is_main_branch' => 'boolean',
                'is_residential' => 'boolean',
                'has_hostel' => 'boolean',
                'has_transport' => 'boolean',
                'has_library' => 'boolean',
                'has_lab' => 'boolean',
                'has_canteen' => 'boolean',
                'has_sports' => 'boolean',

                // Status
                'status' => 'nullable|in:Active,Inactive,UnderConstruction,Maintenance,Closed',
                'is_active' => 'boolean',
                'settings' => 'nullable|array',

                // Logo (accept string path from global upload or null)
                'logo' => 'nullable|string|max:500',

                // Branch admin (created with principal name/email, assigned to this branch)
                'branch_admin_password' => 'nullable|string|min:8',
            ]);

            // If branch admin password provided, principal name and email are required and email must be unique
            if ($request->filled('branch_admin_password')) {
                $validator->after(function ($v) use ($request) {
                    if (empty($request->principal_name) || empty($request->principal_email)) {
                        $v->errors()->add('branch_admin_password', 'Principal name and email are required when setting branch admin password.');
                    }
                    if ($request->filled('principal_email') && \App\Models\User::where('email', $request->principal_email)->exists()) {
                        $v->errors()->add('principal_email', 'A user with this email already exists.');
                    }
                });
            }

            // Return structured 422 BEFORE calling validated() — validated() throws on a
            // failed validator, which would otherwise surface as a generic 500.
            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            $validatedData = $validator->validated();

            // Handle logo field properly
            if (isset($validatedData['logo'])) {
                if ($validatedData['logo'] === '' || $validatedData['logo'] === 'null') {
                    $validatedData['logo'] = null;
                }
            }

            DB::beginTransaction();

            $branchAdminPassword = $request->branch_admin_password ?? null;
            $branchData = array_diff_key($validatedData, array_flip(['branch_admin_password']));
            $branchData['code'] = strtoupper($branchData['code'] ?? '');
            $branchData['status'] = $branchData['status'] ?? 'Active';
            $branchData['current_enrollment'] = 0;

            // Ensure school_id is set: from request, or from parent branch, or from current user's school
            if (empty($branchData['school_id']) && ! empty($branchData['parent_branch_id'])) {
                $parent = \App\Models\Branch::find($branchData['parent_branch_id']);
                $branchData['school_id'] = $parent ? $parent->school_id : null;
            }
            if (empty($branchData['school_id'])) {
                $branchData['school_id'] = $this->getCurrentSchoolId($request);
            }

            // Sanitize text fields
            if (isset($branchData['name'])) {
                $branchData['name'] = strip_tags($branchData['name']);
            }
            if (isset($branchData['address'])) {
                $branchData['address'] = strip_tags($branchData['address']);
            }
            if (isset($branchData['city'])) {
                $branchData['city'] = strip_tags($branchData['city']);
            }
            if (isset($branchData['email'])) {
                $branchData['email'] = filter_var($branchData['email'], FILTER_SANITIZE_EMAIL);
            }

            // Handle logo - accept either string path (from global upload) or file upload
            if ($request->has('logo') && is_string($request->logo) && ! empty($request->logo)) {
                // Logo already uploaded via global upload service
                $branchData['logo'] = $request->logo;
            } elseif ($request->hasFile('logo')) {
                // Traditional file upload (backward compatibility)
                $logoPath = $request->file('logo')->store('branch-logos', 'public');
                $branchData['logo'] = $logoPath;
            }

            $actor = $request->user();
            $schoolId = $branchData['school_id'] ?? null;
            if ($actor && ! $actor->isSuperAdmin()) {
                $companyId = $this->getCurrentCompanyId($request);
                $schoolCompanyId = $schoolId
                    ? \App\Models\School::where('id', $schoolId)->value('company_id')
                    : null;
                if (! $companyId || ! $schoolCompanyId || (int) $schoolCompanyId !== (int) $companyId) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'You can only create a branch in your own company',
                    ], 403);
                }
            }
            if ($branchAdminPassword && ! $actor?->hasPermission('users.create')) {
                $branchAdminPassword = null;
            }

            $branch = Branch::create($branchData);

            // Ensure branch default grades exist (idempotent).
            app(BranchGradeService::class)->ensureDefaults((int) $branch->id);

            // Seed default classes for this branch (one per grade, section = NULL) for current academic year.
            // Idempotent and safe: will skip if no current academic year is configured.
            app(BranchClassSeedService::class)->ensureDefaultsForBranch((int) $branch->id);

            // Create Branch Admin user with principal name/email when password is provided
            $adminUser = null;
            if ($branchAdminPassword && $branch->principal_name && $branch->principal_email) {
                $parts = preg_split('/\s+/', trim($branch->principal_name), 2);
                $firstName = $parts[0] ?? $branch->principal_name;
                $lastName = $parts[1] ?? '';
                $adminUser = User::createExplicit([
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'email' => $branch->principal_email,
                    'password' => Hash::make($branchAdminPassword),
                    'role' => 'BranchAdmin',
                    'user_type' => 'SchoolUser',
                    'branch_id' => $branch->id,
                    'company_id' => $branch->school?->company_id,
                    'is_active' => true,
                ]);
                $role = Role::where('slug', 'branch-admin')->first();
                if ($role) {
                    $adminUser->roles()->attach($role->id, [
                        'is_primary' => true,
                        'branch_id' => $branch->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                Log::info('Branch admin created with branch', [
                    'branch_id' => $branch->id,
                    'admin_user_id' => $adminUser->id,
                ]);
            }

            DB::commit();

            try {
                app(BranchFeatureSeedService::class)->seed($branch->fresh(), $request->user());
                $branch->refresh();
            } catch (\Throwable $seedError) {
                Log::error('Branch feature seed failed', [
                    'branch_id' => $branch->id,
                    'error' => $seedError->getMessage(),
                ]);
            }

            Log::info('Branch created', [
                'branch_id' => $branch->id,
                'user_id' => auth()->id(),
            ]);

            $response = [
                'success' => true,
                'message' => 'Branch created successfully',
                'data' => $branch->load('parentBranch'),
            ];
            if ($adminUser) {
                $response['branch_admin'] = [
                    'id' => $adminUser->id,
                    'name' => trim($adminUser->first_name.' '.$adminUser->last_name),
                    'email' => $adminUser->email,
                    'role' => $adminUser->role,
                ];
            }

            return response()->json($response, 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Create branch error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create branch',

            ], 500);
        }
    }

    public function show($id)
    {
        try {
            if (! is_numeric($id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid branch ID',
                ], 400);
            }

            $branch = Branch::with([
                'parentBranch',
                'childBranches',
                'departments',
                'users',
                'branchSettings',
            ])->findOrFail($id);

            // Add computed fields
            $branch->capacity_utilization = $branch->getCapacityUtilization();
            $branch->has_children = $branch->hasChildren();
            $branch->has_parent = $branch->hasParent();
            $branch->total_users = $branch->users()->count();
            $branch->total_students = $branch->students()->count();
            $branch->total_teachers = $branch->teachers()->count();

            return response()->json([
                'success' => true,
                'data' => $branch,
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Branch not found',
            ], 404);
        } catch (\Exception $e) {
            Log::error('Get branch error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch branch',

            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            if (! is_numeric($id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid branch ID',
                ], 400);
            }

            $branch = Branch::findOrFail($id);

            if ($request->all() === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                ], 422);
            }

            $validator = Validator::make($request->all(), [
                // Basic Information
                'name' => 'sometimes|string|max:255',
                'code' => 'sometimes|string|max:50|unique:branches,code,'.$id,
                'branch_type' => 'sometimes|in:HeadOffice,RegionalOffice,School,Campus,SubBranch',
                'parent_branch_id' => 'nullable|exists:branches,id',

                // Location
                'address' => 'sometimes|string|max:500',
                'city' => 'sometimes|string|max:100',
                'state' => 'sometimes|string|max:100',
                'country' => 'sometimes|string|max:100',
                'region' => 'nullable|string|max:100',
                'pincode' => 'sometimes|string|max:10',
                'latitude' => 'nullable|numeric|between:-90,90',
                'longitude' => 'nullable|numeric|between:-180,180',
                'timezone' => 'nullable|string|max:50',

                // Contact Information
                'phone' => 'sometimes|string|max:20|unique:branches,phone,'.$id,
                'email' => 'sometimes|email|max:255|unique:branches,email,'.$id,
                'website' => 'nullable|url|max:255',
                'fax' => 'nullable|string|max:20',
                'emergency_contact' => 'nullable|string|max:20',

                // Principal Information (partial update: only validate when present)
                'principal_name' => 'sometimes|string|max:255',
                'principal_contact' => 'sometimes|string|max:20',
                'principal_email' => 'sometimes|email|max:255',

                // Dates
                'established_date' => 'nullable|date|before_or_equal:today',
                'opening_date' => 'nullable|date',
                'closing_date' => 'nullable|date|after:opening_date',

                // Academic Information
                'board' => 'nullable|string|max:100',
                'affiliation_number' => 'nullable|string|max:100',
                'accreditations' => 'nullable|array',
                'grades_offered' => 'nullable|array',
                'academic_year_start' => 'nullable|string|max:5',
                'academic_year_end' => 'nullable|string|max:5',
                'current_academic_year' => 'nullable|string|max:20',

                // Capacity
                'total_capacity' => 'nullable|integer|min:0',
                'current_enrollment' => 'nullable|integer|min:0',
                'facilities' => 'nullable|array',

                // Financial
                'tax_id' => 'nullable|string|max:50',
                'bank_name' => 'nullable|string|max:100',
                'bank_account_number' => 'nullable|string|max:50',
                'ifsc_code' => 'nullable|string|max:20',

                // Flags
                'is_main_branch' => 'sometimes|boolean',
                'is_residential' => 'sometimes|boolean',
                'has_hostel' => 'sometimes|boolean',
                'has_transport' => 'sometimes|boolean',
                'has_library' => 'sometimes|boolean',
                'has_lab' => 'sometimes|boolean',
                'has_canteen' => 'sometimes|boolean',
                'has_sports' => 'sometimes|boolean',

                // Status
                'status' => 'sometimes|in:Active,Inactive,UnderConstruction,Maintenance,Closed',
                'is_active' => 'sometimes|boolean',
                'settings' => 'nullable|array',

                // Logo (accept string path from global upload)
                'logo' => 'sometimes|string|max:500',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            $updateData = $request->except(['id', 'created_at', 'updated_at', 'deleted_at']);

            // Clean up logo field if empty string
            if (isset($updateData['logo']) && ($updateData['logo'] === '' || $updateData['logo'] === 'null')) {
                $updateData['logo'] = null;
                unset($updateData['logo']); // Remove from update to keep existing logo
            }

            // Sanitize code field
            if (isset($updateData['code'])) {
                $updateData['code'] = strtoupper($updateData['code']);
            }

            // Sanitize text fields
            if (isset($updateData['name'])) {
                $updateData['name'] = strip_tags($updateData['name']);
            }
            if (isset($updateData['address'])) {
                $updateData['address'] = strip_tags($updateData['address']);
            }
            if (isset($updateData['city'])) {
                $updateData['city'] = strip_tags($updateData['city']);
            }
            if (isset($updateData['email'])) {
                $updateData['email'] = filter_var($updateData['email'], FILTER_SANITIZE_EMAIL);
            }

            // Handle logo - accept either string path (from global upload) or file upload
            if ($request->has('logo') && is_string($request->logo) && ! empty($request->logo)) {
                // Logo already uploaded via global upload service
                // Only delete old logo if it's different from the new one
                if ($branch->logo && $request->logo !== $branch->logo) {
                    if (\Storage::disk('public')->exists($branch->logo)) {
                        \Storage::disk('public')->delete($branch->logo);
                    }
                }
                $updateData['logo'] = $request->logo;
            } elseif ($request->hasFile('logo')) {
                // Traditional file upload (backward compatibility)
                // Delete old logo if exists
                if ($branch->logo && \Storage::disk('public')->exists($branch->logo)) {
                    \Storage::disk('public')->delete($branch->logo);
                }
                $logoPath = $request->file('logo')->store('branch-logos', 'public');
                $updateData['logo'] = $logoPath;
            }

            $branch->update($updateData);

            DB::commit();

            Log::info('Branch updated', [
                'branch_id' => $branch->id,
                'user_id' => auth()->id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Branch updated successfully',
                'data' => $branch->fresh(['parentBranch', 'childBranches']),
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Branch not found',
            ], 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Update branch error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to update branch',

            ], 500);
        }
    }

    /**
     * Soft delete branch by updating status to "Closed"
     * This keeps the record in database but marks it as deleted
     */
    public function destroy($id)
    {
        try {
            if (! is_numeric($id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid branch ID',
                ], 400);
            }

            DB::beginTransaction();

            $branch = Branch::findOrFail($id);

            // Check if already deleted (status is Closed)
            if ($branch->status === 'Closed') {
                return response()->json([
                    'success' => false,
                    'message' => 'Branch is already deleted',
                ], 400);
            }

            // Update status to Closed and set is_active to false
            $branch->update([
                'status' => 'Closed',
                'is_active' => false,
                'closing_date' => now(),
            ]);

            // Also deactivate all child branches recursively
            $this->deactivateChildBranches($branch);

            DB::commit();

            Log::info('Branch soft deleted (status updated to Closed)', [
                'branch_id' => $id,
                'user_id' => auth()->id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Branch deleted successfully',
                'data' => $branch->fresh(),
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Branch not found',
            ], 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Delete branch error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete branch',

            ], 500);
        }
    }

    /**
     * Restore a deleted branch (change status from Closed to Active)
     */
    public function restore($id)
    {
        try {
            if (! is_numeric($id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid branch ID',
                ], 400);
            }

            DB::beginTransaction();

            $branch = Branch::findOrFail($id);

            if ($branch->status !== 'Closed') {
                return response()->json([
                    'success' => false,
                    'message' => 'Branch is not deleted. Only closed branches can be restored.',
                ], 400);
            }

            // Check if parent branch is active
            if ($branch->parent_branch_id) {
                $parent = Branch::find($branch->parent_branch_id);
                if (! $parent || $parent->status === 'Closed' || ! $parent->is_active) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Cannot restore branch: Parent branch is not active',
                    ], 400);
                }
            }

            // Restore the branch
            $branch->update([
                'status' => 'Active',
                'is_active' => true,
                'closing_date' => null,
            ]);

            DB::commit();

            Log::info('Branch restored', [
                'branch_id' => $id,
                'user_id' => auth()->id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Branch restored successfully',
                'data' => $branch->fresh(['parentBranch', 'childBranches']),
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Branch not found',
            ], 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Restore branch error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to restore branch',

            ], 500);
        }
    }

    /**
     * Get deleted branches (status = Closed)
     */
    public function getDeleted(Request $request)
    {
        try {
            $query = Branch::with(['parentBranch', 'childBranches'])
                ->where('status', 'Closed');

            // Search in deleted branches
            if ($request->has('search')) {
                $search = strip_tags($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', '%'.$search.'%')
                        ->orWhere('code', 'like', '%'.$search.'%')
                        ->orWhere('city', 'like', '%'.$search.'%');
                });
            }

            // Filter by branch type
            if ($request->has('branch_type')) {
                $query->where('branch_type', $request->branch_type);
            }

            $deletedBranches = $query->orderBy('closing_date', 'desc')->get();

            return response()->json([
                'success' => true,
                'data' => $deletedBranches,
                'count' => $deletedBranches->count(),
            ]);

        } catch (\Exception $e) {
            Log::error('Get deleted branches error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch deleted branches',

            ], 500);
        }
    }

    /**
     * Bulk delete branches (update status to Closed)
     */
    public function bulkDelete(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'branch_ids' => 'required|array|min:1',
                'branch_ids.*' => 'required|integer|exists:branches,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            $deletedCount = 0;
            $failedIds = [];

            foreach ($request->branch_ids as $branchId) {
                $branch = Branch::find($branchId);

                if ($branch && $branch->status !== 'Closed') {
                    $branch->update([
                        'status' => 'Closed',
                        'is_active' => false,
                        'closing_date' => now(),
                    ]);

                    // Deactivate child branches
                    $this->deactivateChildBranches($branch);

                    $deletedCount++;
                } else {
                    $failedIds[] = [
                        'id' => $branchId,
                        'reason' => 'Already deleted or not found',
                    ];
                }
            }

            DB::commit();

            Log::info('Bulk delete branches', [
                'deleted_count' => $deletedCount,
                'failed_count' => count($failedIds),
                'user_id' => auth()->id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => "Successfully deleted {$deletedCount} branch(es)",
                'deleted_count' => $deletedCount,
                'failed' => $failedIds,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Bulk delete error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Bulk delete failed',

            ], 500);
        }
    }

    /**
     * Bulk restore branches
     */
    public function bulkRestore(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'branch_ids' => 'required|array|min:1',
                'branch_ids.*' => 'required|integer|exists:branches,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            $restoredCount = 0;
            $failedIds = [];

            foreach ($request->branch_ids as $branchId) {
                $branch = Branch::find($branchId);

                if ($branch && $branch->status === 'Closed') {
                    // Check if parent is active
                    if ($branch->parent_branch_id) {
                        $parent = Branch::find($branch->parent_branch_id);
                        if (! $parent || $parent->status === 'Closed' || ! $parent->is_active) {
                            $failedIds[] = [
                                'id' => $branchId,
                                'reason' => 'Parent branch is not active',
                            ];

                            continue;
                        }
                    }

                    $branch->update([
                        'status' => 'Active',
                        'is_active' => true,
                        'closing_date' => null,
                    ]);
                    $restoredCount++;
                } else {
                    $failedIds[] = [
                        'id' => $branchId,
                        'reason' => 'Not deleted or not found',
                    ];
                }
            }

            DB::commit();

            Log::info('Bulk restore branches', [
                'restored_count' => $restoredCount,
                'failed_count' => count($failedIds),
                'user_id' => auth()->id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => "Successfully restored {$restoredCount} branch(es)",
                'restored_count' => $restoredCount,
                'failed' => $failedIds,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Bulk restore error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Bulk restore failed',

            ], 500);
        }
    }

    /**
     * Helper method to recursively deactivate child branches
     */
    private function deactivateChildBranches($branch)
    {
        $children = $branch->childBranches;

        foreach ($children as $child) {
            if ($child->status !== 'Closed') {
                $child->update([
                    'status' => 'Inactive',
                    'is_active' => false,
                ]);

                // Recursively deactivate children's children
                $this->deactivateChildBranches($child);
            }
        }
    }

    public function stats($id)
    {
        try {
            if (! is_numeric($id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid branch ID',
                ], 400);
            }

            $branch = Branch::findOrFail($id);

            $stats = [
                'total_students' => $branch->students()->count(),
                'total_teachers' => $branch->teachers()->count(),
                'total_departments' => $branch->departments()->count(),
                'active_students' => $branch->students()->where('is_active', true)->count(),
                'active_teachers' => $branch->teachers()->where('is_active', true)->count(),
            ];

            return response()->json([
                'success' => true,
                'data' => $stats,
            ]);

        } catch (\Exception $e) {
            Log::error('Get branch stats error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch branch statistics',
            ], 500);
        }
    }

    public function toggleStatus($id)
    {
        try {
            if (! is_numeric($id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid branch ID',
                ], 400);
            }

            DB::beginTransaction();

            $branch = Branch::findOrFail($id);
            $branch->is_active = ! $branch->is_active;
            $branch->save();

            DB::commit();

            Log::info('Branch status toggled', [
                'branch_id' => $id,
                'new_status' => $branch->is_active,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Branch status updated',
                'data' => ['is_active' => $branch->is_active],
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Toggle branch status error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to update branch status',
            ], 500);
        }
    }

    /**
     * Get branches accessible to current user
     * This endpoint is used by frontend to populate branch selectors
     */
    public function getAccessibleBranches(Request $request)
    {
        try {
            $user = $request->user();

            $accessibleBranchIds = $this->getAccessibleBranchIds($request);
            $features = app(BranchFeatureService::class);
            $permissionFilter = $features->permissionsFromRequest($request);
            $permissionMode = $request->input('permission_mode') === 'all' ? 'all' : 'any';
            $includeBranchId = $request->input('include_branch_id');

            // ✅ OPTIMIZED: Select necessary columns for dropdowns
            $selectColumns = ['id', 'name', 'code', 'branch_type', 'city', 'state', 'parent_branch_id', 'is_active', 'status'];
            if ($permissionFilter !== []) {
                $selectColumns[] = 'settings';
            }

            // Apply school filter
            $schoolId = $this->getCurrentSchoolId($request);

            // SuperAdmin or users with cross-branch permission see all branches (within school)
            if ($accessibleBranchIds === 'all') {
                $query = Branch::select($selectColumns)
                    ->where('is_active', true);

                if ($schoolId) {
                    $query->where('school_id', $schoolId);
                }

                $branches = $query->orderBy('name')->get();
            } else {
                $query = Branch::select($selectColumns)
                    ->where('is_active', true)
                    ->whereIn('id', $accessibleBranchIds);

                if ($schoolId) {
                    $query->where('school_id', $schoolId);
                }

                $branches = $query->orderBy('name')->get();
            }

            if ($permissionFilter !== []) {
                $branches = $branches->filter(function (Branch $branch) use ($features, $permissionFilter, $permissionMode, $includeBranchId) {
                    if (is_numeric($includeBranchId) && (int) $branch->id === (int) $includeBranchId) {
                        return true;
                    }

                    return $features->branchAllowsPermissions($branch, $permissionFilter, $permissionMode);
                })->values();
                $branches->each->makeHidden('settings');
                $accessibleBranchIds = $branches->pluck('id')->map(fn ($id) => (int) $id)->all();
            }

            // ✅ OPTIMIZED: Calculate permissions once instead of multiple method calls
            $isSuperAdmin = $user->role === 'SuperAdmin';
            $isBranchAdmin = $user->role === 'BranchAdmin';
            $hasCrossBranch = ! $isSuperAdmin && $user->hasCrossBranchAccess();
            $canManageAll = $isSuperAdmin || $user->canManageAllBranches();
            $canViewAll = $isSuperAdmin || $hasCrossBranch || $user->canViewAllBranches();

            return response()->json([
                'success' => true,
                'data' => $branches,
                'user_branch_id' => $user->branch_id,
                'user_role' => $user->role,
                'can_select_branch' => $isSuperAdmin,
                'has_cross_branch_access' => $hasCrossBranch,
                'can_manage_all_branches' => $canManageAll,
                'can_view_all_branches' => $canViewAll,
                'accessible_branch_ids' => $accessibleBranchIds === 'all' ? 'all' : $accessibleBranchIds,
            ]);

        } catch (\Exception $e) {
            Log::error('Get accessible branches error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch branches',

            ], 500);
        }
    }

    /**
     * Helper: Recursively collect all descendant IDs for hierarchical queries
     */
    private function collectDescendantIds($branch, &$allBranchIds)
    {
        if ($branch->childBranches) {
            foreach ($branch->childBranches as $child) {
                $allBranchIds[] = $child->id;
                $this->collectDescendantIds($child, $allBranchIds);
            }
        }
    }

    /**
     * Helper: Add computed fields to branch (recursive for hierarchical)
     */
    private function addComputedFields($branch, $childCounts)
    {
        $branch->capacity_utilization = $branch->getCapacityUtilization();
        $branch->has_children = isset($childCounts[$branch->id]) && $childCounts[$branch->id] > 0;

        // Recursively add to children
        if ($branch->childBranches) {
            foreach ($branch->childBranches as $child) {
                $this->addComputedFields($child, $childCounts);
            }
        }
    }

    /**
     * Export branches data
     * Supports Excel, PDF, and CSV formats with filtering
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

            // Build query with same filters as index method
            $query = $this->buildBranchQuery($request);

            // Get all matching records (no pagination for export)
            $branches = \App\Support\ExportSelection::constrain($query->get(), $request);

            // Transform data for export
            $exportData = collect($branches)->map(function ($branch) {
                return [
                    'id' => $branch->id,
                    'code' => $branch->code,
                    'name' => $branch->name,
                    'branch_type' => $branch->branch_type,
                    'parent_branch_name' => $branch->parentBranch->name ?? '',
                    'city' => $branch->city,
                    'state' => $branch->state,
                    'region' => $branch->region,
                    'phone' => $branch->phone,
                    'email' => $branch->email,
                    'principal_name' => $branch->principal_name,
                    'established_date' => $branch->established_date,
                    'total_capacity' => $branch->total_capacity,
                    'current_enrollment' => $branch->current_enrollment,
                    'address' => $branch->address,
                    'country' => $branch->country,
                    'pincode' => $branch->pincode,
                    'board' => $branch->board,
                    'affiliation_number' => $branch->affiliation_number,
                    'is_main_branch' => $branch->is_main_branch,
                    'status' => $branch->status,
                    'is_active' => $branch->is_active,
                    'created_at' => $branch->created_at,
                ];
            });

            $format = $request->format;
            $columns = $request->columns; // Custom columns if provided

            return match ($format) {
                'excel' => $this->exportExcel($exportData, $columns),
                'pdf' => $this->exportPdf($exportData, $columns),
                'csv' => $this->exportCsv($exportData, $columns),
            };

        } catch (\Exception $e) {
            Log::error('Export branches error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to export branches',

            ], 500);
        }
    }

    /**
     * Tenant scope for branch list/export (must match index()).
     */
    protected function applyBranchListScope($query, Request $request): void
    {
        $user = $request->user();
        $isCompanySuperAdmin = $user && $user->role === 'SuperAdmin' && ! empty($user->company_id);

        if (! $isCompanySuperAdmin) {
            $schoolId = $this->getCurrentSchoolId($request);
            if ($schoolId) {
                $query->where('school_id', $schoolId);
            }
        }

        if ($isCompanySuperAdmin) {
            $query->whereIn('school_id', function ($q) use ($user) {
                $q->select('id')
                    ->from('schools')
                    ->where('company_id', (int) $user->company_id)
                    ->whereNull('deleted_at');
            });
        } else {
            $this->applyBranchFilter($query, $request, 'id');
        }
    }

    /**
     * Build branch query with filters (reusable for index and export)
     */
    protected function buildBranchQuery(Request $request)
    {
        $query = Branch::with(['parentBranch', 'childBranches']);

        $this->applyBranchListScope($query, $request);

        // Filter by active status
        if ($request->has('is_active') && $request->is_active !== '') {
            $query->where('is_active', $request->boolean('is_active'));
        }

        // Filter by status
        if ($request->has('status') && $request->status !== '') {
            $query->where('status', $request->status);
        }

        // Filter by branch type
        if ($request->has('branch_type') && $request->branch_type !== '') {
            $query->where('branch_type', $request->branch_type);
        }

        // Filter by region
        if ($request->has('region') && $request->region !== '') {
            $query->where('region', $request->region);
        }

        // Filter by city (moved to advanced search section below)

        // Filter by parent branch
        if ($request->has('parent_id') && $request->parent_id !== '') {
            if ($request->parent_id === 'null' || $request->parent_id === '0') {
                $query->whereNull('parent_branch_id');
            } else {
                $query->where('parent_branch_id', $request->parent_id);
            }
        }

        // Global search
        if ($request->has('search') && $request->search !== '') {
            $searchTerm = $request->search;
            $query->where(function ($q) use ($searchTerm) {
                $q->where('name', 'like', '%'.$searchTerm.'%')
                    ->orWhere('code', 'like', '%'.$searchTerm.'%')
                    ->orWhere('city', 'like', '%'.$searchTerm.'%')
                    ->orWhere('email', 'like', '%'.$searchTerm.'%')
                    ->orWhere('phone', 'like', '%'.$searchTerm.'%')
                    ->orWhere('principal_name', 'like', '%'.$searchTerm.'%');
            });
        }

        // Individual field filters from advanced search
        if ($request->has('name') && $request->name !== '') {
            $query->where('name', 'like', '%'.strip_tags($request->name).'%');
        }

        if ($request->has('code') && $request->code !== '') {
            $query->where('code', 'like', '%'.strip_tags($request->code).'%');
        }

        if ($request->has('branch_type') && $request->branch_type !== '') {
            $query->where('branch_type', $request->branch_type);
        }

        if ($request->has('city') && $request->city !== '') {
            $query->where('city', 'like', '%'.strip_tags($request->city).'%');
        }

        if ($request->has('status') && $request->status !== '') {
            $query->where('status', $request->status);
        }

        return $query;
    }

    /**
     * Export to Excel
     */
    protected function exportExcel($data, ?array $columns)
    {
        $export = new BranchesExport($data, $columns);
        $filename = (new ExportService('branches'))->generateFilename('xlsx');

        return Excel::download($export, $filename);
    }

    /**
     * Export to PDF
     */
    protected function exportPdf($data, ?array $columns)
    {
        $pdfService = new PdfExportService('branches');

        if ($columns) {
            $pdfService->setColumns($columns);
        }

        // Use A3 paper size for branches to accommodate more columns
        $pdfService->setPaperSize('a3');
        $pdfService->setOrientation('landscape');

        $pdf = $pdfService->generate($data, 'Branches Report');
        $filename = (new ExportService('branches'))->generateFilename('pdf');

        return $pdf->download($filename);
    }

    /**
     * Export to CSV
     */
    protected function exportCsv($data, ?array $columns)
    {
        $csvService = new CsvExportService('branches');

        if ($columns) {
            $csvService->setColumns($columns);
        }

        $filename = (new ExportService('branches'))->generateFilename('csv');

        return $csvService->generate($data, $filename);
    }
}
