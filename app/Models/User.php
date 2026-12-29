<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use App\Services\BranchFeatureService;
use App\Support\PublicMediaPath;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'phone',
        'mobile',
        'user_type',
        'user_type_id',
        'branch_id',
        'company_id',
        'avatar',
        'last_login',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Create a user with credentials set explicitly. Password, role, and
     * is_active are not mass-assignable.
     */
    public static function createExplicit(array $attributes): self
    {
        $user = new static();
        $user->forceFill($attributes);
        $user->save();

        return $user;
    }

    /**
     * Seeders pass credentials by name. Request payloads must not.
     */
    public static function updateOrCreate(array $attributes, array $values = [])
    {
        $user = static::query()->where($attributes)->first();
        if ($user) {
            $user->forceFill($values);
            $user->save();

            return $user;
        }

        return static::createExplicit(array_merge($attributes, $values));
    }

    public static function firstOrCreate(array $attributes, array $values = [])
    {
        $existing = static::query()->where($attributes)->first();
        if ($existing) {
            return $existing;
        }

        return static::createExplicit(array_merge($attributes, $values));
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_login' => 'datetime',
            'is_active' => 'boolean',
            'password' => 'hashed',
        ];
    }

    protected function avatar(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value) => PublicMediaPath::normalize($value),
            set: fn (mixed $value) => PublicMediaPath::normalize($value),
        );
    }

    // Relationships
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function school()
    {
        return $this->hasOneThrough(School::class, Branch::class, 'id', 'id', 'branch_id', 'school_id');
    }

    public function transportDriver()
    {
        return $this->hasOne(TransportDriver::class, 'user_id');
    }

    /**
     * Get roles assigned to this user
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')
            ->withPivot(['is_primary', 'branch_id'])
            ->withTimestamps();
    }

    /**
     * Get user-specific permission overrides
     */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'user_permissions')
            ->withPivot(['granted', 'branch_id'])
            ->withTimestamps();
    }

    /**
     * Get user preferences
     */
    public function preferences()
    {
        return $this->hasOne(UserPreference::class);
    }

    // Accessors
    public function getFullNameAttribute()
    {
        return $this->first_name.' '.$this->last_name;
    }

    // Helper methods
    public function isSuperAdmin(): bool
    {
        if ($this->role === 'SuperAdmin') {
            return true;
        }

        if (! $this->id) {
            return false;
        }

        return DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $this->id)
            ->where('roles.slug', 'super-admin')
            ->exists();
    }

    public function isCompanyAdmin()
    {
        return $this->user_type === 'CompanyAdmin';
    }

    public function isSupportStaff()
    {
        return $this->user_type === 'SupportStaff';
    }

    public function isSchoolUser()
    {
        return $this->user_type === 'SchoolUser' || is_null($this->user_type);
    }

    public function isTeacher()
    {
        return $this->role === 'Teacher';
    }

    public function isStudent()
    {
        return $this->role === 'Student';
    }

    public function isParent()
    {
        return $this->role === 'Parent';
    }

    public function isDriver(): bool
    {
        return $this->role === 'Driver';
    }

    /**
     * Check if user has a specific permission
     * Priority: User-specific overrides > Role permissions
     * ✅ OPTIMIZED: Single query using UNION instead of 2 separate queries
     */
    public function hasPermission(string $permissionSlug, ?int $branchId = null): bool
    {
        $features = app(BranchFeatureService::class);
        if (! $features->isPermissionEnabledForUser($this, $permissionSlug, $branchId ?? $features->defaultPermissionBranchId($this))) {
            return false;
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        // ✅ OPTIMIZED: Single query using UNION to check both user_permissions and role_permissions
        $permission = DB::table('permissions')
            ->where('slug', $permissionSlug)
            ->first();

        if (! $permission) {
            return false;
        }

        $permissionId = $permission->id;

        // Check user-specific override first (highest priority)
        $userOverride = DB::table('user_permissions')
            ->where('user_id', $this->id)
            ->where('permission_id', $permissionId)
            // A null branch_id grant applies to all branches (see the branch role query below).
            ->when($branchId, fn ($q) => $q->where(fn ($qq) => $qq->whereNull('branch_id')->orWhere('branch_id', $branchId)))
            ->first();

        // If user has explicit override, use it (granted=true means YES, granted=false means NO)
        if ($userOverride) {
            return (bool) $userOverride->granted;
        }

        // Check role-based permissions using optimized join (faster than whereHas)
        return DB::table('user_roles')
            ->join('role_permissions', 'user_roles.role_id', '=', 'role_permissions.role_id')
            ->where('user_roles.user_id', $this->id)
            ->where('role_permissions.permission_id', $permissionId)
            // Grant is satisfied by an all-branches assignment (branch_id null) OR the specific branch.
            ->when($branchId, fn ($q) => $q->where(fn ($qq) => $qq->whereNull('user_roles.branch_id')->orWhere('user_roles.branch_id', $branchId)))
            ->exists();
    }

    /**
     * Check if user has any of the given permissions
     * ✅ OPTIMIZED: Single query to check all permissions at once instead of looping
     */
    public function hasAnyPermission(array $permissions, ?int $branchId = null): bool
    {
        $features = app(BranchFeatureService::class);
        $permissions = $features->filterPermissionSlugs(
            $this,
            $branchId ?? $features->defaultPermissionBranchId($this),
            $permissions
        );

        if ($this->isSuperAdmin()) {
            return $permissions !== [];
        }

        if (empty($permissions)) {
            return false;
        }

        // Get permission IDs for all slugs in one query
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', $permissions)
            ->pluck('id')
            ->toArray();

        if (empty($permissionIds)) {
            return false;
        }

        // Check user-specific overrides first (highest priority)
        $userOverride = DB::table('user_permissions')
            ->where('user_id', $this->id)
            ->whereIn('permission_id', $permissionIds)
            ->when($branchId, fn ($q) => $q->where(fn ($qq) => $qq->whereNull('branch_id')->orWhere('branch_id', $branchId)))
            ->where('granted', true)
            ->exists();

        if ($userOverride) {
            return true;
        }

        // Check if any permission is denied via user override
        $deniedPermission = DB::table('user_permissions')
            ->where('user_id', $this->id)
            ->whereIn('permission_id', $permissionIds)
            ->when($branchId, fn ($q) => $q->where(fn ($qq) => $qq->whereNull('branch_id')->orWhere('branch_id', $branchId)))
            ->where('granted', false)
            ->pluck('permission_id')
            ->toArray();

        // Remove denied permissions from check
        $allowedPermissionIds = array_diff($permissionIds, $deniedPermission);

        if (empty($allowedPermissionIds)) {
            return false;
        }

        // Check role-based permissions using optimized join (single query for all permissions)
        return DB::table('user_roles')
            ->join('role_permissions', 'user_roles.role_id', '=', 'role_permissions.role_id')
            ->where('user_roles.user_id', $this->id)
            ->whereIn('role_permissions.permission_id', $allowedPermissionIds)
            ->when($branchId, fn ($q) => $q->where(fn ($qq) => $qq->whereNull('user_roles.branch_id')->orWhere('user_roles.branch_id', $branchId)))
            ->exists();
    }

    /**
     * Check if user has all given permissions
     */
    public function hasAllPermissions(array $permissions, ?int $branchId = null): bool
    {
        foreach ($permissions as $permission) {
            if (! $this->hasPermission($permission, $branchId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get all user permissions (from roles + overrides)
     * NO CACHING - Always fresh from database
     *
     * Logic:
     * 1. Get all permissions from user's roles
     * 2. Apply user-specific overrides (granted=true adds, granted=false removes)
     *
     * SuperAdmin receives every permission slug (login payload + frontend guards).
     */
    public function getAllPermissions(mixed $branchId = null): Collection
    {
        $roleBranchId = is_numeric($branchId) ? (int) $branchId : null;

        if ($this->isSuperAdmin()) {
            $all = collect(DB::table('permissions')->get());

            return app(BranchFeatureService::class)->filterPermissionCollection(
                $this,
                $branchId ?? app(BranchFeatureService::class)->defaultPermissionBranchId($this),
                $all
            );
        }

        // STEP 1: Get all permissions from all assigned roles
        $rolePermissionIds = \DB::table('user_roles')
            ->join('role_permissions', 'user_roles.role_id', '=', 'role_permissions.role_id')
            ->where('user_roles.user_id', $this->id)
            ->when($roleBranchId, fn ($q) => $q->where(fn ($qq) => $qq->whereNull('user_roles.branch_id')->orWhere('user_roles.branch_id', $roleBranchId)
            ))
            ->distinct()
            ->pluck('role_permissions.permission_id')
            ->toArray();

        // Get permission objects
        $rolePermissions = \DB::table('permissions')
            ->whereIn('id', $rolePermissionIds)
            ->get();

        // Convert to keyed collection by permission ID
        $finalPermissions = collect($rolePermissions)->keyBy('id');

        // STEP 2: Apply user-specific permission overrides
        $userOverrides = \DB::table('user_permissions')
            ->where('user_id', $this->id)
            ->when($roleBranchId, fn ($q) => $q->where(fn ($qq) => $qq->whereNull('branch_id')->orWhere('branch_id', $roleBranchId)
            ))
            ->get();

        foreach ($userOverrides as $override) {
            if ($override->granted) {
                // GRANT: Add this permission (even if not in role)
                if (! $finalPermissions->has($override->permission_id)) {
                    $permission = \DB::table('permissions')
                        ->where('id', $override->permission_id)
                        ->first();
                    if ($permission) {
                        $finalPermissions[$override->permission_id] = $permission;
                    }
                }
            } else {
                // REVOKE: Remove this permission (even if in role)
                $finalPermissions->forget($override->permission_id);
            }
        }

        return app(BranchFeatureService::class)->filterPermissionCollection(
            $this,
            $branchId ?? app(BranchFeatureService::class)->defaultPermissionBranchId($this),
            $finalPermissions->values()
        );
    }

    /**
     * Get all permission slugs for this user
     */
    public function getPermissionSlugs(mixed $branchId = null): array
    {
        $features = app(BranchFeatureService::class);
        $requested = $branchId ?? $features->defaultPermissionBranchId($this);

        return $features->filterPermissionSlugs(
            $this,
            $requested,
            $this->getAllPermissions($branchId)->pluck('slug')->toArray()
        );
    }

    /**
     * Check if user has cross-branch access permission
     * This allows them to bypass branch restrictions
     */
    public function hasCrossBranchAccess(): bool
    {
        // Check for specific cross-branch permissions
        return $this->hasAnyPermission([
            'system.cross_branch_access',
            'system.manage_all_branches',
            'system.view_all_branches',
        ]);
    }

    /**
     * Check if user can manage (edit/delete) across branches
     */
    public function canManageAllBranches(): bool
    {
        return $this->hasAnyPermission([
            'system.cross_branch_access',
            'system.manage_all_branches',
        ]);
    }

    /**
     * Check if user can view all branches (read-only)
     */
    public function canViewAllBranches(): bool
    {
        return $this->hasAnyPermission([
            'system.cross_branch_access',
            'system.manage_all_branches',
            'system.view_all_branches',
        ]);
    }
}
