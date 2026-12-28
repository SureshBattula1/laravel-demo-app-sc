<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Company id for the authenticated user (Company Portal / school SuperAdmin context).
     */
    protected function getCurrentCompanyId(Request $request): ?int
    {
        return app(\App\Services\TenantContext::class)->currentCompanyId();
    }

    /**
     * Scope a users query to the actor's current school (or accessible branches).
     * Never expands to other schools in the same company.
     * Platform SuperAdmin (unrestricted branches) is unfiltered.
     */
    protected function applyUserTenantFilter($query, Request $request)
    {
        $actor = $request->user();
        $branches = $this->getAccessibleBranchIds($request);

        if ($branches === 'all') {
            return $query;
        }

        $scopeBranchIds = is_array($branches) ? array_map('intval', $branches) : [];
        $schoolId = $this->getCurrentSchoolId($request);
        if ($schoolId) {
            $schoolBranches = $this->getBranchIdsForSchool((int) $schoolId);
            $scopeBranchIds = ! empty($scopeBranchIds)
                ? array_values(array_intersect($scopeBranchIds, $schoolBranches))
                : [];
        }

        return $query->where(function ($q) use ($scopeBranchIds, $actor) {
            if (! empty($scopeBranchIds)) {
                $q->whereIn('branch_id', $scopeBranchIds);
            } else {
                $q->whereRaw('1 = 0');
            }
            if ($actor) {
                $q->orWhere('id', $actor->id);
            }
        });
    }

    /**
     * Map users.role enum values to roles.name rows.
     */
    protected function userRoleEnumToName(?string $enum): ?string
    {
        if (! $enum) {
            return null;
        }

        return match ($enum) {
            'SuperAdmin' => 'Super Admin',
            'BranchAdmin' => 'Branch Admin',
            'Teacher' => 'Teacher',
            'Staff' => 'Staff',
            'Accountant' => 'Accountant',
            'Student' => 'Student',
            'Parent' => 'Parent',
            default => $enum,
        };
    }

    /**
     * Numeric roles.level for a user (1 = Super Admin … 5 = Student).
     */
    protected function getRoleLevelForUser($user): ?int
    {
        $name = $this->userRoleEnumToName($user->role ?? null);
        if (! $name) {
            return null;
        }

        $level = \Illuminate\Support\Facades\DB::table('roles')->where('name', $name)->value('level');

        return $level !== null ? (int) $level : null;
    }

    /**
     * users.role enum values the actor may list or assign (same or lower authority).
     */
    protected function getManageableRoleEnums(Request $request): array
    {
        $actorLevel = $this->getRoleLevelForUser($request->user());
        if ($actorLevel === null) {
            return [];
        }

        $enumToName = [
            'SuperAdmin' => 'Super Admin',
            'BranchAdmin' => 'Branch Admin',
            'Teacher' => 'Teacher',
            'Staff' => 'Staff',
            'Accountant' => 'Accountant',
            'Student' => 'Student',
            'Parent' => 'Parent',
        ];

        $levelsByName = \Illuminate\Support\Facades\DB::table('roles')->pluck('level', 'name');
        $allowed = [];

        foreach ($enumToName as $enum => $name) {
            $level = $levelsByName[$name] ?? null;
            if ($level !== null && (int) $level >= $actorLevel) {
                $allowed[] = $enum;
            }
        }

        return $allowed;
    }

    /**
     * Company-portal accounts never appear in school Settings → Users.
     */
    protected function schoolSettingsUserTypes(): array
    {
        return ['SchoolUser', 'Teacher', 'Student', 'Staff', 'Parent', 'Accountant', 'Driver'];
    }

    /**
     * Keep only the actor plus same-or-lower school users.
     * Platform SuperAdmin (unrestricted branches) is left unfiltered.
     */
    protected function applyManageableUserFilter($query, Request $request)
    {
        $actor = $request->user();
        if (! $actor) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->getAccessibleBranchIds($request) === 'all') {
            return $query;
        }

        $allowedRoles = $this->getManageableRoleEnums($request);
        $schoolTypes = $this->schoolSettingsUserTypes();

        return $query->where(function ($q) use ($actor, $allowedRoles, $schoolTypes) {
            $q->where(function ($inner) use ($allowedRoles, $schoolTypes) {
                if (! empty($allowedRoles)) {
                    $inner->whereIn('role', $allowedRoles);
                } else {
                    $inner->whereRaw('1 = 0');
                }
                $inner->where(function ($typeQ) use ($schoolTypes) {
                    $typeQ->whereNull('user_type')
                        ->orWhereIn('user_type', $schoolTypes);
                });
            })->orWhere('id', $actor->id);
        });
    }

    /**
     * Whether the actor may assign this roles-table row to another user.
     */
    protected function canAssignRole(Request $request, $role): bool
    {
        if (! $role) {
            return false;
        }

        if ($this->getAccessibleBranchIds($request) === 'all') {
            return true;
        }

        $actorLevel = $this->getRoleLevelForUser($request->user());
        if ($actorLevel === null || ! isset($role->level)) {
            return false;
        }

        return (int) $role->level >= $actorLevel;
    }

    /**
     * Whether the actor may view/manage the target user record.
     */
    protected function canAccessManagedUser(Request $request, $targetUser): bool
    {
        $actor = $request->user();
        if (! $actor || ! $targetUser) {
            return false;
        }

        if ((int) $actor->id === (int) $targetUser->id) {
            return true;
        }

        $branches = $this->getAccessibleBranchIds($request);
        if ($branches === 'all') {
            return true;
        }

        $schoolId = $this->getCurrentSchoolId($request);
        if ($schoolId) {
            $targetSchoolId = $this->getSchoolIdForBranch($targetUser->branch_id ?? null);
            if ($targetSchoolId !== (int) $schoolId) {
                return false;
            }
        } else {
            $sameBranch = ! empty($targetUser->branch_id) && is_array($branches)
                && in_array((int) $targetUser->branch_id, array_map('intval', $branches), true);
            if (! $sameBranch) {
                return false;
            }
        }

        $targetType = $targetUser->user_type ?? null;
        if (in_array($targetType, ['CompanyAdmin', 'SupportStaff', 'Admin'], true)) {
            return false;
        }

        $actorLevel = $this->getRoleLevelForUser($actor);
        $targetLevel = $this->getRoleLevelForUser($targetUser);
        if ($actorLevel === null || $targetLevel === null) {
            return false;
        }

        return $targetLevel >= $actorLevel;
    }

    /**
     * Scope academic years to the actor's company. Platform admins (no company) see all.
     */
    protected function applyAcademicYearTenantFilter($query, Request $request)
    {
        $companyId = $this->getCurrentCompanyId($request);
        if ($companyId) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        return $query;
    }

    /**
     * Resolve [academic_year_id, academic_year_name] from the request or AcademicYearContext.
     *
     * Priority:
     * 1) Explicit academic_year_id in query/body
     * 2) Explicit academic_year (string name) in query/body
     * 3) Request attribute / AcademicYearContext (X-Academic-Year-Id header or default is_current)
     *
     * @return array{0: ?int, 1: ?string}
     */
    protected function resolveAcademicYearFromRequest(Request $request): array
    {
        $companyId = $this->getCurrentCompanyId($request);

        if ($request->filled('academic_year_id')) {
            $id = (int) $request->input('academic_year_id');
            $year = \App\Models\AcademicYear::query()
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->find($id);
            if ($year) {
                return [(int) $year->id, $year->name];
            }
        }

        if ($request->filled('academic_year')) {
            $name = trim((string) $request->input('academic_year'));
            $year = \App\Models\AcademicYear::query()
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->where('name', $name)
                ->first();
            if ($year) {
                return [(int) $year->id, $year->name];
            }

            return [null, $name];
        }

        $contextModel = app(\App\Services\AcademicYearContext::class)->model(false);
        if ($contextModel) {
            return [(int) $contextModel->id, $contextModel->name];
        }

        $attrId = $request->attributes->get('academic_year_id');
        if ($attrId) {
            $year = \App\Models\AcademicYear::find((int) $attrId);
            if ($year) {
                return [(int) $year->id, $year->name];
            }
        }

        return [null, null];
    }

    /**
     * Fee reads for one student. Accountants and admins use fees.view.
     * A student may read only their own record. Everyone else is denied.
     */
    protected function deniesStudentFeeRead(Request $request, $student): bool
    {
        $user = $request->user();
        if (! $user || ! $student) {
            return true;
        }

        if ($user->hasPermission('fees.view')) {
            return false;
        }

        $isStudent = $user->role === 'Student' || $user->user_type === 'Student';
        if ($isStudent && (int) $user->id === (int) $student->user_id) {
            return false;
        }

        return true;
    }

    /**
     * Resolve a student for fee reads. The route id is the student's user id.
     * Fall back to students.id only when that number is not itself a user id,
     * so a missing own record cannot be mistaken for another student's primary key.
     */
    protected function findStudentForFeeRead($studentId)
    {
        $student = \App\Models\Student::where('user_id', $studentId)->first();
        if ($student) {
            return $student;
        }

        $userExists = \Illuminate\Support\Facades\DB::table('users')->where('id', $studentId)->exists();
        if ($userExists) {
            return null;
        }

        return \App\Models\Student::find($studentId);
    }

    protected function studentFeeReadDeniedResponse()
    {
        return response()->json([
            'success' => false,
            'message' => 'You do not have permission to perform this action',
        ], 403);
    }

    protected function isStudentUser($user): bool
    {
        if (! $user) {
            return false;
        }

        return strcasecmp((string) $user->role, 'Student') === 0
            || strcasecmp((string) ($user->user_type ?? ''), 'Student') === 0;
    }

    /**
     * Staff need student_attendance.view. A student may read only their own attendance.
     */
    protected function deniesStudentAttendanceRead(Request $request, $ownerUserId): bool
    {
        $user = $request->user();
        if (! $user) {
            return true;
        }

        if ($user->hasPermission('student_attendance.view')) {
            return $this->studentIsReadingSomeoneElse($request, $ownerUserId);
        }

        return ! ($this->isStudentUser($user) && (int) $user->id === (int) $ownerUserId);
    }

    /**
     * Staff need exams.view. A student may read only their own exam records.
     */
    protected function deniesStudentExamRead(Request $request, $ownerUserId = null): bool
    {
        $user = $request->user();
        if (! $user) {
            return true;
        }

        if ($user->hasPermission('exams.view')) {
            return $ownerUserId !== null && $this->studentIsReadingSomeoneElse($request, $ownerUserId);
        }

        if (! $this->isStudentUser($user)) {
            return true;
        }

        if ($ownerUserId === null) {
            return false;
        }

        return (int) $user->id !== (int) $ownerUserId;
    }

    protected function studentRecordReadDeniedResponse()
    {
        return response()->json([
            'success' => false,
            'message' => 'You do not have permission to perform this action',
        ], 403);
    }

    /**
     * A student may read only their own user id. Office roles are unchanged.
     */
    protected function studentIsReadingSomeoneElse(Request $request, $ownerUserId): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }
        if (strcasecmp((string) $user->role, 'Student') === 0) {
            return (int) $user->id !== (int) $ownerUserId;
        }

        return false;
    }

    protected function otherStudentHiddenResponse()
    {
        return response()->json([
            'success' => false,
            'message' => 'Student not found',
        ], 404);
    }

    /**
     * Apply academic year filter to a query that has both academic_year_id and academic_year columns.
     * Matches academic_year_id OR legacy rows with null academic_year_id and matching academic_year name.
     */
    protected function applyAcademicYearScope($query, ?int $academicYearId, ?string $academicYearName, string $tablePrefix = ''): void
    {
        $idCol = $tablePrefix !== '' ? "{$tablePrefix}.academic_year_id" : 'academic_year_id';
        $nameCol = $tablePrefix !== '' ? "{$tablePrefix}.academic_year" : 'academic_year';

        if ($academicYearId && $academicYearName) {
            $query->where(function ($q) use ($idCol, $nameCol, $academicYearId, $academicYearName) {
                $q->where($idCol, $academicYearId)
                    ->orWhere(function ($legacy) use ($idCol, $nameCol, $academicYearName) {
                        $legacy->whereNull($idCol)->where($nameCol, $academicYearName);
                    });
            });
        } elseif ($academicYearId) {
            $query->where($idCol, $academicYearId);
        } elseif ($academicYearName) {
            $query->where($nameCol, $academicYearName);
        }
    }

    /**
     * Get current school ID from request
     */
    protected function getCurrentSchoolId(Request $request): ?int
    {
        // Delegates to TenantContext — the single source of truth for tenant scoping.
        return app(\App\Services\TenantContext::class)->currentSchoolId();
    }

    /**
     * Get branch IDs that belong to the given company (via schools).
     * Used so dashboard "all" shows only that company's branches.
     */
    protected function getBranchIdsForCompany(int $companyId): array
    {
        return \Illuminate\Support\Facades\DB::table('branches')
            ->join('schools', 'branches.school_id', '=', 'schools.id')
            ->where('schools.company_id', $companyId)
            ->whereNull('schools.deleted_at')
            ->whereNull('branches.deleted_at')
            ->where('branches.is_active', true)
            ->pluck('branches.id')
            ->toArray();
    }

    /**
     * Branch IDs belonging to one school.
     *
     * @return array<int>
     */
    protected function getBranchIdsForSchool(int $schoolId): array
    {
        return \Illuminate\Support\Facades\DB::table('branches')
            ->where('school_id', $schoolId)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->toArray();
    }

    /**
     * School id for a branch, or null if the branch is missing.
     */
    protected function getSchoolIdForBranch($branchId): ?int
    {
        if (empty($branchId)) {
            return null;
        }

        $schoolId = \Illuminate\Support\Facades\DB::table('branches')
            ->where('id', $branchId)
            ->whereNull('deleted_at')
            ->value('school_id');

        return $schoolId ? (int) $schoolId : null;
    }

    /**
     * Get accessible branch IDs for current user
     * Supports: SuperAdmin, Cross-Branch Permission, BranchAdmin, Regular Users
     * Now includes school-level filtering
     * ✅ OPTIMIZED: Reduced database queries and optimized permission checks
     *
     * @return array|string Returns 'all' for unrestricted access, or array of branch IDs
     */
    protected function getAccessibleBranchIds(Request $request): array|string
    {
        // Delegates to TenantContext — the single source of truth for tenant scoping.
        // (Equivalent to the previous inline logic; in an authenticated controller
        // route $request->user() is always present.)
        return app(\App\Services\TenantContext::class)->accessibleBranchIds();
    }

    /**
     * Apply school filter to query
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $schoolColumn  Default column name is 'school_id'
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function applySchoolFilter($query, Request $request, $schoolColumn = 'school_id')
    {
        $schoolId = $this->getCurrentSchoolId($request);

        if ($schoolId) {
            $query->where($schoolColumn, $schoolId);
        }

        return $query;
    }

    /**
     * Apply branch filter to query (now includes school context)
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $branchColumn  Default column name is 'branch_id'
     * @param  string|null  $schoolColumn  Optional school column for applySchoolFilter when branches='all'
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function applyBranchFilter($query, Request $request, $branchColumn = 'branch_id', $schoolColumn = null)
    {
        $accessibleBranches = $this->permissionScopedBranchIds($request);

        // SuperAdmin or users with cross-branch permission: no filter needed
        if ($accessibleBranches === 'all') {
            // But still apply school filter if in school context
            return $this->applySchoolFilter($query, $request, $schoolColumn ?? 'school_id');
        }

        // Apply branch filter
        if (! empty($accessibleBranches)) {
            $query->whereIn($branchColumn, $accessibleBranches);
        } else {
            // No accessible branches - return empty result
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    /**
     * Tenant-accessible campuses whose current route permission is enabled.
     *
     * @return array<int>|string
     */
    protected function permissionScopedBranchIds(Request $request): array|string
    {
        return app(\App\Services\BranchFeatureService::class)->enabledBranchIdsForRequest(
            $request,
            $this->getAccessibleBranchIds($request)
        );
    }

    /**
     * Campus IDs enabled for a specific permission slug, used by always-on dashboard widgets.
     *
     * @return list<int>
     */
    protected function enabledBranchIdsForPermission(Request $request, string $permissionSlug): array
    {
        $ids = app(\App\Services\BranchFeatureService::class)->enabledBranchIdsForRequest(
            $request,
            $this->getAccessibleBranchIds($request),
            [$permissionSlug],
            'all'
        );

        if ($ids === 'all') {
            return app(\App\Services\BranchFeatureService::class)->resolveAccessibleBranchIdList(
                $this->getAccessibleBranchIds($request),
                $request
            );
        }

        return $ids;
    }

    /**
     * Check if user can access specific branch
     */
    protected function canAccessBranch(Request $request, int $branchId): bool
    {
        $accessibleBranches = $this->getAccessibleBranchIds($request);

        $tenantAllowed = $accessibleBranches === 'all' || in_array($branchId, $accessibleBranches);
        if (! $tenantAllowed) {
            return false;
        }

        $user = $request->user();
        if ($user && in_array($user->role, ['Student', 'Parent', 'Driver'], true)) {
            return true;
        }

        return app(\App\Services\BranchFeatureService::class)->campusAllowsRequest($request, $branchId);
    }

    /**
     * Check if user can manage (edit/delete) in specific branch
     */
    /**
     * Staff with transport.edit may operate any accessible trip.
     * Drivers may operate only trips assigned to their driver profile.
     */
    protected function canOperateTrip(Request $request, $trip): bool
    {
        $user = $request->user();
        if (! $user || ! $trip) {
            return false;
        }

        if (strcasecmp((string) $user->role, 'Driver') === 0) {
            return $this->driverOwnsTrip($user, $trip);
        }

        return $user->hasPermission('transport.edit')
            && $this->canAccessBranch($request, (int) $trip->branch_id);
    }

    protected function driverOwnsTrip($user, $trip): bool
    {
        $driver = \App\Models\TransportDriver::query()->where('user_id', $user->id)->first();
        if (! $driver && ! empty($user->email)) {
            $driver = \App\Models\TransportDriver::query()->where('email', $user->email)->first();
        }
        if (! $driver) {
            return false;
        }

        $tripDriverId = $trip->transport_driver_id ?? $trip->driver_id ?? null;

        return $tripDriverId !== null && (int) $tripDriverId === (int) $driver->id;
    }

    protected function canManageBranch(Request $request, int $branchId): bool
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        // Check manage permission
        if ($user->canManageAllBranches()) {
            return $this->canAccessBranch($request, $branchId);
        }

        // Otherwise, check normal access
        return $this->canAccessBranch($request, $branchId);
    }

    /**
     * Get user's default branch for new records
     */
    protected function getDefaultBranchId(Request $request): ?int
    {
        $user = $request->user();

        // Users with cross-branch access don't have a default branch
        if ($user && $user->hasCrossBranchAccess()) {
            return null;
        }

        // Non-admins should use their branch
        if ($user && ! in_array($user->role, ['SuperAdmin', 'BranchAdmin'])) {
            return $user->branch_id;
        }

        return null;
    }

    /**
     * Get user's default school ID for new records
     */
    protected function getDefaultSchoolId(Request $request): ?int
    {
        return $this->getCurrentSchoolId($request);
    }

    /**
     * Standard 403 for a branch a user may not access.
     */
    protected function forbiddenResponse(string $message = 'You do not have access to this branch')
    {
        return response()->json(['success' => false, 'message' => $message], 403);
    }

    /**
     * Standard 500 (exposes the message only in local).
     */
    protected function serverErrorResponse(string $message, \Throwable $e)
    {
        return response()->json([
            'success' => false,
            'message' => $message,

        ], 500);
    }
}
