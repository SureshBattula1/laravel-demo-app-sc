<?php

namespace App\Http\Controllers\CompanyPortal;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\BranchClassSeedService;
use App\Services\BranchFeatureService;
use App\Services\BranchGradeService;
use App\Services\CompanyAcademicYearService;
use App\Services\SchoolAccountAccessService;
use App\Services\SchoolGradeService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SchoolController extends Controller
{
    /**
     * List schools for current company admin
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user();

            if (! $user || $user->user_type !== 'CompanyAdmin') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                ], 401);
            }

            $query = School::with(['company', 'mainBranch'])
                ->withCount(['branches', 'activeBranches']);
            $this->scopeSchoolsToCompanyAdmin($query, $user);

            if ($request->has('company_id') && $request->company_id) {
                $query->where('company_id', $request->company_id);
            }

            // Filtering
            if ($request->has('status')) {
                $query->where('status', $request->status);
            }

            if ($request->has('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            }

            // Sorting
            $sortBy = $request->get('sort_by', 'created_at');
            $sortOrder = $request->get('sort_order', 'desc');
            $query->orderBy($sortBy, $sortOrder);

            // Pagination
            $perPage = $request->get('per_page', 15);
            $schools = $query->paginate($perPage);

            // Add student and teacher counts to each school
            $schoolsData = $schools->getCollection()->map(function ($school) {
                $school->branches_count = $school->branches_count ?? 0;
                $school->active_branches_count = $school->active_branches_count ?? 0;

                // Get total students and teachers from branches in this school
                $branchIds = DB::table('branches')
                    ->where('school_id', $school->id)
                    ->pluck('id');

                $school->total_students = DB::table('users')
                    ->whereIn('branch_id', $branchIds)
                    ->where('role', 'Student')
                    ->where('is_active', true)
                    ->count();

                $school->total_teachers = DB::table('users')
                    ->whereIn('branch_id', $branchIds)
                    ->where('role', 'Teacher')
                    ->where('is_active', true)
                    ->count();

                return $school;
            });

            return response()->json([
                'success' => true,
                'data' => $schoolsData->values()->all(),
                'meta' => [
                    'current_page' => $schools->currentPage(),
                    'last_page' => $schools->lastPage(),
                    'per_page' => $schools->perPage(),
                    'total' => $schools->total(),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('School list error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch schools',
            ], 500);
        }
    }

    /**
     * Export schools, honoring selected table ids when present.
     */
    public function export(Request $request)
    {
        $user = $request->user();

        if (! $user || $user->user_type !== 'CompanyAdmin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'format' => 'required|in:excel,pdf,csv',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $query = School::with(['company', 'mainBranch']);
        $this->scopeSchoolsToCompanyAdmin($query, $request->user());

        if ($request->has('company_id') && $request->company_id) {
            $query->where('company_id', $request->company_id);
        }

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $schools = $query->orderBy('created_at', 'desc')->get()->map(function ($school) {
            return [
                'id' => $school->id,
                'name' => $school->name,
                'code' => $school->code,
                'company_name' => $school->company->name ?? '',
                'status' => $school->status,
                'created_at' => $school->created_at,
            ];
        });

        return \App\Support\GenericListExport::download(
            $schools,
            $request,
            'schools',
            [
                'name' => 'School',
                'code' => 'Code',
                'company_name' => 'Company',
                'status' => 'Status',
                'created_at' => 'Created At',
            ],
            'Schools Report'
        );
    }

    /**
     * Get school details
     */
    public function show(Request $request, $id)
    {
        try {
            $school = $this->findSchoolForPortalUser($request, $id);
            $school->load(['company', 'mainBranch', 'branches']);

            $schoolData = $this->formatSchoolPayload($school);

            return response()->json([
                'success' => true,
                'data' => $schoolData,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'School not found',
            ], 404);
        }
    }

    /**
     * Create new school
     */
    public function store(Request $request)
    {
        try {
            $user = $request->user();

            if (! $user || $user->user_type !== 'CompanyAdmin') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                ], 401);
            }

            $validator = Validator::make($request->all(), [
                // Company selection (for multi-company management)
                'company_id' => 'required|exists:companies,id',

                // School fields
                'name' => 'required|string|max:255',
                'code' => 'required|string|max:50|unique:schools,code',
                'status' => 'sometimes|in:Active,Inactive,Suspended,UnderConstruction',

                // Branch fields (required when creating school)
                'branch' => 'required|array',
                'branch.name' => 'required|string|max:255',
                'branch.code' => 'required|string|max:50|unique:branches,code',
                'branch.address' => 'required|string|max:500',
                'branch.city' => 'required|string|max:100',
                'branch.state' => 'required|string|max:100',
                'branch.country' => 'required|string|max:100',
                'branch.pincode' => 'required|string|max:10',
                'branch.phone' => 'required|string|max:20|unique:branches,phone',
                'branch.email' => 'required|email|max:255|unique:branches,email',
                'branch.website' => 'nullable|url|max:255',
                'branch.principal_name' => 'required|string|max:255',
                'branch.principal_contact' => 'required|string|max:20',
                'branch.principal_email' => 'required|email|max:255|unique:users,email',
                'branch.branch_admin_password' => 'required|string|min:8',

                // SuperAdmin user fields (required when creating school)
                'admin_user' => 'required|array',
                'admin_user.first_name' => 'required|string|max:255',
                'admin_user.last_name' => 'required|string|max:255',
                'admin_user.email' => 'required|email|max:255|unique:users,email',
                'admin_user.password' => 'required|string|min:8',
                'admin_user.phone' => 'nullable|string|max:20',
            ]);

            $validator->after(function ($v) use ($request) {
                $adminEmail = strtolower(trim((string) data_get($request->all(), 'admin_user.email', '')));
                $principalEmail = strtolower(trim((string) data_get($request->all(), 'branch.principal_email', '')));
                if ($adminEmail !== '' && $principalEmail !== '' && $adminEmail === $principalEmail) {
                    $v->errors()->add('branch.principal_email', 'Branch Admin email must be different from Super Admin email.');
                }
            });

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            // Determine company for the new school (selected in UI)
            $companyId = $request->company_id;

            // Create school
            $school = School::create([
                'company_id' => $companyId,
                'name' => $request->name,
                'code' => $request->code,
                'status' => $request->status ?? 'Active',
                'settings' => $request->settings ?? [],
            ]);

            // Ensure default grades exist for this school (1..12)
            app(SchoolGradeService::class)->ensureDefaults((int) $school->id);

            // Company current academic year (reuse or create Indian FY)
            app(CompanyAcademicYearService::class)->ensureCurrentIndianYear((int) $companyId);

            // Create main branch for the school
            $branchData = $request->branch;
            $branchAdminPassword = $branchData['branch_admin_password'];
            $branch = Branch::create([
                'name' => $branchData['name'],
                'code' => strtoupper($branchData['code']),
                'school_id' => $school->id,
                'branch_type' => 'School',
                'address' => $branchData['address'],
                'city' => $branchData['city'],
                'state' => $branchData['state'],
                'country' => $branchData['country'],
                'pincode' => $branchData['pincode'],
                'phone' => $branchData['phone'],
                'email' => $branchData['email'],
                'website' => $branchData['website'] ?? null,
                'principal_name' => $branchData['principal_name'],
                'principal_contact' => $branchData['principal_contact'],
                'principal_email' => $branchData['principal_email'],
                'is_main_branch' => true,
                'status' => 'Active',
                'is_active' => true,
                'current_enrollment' => 0,
            ]);

            // Update school with main branch ID
            $school->update(['main_branch_id' => $branch->id]);
            $school->refresh();

            // Ensure branch default grades exist (same as when creating branches via BranchController)
            app(BranchGradeService::class)->ensureDefaults((int) $branch->id);

            // Seed default classes for the current academic year
            app(BranchClassSeedService::class)->ensureDefaultsForBranch((int) $branch->id);

            if (is_array($request->input('features'))) {
                app(BranchFeatureService::class)->mergeFeatures($branch, $request->input('features'));
            }

            // Create SuperAdmin for the school (always SuperAdmin from company portal)
            $adminData = $request->admin_user;
            $adminUser = User::createExplicit([
                'first_name' => $adminData['first_name'],
                'last_name' => $adminData['last_name'],
                'email' => $adminData['email'],
                'password' => Hash::make($adminData['password']),
                'phone' => $adminData['phone'] ?? null,
                'role' => 'SuperAdmin',
                'user_type' => 'SchoolUser',
                'branch_id' => $branch->id,
                'company_id' => $companyId,
                'is_active' => true,
            ]);
            $this->attachSchoolRole($adminUser, 'super-admin', null, 'SuperAdmin');

            // Create BranchAdmin from principal name/email + password
            [$branchFirstName, $branchLastName] = $this->splitPersonName($branch->principal_name);
            $branchAdmin = User::createExplicit([
                'first_name' => $branchFirstName,
                'last_name' => $branchLastName,
                'email' => $branch->principal_email,
                'password' => Hash::make($branchAdminPassword),
                'phone' => $branch->principal_contact,
                'role' => 'BranchAdmin',
                'user_type' => 'SchoolUser',
                'branch_id' => $branch->id,
                'company_id' => $companyId,
                'is_active' => true,
            ]);
            $this->attachSchoolRole($branchAdmin, 'branch-admin', (int) $branch->id, 'BranchAdmin');

            DB::commit();

            Log::info('School created', [
                'school_id' => $school->id,
                'company_id' => $user->company_id,
                'created_by' => $user->id,
                'branch_id' => $branch->id,
                'admin_user_id' => $adminUser->id,
                'branch_admin_id' => $branchAdmin->id,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'School created successfully with main branch, Super Admin, and Branch Admin',
                'data' => $school->load(['company', 'mainBranch']),
                'branch' => $branch,
                'admin_user' => $this->formatAdminUser($adminUser),
                'branch_admin' => $this->formatAdminUser($branchAdmin),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('School creation error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create school',
            ], 500);
        }
    }

    /**
     * Update school
     */
    public function update(Request $request, $id)
    {
        try {
            $user = $request->user();

            $school = $this->findSchoolForPortalUser($request, $id);

            $mainBranchId = $school->main_branch_id;
            $superAdmin = $this->findMainBranchUser($mainBranchId, 'SuperAdmin');
            $branchAdmin = $this->findMainBranchUser($mainBranchId, 'BranchAdmin');

            $validator = Validator::make($request->all(), [
                'name' => 'sometimes|required|string|max:255',
                'code' => 'sometimes|required|string|max:50|unique:schools,code,'.$id,
                'status' => 'sometimes|in:Active,Inactive,Suspended,UnderConstruction',
                'settings' => 'sometimes|array',

                // Branch fields (optional for updates)
                'branch' => 'sometimes|array',
                'branch.name' => 'sometimes|string|max:255',
                'branch.code' => 'sometimes|string|max:50',
                'branch.address' => 'sometimes|string|max:500',
                'branch.city' => 'sometimes|string|max:100',
                'branch.state' => 'sometimes|string|max:100',
                'branch.country' => 'sometimes|string|max:100',
                'branch.pincode' => 'sometimes|string|max:10',
                'branch.phone' => 'sometimes|string|max:20|unique:branches,phone,'.($mainBranchId ?? 'NULL'),
                'branch.email' => 'sometimes|email|max:255|unique:branches,email,'.($mainBranchId ?? 'NULL'),
                'branch.website' => 'nullable|url|max:255',
                'branch.principal_name' => 'sometimes|string|max:255',
                'branch.principal_contact' => 'sometimes|string|max:20',
                'branch.principal_email' => 'sometimes|email|max:255|unique:users,email,'.($branchAdmin?->id ?? 'NULL'),
                'branch.branch_admin_password' => 'sometimes|nullable|string|min:8',

                // SuperAdmin fields (optional for updates)
                'admin_user' => 'sometimes|array',
                'admin_user.first_name' => 'sometimes|string|max:255',
                'admin_user.last_name' => 'sometimes|string|max:255',
                'admin_user.email' => 'sometimes|email|max:255|unique:users,email,'.($superAdmin?->id ?? 'NULL'),
                'admin_user.password' => 'sometimes|nullable|string|min:8',
                'admin_user.phone' => 'nullable|string|max:20',
            ]);

            $validator->after(function ($v) use ($request, $superAdmin) {
                $adminEmail = strtolower(trim((string) data_get($request->all(), 'admin_user.email', $superAdmin?->email ?? '')));
                $principalEmail = strtolower(trim((string) data_get($request->all(), 'branch.principal_email', '')));
                if ($adminEmail !== '' && $principalEmail !== '' && $adminEmail === $principalEmail) {
                    $v->errors()->add('branch.principal_email', 'Branch Admin email must be different from Super Admin email.');
                }
            });

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            // Update school basic info
            $school->update($request->only(['name', 'code', 'status', 'settings']));

            // Update main branch if branch data is provided
            if ($request->has('branch') && $school->main_branch_id) {
                $branchData = $request->branch;
                $mainBranch = Branch::where('id', $school->main_branch_id)
                    ->where('school_id', $school->id)
                    ->first();

                if ($mainBranch) {
                    $mainBranch->update([
                        'name' => $branchData['name'] ?? $mainBranch->name,
                        'code' => $branchData['code'] ?? $mainBranch->code,
                        'address' => $branchData['address'] ?? $mainBranch->address,
                        'city' => $branchData['city'] ?? $mainBranch->city,
                        'state' => $branchData['state'] ?? $mainBranch->state,
                        'country' => $branchData['country'] ?? $mainBranch->country,
                        'pincode' => $branchData['pincode'] ?? $mainBranch->pincode,
                        'phone' => $branchData['phone'] ?? $mainBranch->phone,
                        'email' => $branchData['email'] ?? $mainBranch->email,
                        'website' => $branchData['website'] ?? $mainBranch->website,
                        'principal_name' => $branchData['principal_name'] ?? $mainBranch->principal_name,
                        'principal_contact' => $branchData['principal_contact'] ?? $mainBranch->principal_contact,
                        'principal_email' => $branchData['principal_email'] ?? $mainBranch->principal_email,
                    ]);

                    $this->syncMainBranchAdmin($school, $mainBranch, $branchData['branch_admin_password'] ?? null);
                }
            }

            if (is_array($request->input('features')) && $school->main_branch_id) {
                $featureBranch = Branch::where('id', $school->main_branch_id)
                    ->where('school_id', $school->id)
                    ->first();
                if ($featureBranch) {
                    app(BranchFeatureService::class)->mergeFeatures($featureBranch, $request->input('features'));
                }
            }

            // Update SuperAdmin only from admin_user (never mix with BranchAdmin)
            if ($request->has('admin_user') && $school->main_branch_id) {
                $adminData = $request->admin_user;
                $adminUser = $this->findMainBranchUser($school->main_branch_id, 'SuperAdmin');

                if ($adminUser) {
                    $updateData = [
                        'first_name' => $adminData['first_name'] ?? $adminUser->first_name,
                        'last_name' => $adminData['last_name'] ?? $adminUser->last_name,
                        'email' => $adminData['email'] ?? $adminUser->email,
                        'phone' => $adminData['phone'] ?? $adminUser->phone,
                        'role' => 'SuperAdmin',
                    ];

                    if (! empty($adminData['password'])) {
                        $updateData['password'] = Hash::make($adminData['password']);
                    }

                    $adminUser->update($updateData);
                }
            }

            DB::commit();

            Log::info('School updated', ['school_id' => $school->id, 'updated_by' => $user->id]);

            $school->refresh();

            return response()->json([
                'success' => true,
                'message' => 'School updated successfully',
                'data' => $this->formatSchoolPayload($school),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('School update error', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to update school',
            ], 500);
        }
    }

    /**
     * Activate school
     */
    public function activate(Request $request, $id)
    {
        try {
            $user = $request->user();

            $school = School::where('company_id', $user->company_id)->findOrFail($id);

            if ($school->status === 'Active') {
                return response()->json([
                    'success' => false,
                    'message' => 'School is already active',
                ], 422);
            }

            DB::beginTransaction();

            $school->activate();

            DB::commit();

            Log::info('School activated', ['school_id' => $school->id, 'activated_by' => $user->id]);

            return response()->json([
                'success' => true,
                'message' => 'School activated successfully',
                'data' => $school->fresh(),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('School activation error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to activate school',
            ], 500);
        }
    }

    /**
     * Deactivate school
     */
    public function deactivate(Request $request, $id)
    {
        try {
            $user = $request->user();

            $school = School::where('company_id', $user->company_id)->findOrFail($id);

            if ($school->status === 'Inactive') {
                return response()->json([
                    'success' => false,
                    'message' => 'School is already inactive',
                ], 422);
            }

            DB::beginTransaction();

            $school->deactivate();

            DB::commit();

            Log::info('School deactivated', ['school_id' => $school->id, 'deactivated_by' => $user->id]);

            return response()->json([
                'success' => true,
                'message' => 'School deactivated successfully',
                'data' => $school->fresh(),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('School deactivation error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to deactivate school',
            ], 500);
        }
    }

    /**
     * Delete school
     */
    public function destroy(Request $request, $id)
    {
        try {
            $user = $request->user();

            $school = School::where('company_id', $user->company_id)->findOrFail($id);

            // Check if school has branches
            if ($school->branches()->count() > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete school with branches. Please delete or transfer branches first.',
                ], 422);
            }

            DB::beginTransaction();

            $school->delete();

            DB::commit();

            Log::info('School deleted', ['school_id' => $id, 'deleted_by' => $user->id]);

            return response()->json([
                'success' => true,
                'message' => 'School deleted successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('School deletion error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete school',
            ], 500);
        }
    }

    /**
     * Get school statistics
     */
    public function statistics(Request $request, $id)
    {
        try {
            $user = $request->user();

            $school = School::where('company_id', $user->company_id)->findOrFail($id);

            $stats = [
                'total_branches' => $school->branches()->count(),
                'active_branches' => $school->activeBranches()->count(),
                'total_students' => $school->students()->count(),
                'total_teachers' => $school->teachers()->count(),
                'status' => $school->status,
            ];

            return response()->json([
                'success' => true,
                'data' => $stats,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch statistics',
            ], 500);
        }
    }

    /**
     * Get users from a school
     * Returns users from all branches in the school, prioritizing BranchAdmin role
     */
    public function getSchoolUsers(Request $request, $id)
    {
        try {
            $user = $request->user();

            if (! $user || $user->user_type !== 'CompanyAdmin') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                ], 401);
            }

            $school = $this->findSchoolForPortalUser($request, $id);

            // Get all branch IDs for this school
            $branchIds = Branch::where('school_id', $school->id)->pluck('id');

            // Include inactive users so Access School can show deactivated accounts
            $baseConditions = [
                ['user_type', '!=', 'CompanyAdmin'],
            ];

            // Filter by role if provided
            $rolesToInclude = [];
            if ($request->has('role') && $request->role !== 'All' && $request->role !== '' && $request->role !== null) {
                $rolesToInclude = [$request->role];
            } else {
                // When no role filter or "All" is selected, include all relevant roles
                $rolesToInclude = ['BranchAdmin', 'SuperAdmin', 'Admin', 'Staff', 'Teacher'];
            }

            // Get users from branches - this is the primary source
            // Users whose branch belongs to the school
            $usersFromBranches = collect();
            if ($branchIds->isNotEmpty()) {
                $usersFromBranches = User::with(['branch.school'])
                    ->where($baseConditions)
                    ->whereNotNull('role')
                    ->whereIn('branch_id', $branchIds)
                    ->whereIn('role', $rolesToInclude)
                    ->get();

                // Also get users that might not have company_id set but belong to school branches
                // This handles legacy data or users created before company_id was added
                $usersWithoutCompany = User::with(['branch.school'])
                    ->where('user_type', '!=', 'CompanyAdmin')
                    ->whereNotNull('role')
                    ->whereNull('company_id') // Users without company_id
                    ->whereIn('branch_id', $branchIds)
                    ->whereIn('role', $rolesToInclude)
                    ->get();

                $usersFromBranches = $usersFromBranches->merge($usersWithoutCompany);
            }

            // Get admin users from company (may not have branch_id or have branch_id in school)
            // Also get Staff users
            // Only get SuperAdmin, BranchAdmin, and Staff from company level
            $adminUsers = collect();
            $adminRolesToGet = array_intersect(['SuperAdmin', 'Admin', 'Staff'], $rolesToInclude);
            if (! empty($adminRolesToGet)) {
                // First try with company_id
                $adminUsers = User::with(['branch.school'])
                    ->where($baseConditions)
                    ->whereNotNull('role')
                    ->where('company_id', $school->company_id)
                    ->whereIn('role', $adminRolesToGet)
                    ->where(function ($q) use ($branchIds) {
                        $q->whereNull('branch_id');
                        if ($branchIds->isNotEmpty()) {
                            $q->orWhereIn('branch_id', $branchIds);
                        }
                    })
                    ->get();

                // Also get admin users that might not have company_id set but belong to school branches
                // This handles legacy data
                if ($branchIds->isNotEmpty()) {
                    $adminUsersWithoutCompany = User::with(['branch.school'])
                        ->where('user_type', '!=', 'CompanyAdmin')
                        ->whereNotNull('role')
                        ->whereNull('company_id') // Users without company_id
                        ->whereIn('branch_id', $branchIds)
                        ->whereIn('role', $adminRolesToGet)
                        ->get();

                    $adminUsers = $adminUsers->merge($adminUsersWithoutCompany);
                }
            }

            // Merge and deduplicate users
            $users = $usersFromBranches->merge($adminUsers)->unique('id');

            // Sort: BranchAdmin first, then Admin, then Staff, then others
            $sortedUsers = $users->sortBy(function ($user) {
                if ($user->role === 'BranchAdmin') {
                    return 0;
                } elseif ($user->role === 'SuperAdmin' || $user->role === 'Admin') {
                    return 1;
                } elseif ($user->role === 'Staff') {
                    return 2;
                } else {
                    return 3;
                }
            })->values();

            $accountAccess = app(SchoolAccountAccessService::class);

            // Format user data
            $usersData = $sortedUsers->map(function ($user) use ($accountAccess) {
                return [
                    'id' => $user->id,
                    'first_name' => $user->first_name,
                    'last_name' => $user->last_name,
                    'full_name' => $user->full_name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'role' => $user->role,
                    'branch_id' => $user->branch_id,
                    'branch' => $user->branch ? [
                        'id' => $user->branch->id,
                        'name' => $user->branch->name,
                        'code' => $user->branch->code,
                        'is_active' => $user->branch->is_active,
                        'status' => $user->branch->status,
                    ] : null,
                    'avatar' => $user->avatar,
                    'is_active' => $user->is_active,
                    'is_deactivated' => $accountAccess->isBlocked($user),
                    'last_login' => $user->last_login,
                    'created_at' => $user->created_at,
                    'updated_at' => $user->updated_at,
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $usersData->all(),
                'school_status' => $school->status,
                'roles_found' => $adminRolesToGet,
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'School not found or you do not have access to it.',
            ], 404);
        } catch (\Exception $e) {
            Log::error('Get school users error', [
                'error' => $e->getMessage(),
                'school_id' => $id,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch school users',
            ], 500);
        }
    }

    public function moduleCatalog(Request $request)
    {
        $user = $request->user();
        if (! $user || $user->user_type !== 'CompanyAdmin') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 401);
        }

        return response()->json([
            'success' => true,
            'data' => app(BranchFeatureService::class)->catalogWithFlags(null),
        ]);
    }

    public function getBranchFeatures(Request $request, $schoolId, $branchId)
    {
        $user = $request->user();
        if (! $user || $user->user_type !== 'CompanyAdmin') {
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

        return response()->json([
            'success' => true,
            'data' => [
                'branch' => $branch->only(['id', 'name', 'code', 'school_id']),
                'modules' => app(BranchFeatureService::class)->catalogWithFlags($branch),
                'features' => app(BranchFeatureService::class)->enabledMap($branch),
            ],
        ]);
    }

    public function updateBranchFeatures(Request $request, $schoolId, $branchId)
    {
        $user = $request->user();
        if (! $user || $user->user_type !== 'CompanyAdmin') {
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

        $payload = $request->input('features', $request->all());
        if (! is_array($payload)) {
            return response()->json([
                'success' => false,
                'message' => 'Features payload must be an object of module flags',
            ], 422);
        }

        unset($payload['features']);
        $branch = app(BranchFeatureService::class)->mergeFeatures($branch, $payload);

        return response()->json([
            'success' => true,
            'message' => 'Branch feature access updated',
            'data' => [
                'branch' => $branch->only(['id', 'name', 'code', 'school_id']),
                'modules' => app(BranchFeatureService::class)->catalogWithFlags($branch),
                'features' => app(BranchFeatureService::class)->enabledMap($branch),
            ],
        ]);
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

    private function scopeSchoolsToCompanyAdmin($query, $user): void
    {
        if ($user && $user->user_type === 'CompanyAdmin' && $user->company_id) {
            $query->where('company_id', $user->company_id);
        }
    }

    private function findSchoolForPortalUser(Request $request, $id): School
    {
        $query = School::query();
        $this->scopeSchoolsToCompanyAdmin($query, $request->user());

        return $query->findOrFail($id);
    }

    private function formatSchoolPayload(School $school): array
    {
        $school->loadMissing(['company', 'mainBranch']);
        $schoolData = $school->toArray();
        if (isset($schoolData['mainBranch']) && ! isset($schoolData['main_branch'])) {
            $schoolData['main_branch'] = $schoolData['mainBranch'];
        }

        $superAdmin = $this->findMainBranchUser($school->main_branch_id, 'SuperAdmin');
        $branchAdmin = $this->findMainBranchUser($school->main_branch_id, 'BranchAdmin');

        if ($superAdmin) {
            $schoolData['admin_user'] = $this->formatAdminUser($superAdmin);
        }
        if ($branchAdmin) {
            $schoolData['branch_admin'] = $this->formatAdminUser($branchAdmin);
        }

        return $schoolData;
    }

    private function formatAdminUser(User $user): array
    {
        return [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'name' => $user->full_name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role,
        ];
    }

    private function findMainBranchUser(?int $branchId, string $role): ?User
    {
        if (! $branchId) {
            return null;
        }

        return User::query()
            ->where('branch_id', $branchId)
            ->where('role', $role)
            ->where('is_active', true)
            ->first();
    }

    private function attachSchoolRole(User $user, string $roleSlug, ?int $branchId, string $fallbackRole): void
    {
        $role = Role::findBySlug($roleSlug);
        if ($role) {
            $user->roles()->attach($role->id, [
                'is_primary' => true,
                'branch_id' => $branchId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        Log::warning('Role not found when creating school user', [
            'role_slug' => $roleSlug,
            'user_id' => $user->id,
            'user_role' => $fallbackRole,
        ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitPersonName(?string $name): array
    {
        $parts = preg_split('/\s+/', trim((string) $name), 2) ?: [];

        return [
            $parts[0] ?? (string) $name,
            $parts[1] ?? '',
        ];
    }

    private function syncMainBranchAdmin(School $school, Branch $mainBranch, ?string $password): void
    {
        $branchAdmin = $this->findMainBranchUser($school->main_branch_id, 'BranchAdmin');
        [$firstName, $lastName] = $this->splitPersonName($mainBranch->principal_name);

        if ($branchAdmin) {
            $updateData = [
                'first_name' => $firstName ?: $branchAdmin->first_name,
                'last_name' => $lastName !== '' ? $lastName : $branchAdmin->last_name,
                'email' => $mainBranch->principal_email ?: $branchAdmin->email,
                'phone' => $mainBranch->principal_contact ?: $branchAdmin->phone,
                'role' => 'BranchAdmin',
            ];
            if (! empty($password)) {
                $updateData['password'] = Hash::make($password);
            }
            $branchAdmin->update($updateData);

            return;
        }

        if (empty($password) || empty($mainBranch->principal_email) || empty($mainBranch->principal_name)) {
            return;
        }

        $created = User::createExplicit([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $mainBranch->principal_email,
            'password' => Hash::make($password),
            'phone' => $mainBranch->principal_contact,
            'role' => 'BranchAdmin',
            'user_type' => 'SchoolUser',
            'branch_id' => $mainBranch->id,
            'company_id' => $school->company_id,
            'is_active' => true,
        ]);
        $this->attachSchoolRole($created, 'branch-admin', (int) $mainBranch->id, 'BranchAdmin');
    }
}
