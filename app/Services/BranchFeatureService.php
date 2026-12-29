<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Module;
use App\Models\Permission;
use App\Models\User;
use App\Support\UnusedSchoolModules;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BranchFeatureService
{
    public const ALWAYS_ON = ['dashboard', 'profile'];

    /** @var Collection<int, Module>|null */
    private ?Collection $catalogCache = null;

    /** @var Collection<int, Permission>|null */
    private ?Collection $permissionCatalogCache = null;

    /** @var array<string, true>|null */
    private ?array $permissionSlugSet = null;

    /** @var array<int, Branch|null> */
    private array $branchCache = [];

    /** @var array<int, list<int>> */
    private array $branchIdsCache = [];

    /** @var array<int, bool> */
    private array $crossBranchCache = [];

    /** @var array<string, array<string, bool>> */
    private array $permissionMapCache = [];

    /** @var array<string, array<string, bool>> */
    private array $allowedPermissionMapCache = [];

    /** @var array<string, array<string, bool>> */
    private array $moduleMapCache = [];

    /**
     * Permission modules that Company Portal can toggle.
     *
     * @return Collection<int, Module>
     */
    public function catalog(): Collection
    {
        if ($this->catalogCache !== null) {
            return $this->catalogCache;
        }

        $this->catalogCache = Module::query()
            ->active()
            ->ordered()
            ->get()
            ->filter(fn (Module $module) => ! in_array($module->slug, self::ALWAYS_ON, true))
            // Invoice module is unused in the current school app. Fees and Accounts cover finance.
            ->filter(fn (Module $module) => ! UnusedSchoolModules::contains($module->slug))
            ->values();

        return $this->catalogCache;
    }

    /**
     * @return list<array{slug: string, name: string, icon: string|null, route: string|null, order: int, enabled: bool}>
     */
    public function catalogWithFlags(?Branch $branch): array
    {
        $map = $this->enabledMap($branch);

        return $this->catalog()->map(function (Module $module) use ($map) {
            return [
                'slug' => $module->slug,
                'name' => $module->name,
                'icon' => $module->icon,
                'route' => $module->route,
                'order' => (int) $module->order,
                'enabled' => $map[$module->slug] ?? true,
            ];
        })->values()->all();
    }

    public function isAlwaysOn(string $moduleSlug): bool
    {
        return in_array($moduleSlug, self::ALWAYS_ON, true);
    }

    public function moduleSlugFromPermission(string $permissionSlug): string
    {
        $dot = strpos($permissionSlug, '.');

        return $dot === false ? $permissionSlug : substr($permissionSlug, 0, $dot);
    }

    /**
     * Missing branch or missing key means enabled.
     */
    public function isEnabled(?Branch $branch, string $moduleSlug): bool
    {
        if ($this->isAlwaysOn($moduleSlug)) {
            return true;
        }

        if (! $branch) {
            return true;
        }

        $viewSlug = $moduleSlug.'.view';
        if ($this->permissionExists($viewSlug)) {
            return $this->isPermissionEnabled($branch, $viewSlug);
        }

        $modulePermissions = $this->permissionCatalog()
            ->filter(fn (Permission $permission) => $this->moduleSlugFromPermission($permission->slug) === $moduleSlug);

        if ($modulePermissions->isEmpty()) {
            return true;
        }

        return $modulePermissions->contains(
            fn (Permission $permission) => $this->isPermissionEnabled($branch, $permission->slug)
        );
    }

    /**
     * Existing permission rows Company Portal can allow or deny per branch.
     *
     * @return Collection<int, Permission>
     */
    public function permissionCatalog(): Collection
    {
        if ($this->permissionCatalogCache !== null) {
            return $this->permissionCatalogCache;
        }

        $moduleIds = $this->catalog()->pluck('id');

        $this->permissionCatalogCache = Permission::query()
            ->with('module')
            ->whereIn('module_id', $moduleIds)
            ->orderBy('module_id')
            ->orderBy('slug')
            ->get();

        return $this->permissionCatalogCache;
    }

    /**
     * @param  list<string>  $permissions
     */
    public function branchAllowsPermissions(?Branch $branch, array $permissions, string $mode = 'any'): bool
    {
        $slugs = array_values(array_filter(array_map(
            fn ($slug) => is_string($slug) ? trim($slug) : '',
            $permissions
        )));

        if ($slugs === []) {
            return true;
        }

        if ($mode === 'all') {
            foreach ($slugs as $slug) {
                if (! $this->campusAllowsPermission($branch, $slug)) {
                    return false;
                }
            }

            return true;
        }

        foreach ($slugs as $slug) {
            if ($this->campusAllowsPermission($branch, $slug)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function permissionsFromRequest(Request $request): array
    {
        $permissions = [];
        $single = $request->input('permission');
        if (is_string($single) && trim($single) !== '') {
            $permissions[] = trim($single);
        }

        $raw = $request->input('permissions');
        if (is_string($raw) && trim($raw) !== '') {
            foreach (explode(',', $raw) as $slug) {
                $permissions[] = trim($slug);
            }
        } elseif (is_array($raw)) {
            foreach ($raw as $slug) {
                if (is_string($slug) && trim($slug) !== '') {
                    $permissions[] = trim($slug);
                }
            }
        }

        return array_values(array_unique(array_filter($permissions)));
    }

    /**
     * Campus IDs the current request may read or write for the route permission.
     *
     * @param  array<int>|string  $accessibleIds
     * @param  list<string>|null  $permissionSlugs
     * @return array<int>|string
     */
    public function enabledBranchIdsForRequest(Request $request, array|string $accessibleIds, ?array $permissionSlugs = null, ?string $mode = null): array|string
    {
        $slugs = $permissionSlugs ?? $this->requestPermissionSlugs($request);
        $mode = $mode ?? (string) $request->attributes->get('permission_mode', 'any');
        $mode = $mode === 'all' ? 'all' : 'any';

        if ($slugs === [] || $this->slugsAreAlwaysOn($slugs)) {
            return $accessibleIds;
        }

        $candidateIds = $this->resolveAccessibleBranchIdList($accessibleIds, $request);
        if ($candidateIds === []) {
            return [];
        }

        $branches = Branch::query()
            ->whereIn('id', $candidateIds)
            ->get(['id', 'settings']);

        return $branches
            ->filter(fn (Branch $branch) => $this->branchAllowsPermissions($branch, $slugs, $mode))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  list<string>|null  $permissionSlugs
     */
    public function campusAllowsRequest(Request $request, mixed $branchId, ?array $permissionSlugs = null, ?string $mode = null): bool
    {
        $slugs = $permissionSlugs ?? $this->requestPermissionSlugs($request);
        $mode = $mode ?? (string) $request->attributes->get('permission_mode', 'any');
        $mode = $mode === 'all' ? 'all' : 'any';

        if ($slugs === [] || $this->slugsAreAlwaysOn($slugs) || ! is_numeric($branchId)) {
            return true;
        }

        return $this->branchAllowsPermissions(Branch::query()->find((int) $branchId), $slugs, $mode);
    }

    /**
     * @return list<string>
     */
    public function requestPermissionSlugs(Request $request): array
    {
        $slugs = $request->attributes->get('permission_slugs', []);

        return is_array($slugs) ? array_values(array_filter($slugs, fn ($slug) => is_string($slug) && $slug !== '')) : [];
    }

    /**
     * @param  list<string>  $slugs
     */
    public function rememberRequestPermissions(Request $request, array $slugs, string $mode = 'any'): void
    {
        $request->attributes->set('permission_slugs', array_values(array_unique($slugs)));
        $request->attributes->set('permission_mode', $mode === 'all' ? 'all' : 'any');
    }

    public function isPermissionEnabled(?Branch $branch, string $permissionSlug): bool
    {
        $moduleSlug = $this->moduleSlugFromPermission($permissionSlug);
        if ($this->isAlwaysOn($moduleSlug)) {
            return true;
        }

        if (! $branch) {
            return true;
        }

        $permissions = $branch->settings['permissions'] ?? [];
        if (is_array($permissions) && array_key_exists($permissionSlug, $permissions)) {
            return (bool) $permissions[$permissionSlug];
        }

        $features = $branch->settings['features'] ?? [];
        if (is_array($features) && array_key_exists($moduleSlug, $features) && ! (bool) $features[$moduleSlug]) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, bool>
     */
    public function permissionEnabledMap(?Branch $branch): array
    {
        $cacheKey = 'b'.($branch?->id ?? 0);
        if (isset($this->permissionMapCache[$cacheKey])) {
            return $this->permissionMapCache[$cacheKey];
        }

        $map = [];
        foreach ($this->permissionCatalog() as $permission) {
            $map[$permission->slug] = $this->isPermissionEnabled($branch, $permission->slug);
        }

        $this->permissionMapCache[$cacheKey] = $map;

        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function permissionCatalogWithFlags(?Branch $branch): array
    {
        return $this->permissionCatalog()->map(function (Permission $permission) use ($branch) {
            return [
                'id' => $permission->id,
                'name' => $permission->name,
                'slug' => $permission->slug,
                'action' => $permission->action,
                'description' => $permission->description,
                'module' => $permission->module?->slug,
                'module_name' => $permission->module?->name,
                'module_icon' => $permission->module?->icon,
                'enabled' => $this->isPermissionEnabled($branch, $permission->slug),
            ];
        })->values()->all();
    }

    /**
     * @return array<string, bool>
     */
    public function enabledMap(?Branch $branch): array
    {
        $cacheKey = 'b'.($branch?->id ?? 0);
        if (isset($this->moduleMapCache[$cacheKey])) {
            return $this->moduleMapCache[$cacheKey];
        }

        $map = [];
        foreach ($this->catalog() as $module) {
            $map[$module->slug] = $this->isEnabled($branch, $module->slug);
        }

        $this->moduleMapCache[$cacheKey] = $map;

        return $map;
    }

    /**
     * SuperAdmin with no specific branch uses the union of accessible branches.
     *
     * @return array<string, bool>
     */
    public function enabledMapForUser(User $user, mixed $requestedBranchId = null): array
    {
        $branchId = $this->resolvePermissionBranchId($user, $requestedBranchId);
        if ($branchId) {
            return $this->enabledMap($this->branchById($branchId));
        }

        if ($user->role === 'SuperAdmin' || $this->userHasCrossBranchAccess($user)) {
            return $this->unionEnabledMap($this->branchIdsForUser($user));
        }

        return $this->enabledMap($user->branch_id ? $this->branchById((int) $user->branch_id) : null);
    }

    public function isModuleEnabledForUser(User $user, string $moduleSlug, mixed $requestedBranchId = null): bool
    {
        if ($this->isAlwaysOn($moduleSlug)) {
            return true;
        }

        $map = $this->enabledMapForUser($user, $requestedBranchId);

        return $map[$moduleSlug] ?? true;
    }

    public function isPermissionEnabledForUser(User $user, string $permissionSlug, mixed $requestedBranchId = null): bool
    {
        $moduleSlug = $this->moduleSlugFromPermission($permissionSlug);
        if ($this->isAlwaysOn($moduleSlug)) {
            return true;
        }

        $map = $this->permissionEnabledMapForUser($user, $requestedBranchId);

        return $map[$permissionSlug] ?? true;
    }

    public function isPermissionEnabledForRequest(Request $request, string $permissionSlug): bool
    {
        $user = $request->user();
        if (! $user) {
            return true;
        }

        $moduleSlug = $this->moduleSlugFromPermission($permissionSlug);
        if ($this->isAlwaysOn($moduleSlug)) {
            return true;
        }

        $branchId = $this->resolveOperatingBranchId($request, $user);
        if ($branchId) {
            return $this->campusAllowsPermission($this->branchById($branchId), $permissionSlug);
        }

        if ($user->role === 'SuperAdmin' || $this->userHasCrossBranchAccess($user)) {
            foreach ($this->branchIdsForUser($user) as $id) {
                if ($this->campusAllowsPermission($this->branchById($id), $permissionSlug)) {
                    return true;
                }
            }

            return $this->branchIdsForUser($user) === [];
        }

        return $this->campusAllowsPermission(
            $user->branch_id ? $this->branchById((int) $user->branch_id) : null,
            $permissionSlug
        );
    }

    /**
     * @return array<string, bool>
     */
    public function permissionEnabledMapForUser(User $user, mixed $requestedBranchId = null): array
    {
        $branchId = $this->resolvePermissionBranchId($user, $requestedBranchId);
        if ($branchId) {
            return $this->campusAllowedPermissionMap($this->branchById($branchId));
        }

        if ($user->role === 'SuperAdmin' || $this->userHasCrossBranchAccess($user)) {
            return $this->unionAllowedPermissionMap($this->branchIdsForUser($user));
        }

        return $this->campusAllowedPermissionMap(
            $user->branch_id ? $this->branchById((int) $user->branch_id) : null
        );
    }

    public function isModuleEnabledForRequest(Request $request, string $moduleSlug): bool
    {
        $user = $request->user();
        if (! $user) {
            return true;
        }

        if ($this->isAlwaysOn($moduleSlug)) {
            return true;
        }

        $branchId = $this->resolveOperatingBranchId($request, $user);
        if ($branchId) {
            return $this->isEnabled($this->branchById($branchId), $moduleSlug);
        }

        if ($user->role === 'SuperAdmin' || $this->userHasCrossBranchAccess($user)) {
            foreach ($this->branchIdsForUser($user) as $id) {
                if ($this->isEnabled($this->branchById($id), $moduleSlug)) {
                    return true;
                }
            }

            return $this->branchIdsForUser($user) === [];
        }

        return $this->isEnabled(
            $user->branch_id ? $this->branchById((int) $user->branch_id) : null,
            $moduleSlug
        );
    }

    /**
     * @param  list<string>  $slugs
     * @return list<string>
     */
    public function filterPermissionSlugs(User $user, mixed $branchId, array $slugs): array
    {
        $map = $this->permissionEnabledMapForUser($user, $branchId);

        return array_values(array_filter($slugs, function (string $slug) use ($map) {
            $moduleSlug = $this->moduleSlugFromPermission($slug);
            if ($this->isAlwaysOn($moduleSlug)) {
                return true;
            }

            return $map[$slug] ?? true;
        }));
    }

    public function filterPermissionCollection(User $user, mixed $branchId, Collection $permissions): Collection
    {
        $map = $this->permissionEnabledMapForUser($user, $branchId);

        return $permissions->filter(function ($permission) use ($map) {
            $slug = is_array($permission) ? ($permission['slug'] ?? '') : ($permission->slug ?? '');
            $moduleSlug = $this->moduleSlugFromPermission((string) $slug);
            if ($this->isAlwaysOn($moduleSlug)) {
                return true;
            }

            return $map[$slug] ?? true;
        })->values();
    }

    /**
     * @param  array<string, mixed>  $features
     */
    public function mergeFeatures(Branch $branch, array $features): Branch
    {
        $allowed = $this->catalog()->pluck('slug')->all();
        $settings = is_array($branch->settings) ? $branch->settings : [];
        $current = is_array($settings['features'] ?? null) ? $settings['features'] : [];

        $permissionUpdates = [];
        foreach ($features as $slug => $enabled) {
            if (! is_string($slug) || ! in_array($slug, $allowed, true)) {
                continue;
            }
            $flag = filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $enabled;
            $current[$slug] = $flag;
            foreach ($this->permissionCatalog() as $permission) {
                if ($this->moduleSlugFromPermission($permission->slug) === $slug) {
                    $permissionUpdates[$permission->slug] = $flag;
                }
            }
        }

        $settings['features'] = $current;
        $branch->settings = $settings;
        $branch->save();
        $this->forgetBranchCache((int) $branch->id);

        if ($permissionUpdates !== []) {
            return $this->mergePermissions($branch->refresh(), $permissionUpdates);
        }

        return $branch->refresh();
    }

    /**
     * @param  array<string, mixed>  $permissions
     */
    public function mergePermissions(Branch $branch, array $permissions): Branch
    {
        $allowed = $this->permissionCatalog()->pluck('slug')->all();
        $settings = is_array($branch->settings) ? $branch->settings : [];
        $current = is_array($settings['permissions'] ?? null) ? $settings['permissions'] : [];

        foreach ($permissions as $slug => $enabled) {
            if (! is_string($slug) || ! in_array($slug, $allowed, true)) {
                continue;
            }
            $current[$slug] = filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $enabled;
        }

        $settings['permissions'] = $current;
        $branch->settings = $settings;
        $branch->save();
        $branch->refresh();
        $this->forgetBranchCache((int) $branch->id);

        $features = [];
        foreach ($this->catalog() as $module) {
            $features[$module->slug] = $this->isEnabled($branch, $module->slug);
        }
        $settings = is_array($branch->settings) ? $branch->settings : [];
        $settings['features'] = $features;
        $branch->settings = $settings;
        $branch->save();
        $this->forgetBranchCache((int) $branch->id);

        return $branch->refresh();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function branchPermissionRows(): array
    {
        $branches = Branch::query()
            ->with(['school.company'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $total = $this->permissionCatalog()->count();

        return $branches->map(function (Branch $branch) use ($total) {
            $enabled = collect($this->permissionEnabledMap($branch))->filter()->count();
            $school = $branch->school;

            return [
                'id' => $branch->id,
                'school_id' => $branch->school_id,
                'branch_id' => $branch->id,
                'campus_name' => $school?->name,
                'campus_code' => $school?->code,
                'company_name' => $school?->company?->name,
                'branch_name' => $branch->name,
                'branch_code' => $branch->code,
                'enabled_count' => $enabled,
                'disabled_count' => max($total - $enabled, 0),
                'total_count' => $total,
                'status' => $branch->status,
            ];
        })->values()->all();
    }

    public function attachAccessPayload(User $user, mixed $requestedBranchId = null): void
    {
        $requested = $requestedBranchId ?? $this->defaultPermissionBranchId($user);
        $user->permissions = $user->getPermissionSlugs($requested);
        $user->enabled_features = $this->enabledMapForUser($user, $requested);
        $user->enabled_permissions = $this->permissionEnabledMapForUser($user, $requested);
    }

    public function defaultPermissionBranchId(User $user): mixed
    {
        if ($user->role === 'SuperAdmin') {
            return 'all';
        }

        return $user->branch_id;
    }

    public function resolvePermissionBranchId(User $user, mixed $requestedBranchId): ?int
    {
        if ($requestedBranchId === 'all' || $requestedBranchId === '' || $requestedBranchId === null) {
            if ($user->role === 'SuperAdmin' || $this->userHasCrossBranchAccess($user)) {
                return null;
            }

            return $user->branch_id ? (int) $user->branch_id : null;
        }

        if (! is_numeric($requestedBranchId)) {
            return $user->branch_id ? (int) $user->branch_id : null;
        }

        $branchId = (int) $requestedBranchId;
        $accessible = $this->branchIdsForUser($user);
        if ($accessible !== [] && ! in_array($branchId, $accessible, true) && $user->role !== 'SuperAdmin') {
            return $user->branch_id ? (int) $user->branch_id : null;
        }

        if ($user->role !== 'SuperAdmin' && ! $this->userHasCrossBranchAccess($user)) {
            return $user->branch_id ? (int) $user->branch_id : $branchId;
        }

        return $branchId;
    }

    public function resolveOperatingBranchId(Request $request, User $user): ?int
    {
        $requested = $request->input('branch_id', $request->query('branch_id'));
        $routeBranchId = $this->branchIdFromRoute($request);

        if ($user->role !== 'SuperAdmin' && ! $this->userHasCrossBranchAccess($user)) {
            return $user->branch_id ? (int) $user->branch_id : null;
        }

        if ($routeBranchId) {
            return $routeBranchId;
        }

        if ($requested !== null && $requested !== '' && $requested !== 'all' && is_numeric($requested)) {
            return (int) $requested;
        }

        return null;
    }

    /**
     * @return list<int>
     */
    public function branchIdsForUser(User $user): array
    {
        $cacheKey = (int) $user->id;
        if (isset($this->branchIdsCache[$cacheKey])) {
            return $this->branchIdsCache[$cacheKey];
        }

        $ids = $this->resolveBranchIdsForUser($user);
        $this->branchIdsCache[$cacheKey] = $ids;

        return $ids;
    }

    /**
     * @return list<int>
     */
    protected function resolveBranchIdsForUser(User $user): array
    {
        if ($user->role === 'SuperAdmin') {
            $schoolId = null;
            if ($user->branch_id) {
                $schoolId = DB::table('branches')->where('id', $user->branch_id)->whereNull('deleted_at')->value('school_id');
            }
            if ($schoolId) {
                return DB::table('branches')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at')
                    ->where('is_active', true)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }
            if ($user->company_id) {
                return DB::table('branches')
                    ->join('schools', 'branches.school_id', '=', 'schools.id')
                    ->where('schools.company_id', $user->company_id)
                    ->whereNull('schools.deleted_at')
                    ->whereNull('branches.deleted_at')
                    ->where('branches.is_active', true)
                    ->pluck('branches.id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }
        }

        if ($user->role === 'BranchAdmin' && $user->branch_id) {
            return [(int) $user->branch_id];
        }

        if ($this->userHasCrossBranchAccess($user) && $user->branch_id) {
            $schoolId = DB::table('branches')->where('id', $user->branch_id)->whereNull('deleted_at')->value('school_id');
            if ($schoolId) {
                return DB::table('branches')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at')
                    ->where('is_active', true)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }
        }

        return $user->branch_id ? [(int) $user->branch_id] : [];
    }

    /**
     * Direct permission lookup that does not call User::hasPermission(),
     * which itself consults branch feature flags.
     */
    protected function userHasCrossBranchAccess(User $user): bool
    {
        $cacheKey = (int) $user->id;
        if (array_key_exists($cacheKey, $this->crossBranchCache)) {
            return $this->crossBranchCache[$cacheKey];
        }

        $allowed = DB::table('user_roles')
            ->join('role_permissions', 'user_roles.role_id', '=', 'role_permissions.role_id')
            ->join('permissions', 'role_permissions.permission_id', '=', 'permissions.id')
            ->where('user_roles.user_id', $user->id)
            ->whereIn('permissions.slug', [
                'system.cross_branch_access',
                'system.manage_all_branches',
                'system.view_all_branches',
            ])
            ->exists();

        $this->crossBranchCache[$cacheKey] = $allowed;

        return $allowed;
    }

    /**
     * @param  list<int>  $branchIds
     * @return array<string, bool>
     */
    protected function unionEnabledMap(array $branchIds): array
    {
        $map = [];
        foreach ($this->catalog() as $module) {
            $map[$module->slug] = false;
        }

        if ($branchIds === []) {
            foreach ($map as $slug => $_) {
                $map[$slug] = true;
            }

            return $map;
        }

        $branches = Branch::query()->whereIn('id', $branchIds)->get();
        foreach ($branches as $branch) {
            foreach ($map as $slug => $enabled) {
                if (! $enabled && $this->isEnabled($branch, $slug)) {
                    $map[$slug] = true;
                }
            }
        }

        return $map;
    }

    protected function permissionExists(string $slug): bool
    {
        if ($this->permissionSlugSet === null) {
            $this->permissionSlugSet = [];
            foreach ($this->permissionCatalog() as $permission) {
                $this->permissionSlugSet[$permission->slug] = true;
            }
        }

        return isset($this->permissionSlugSet[$slug]);
    }

    protected function branchById(?int $branchId): ?Branch
    {
        if (! $branchId) {
            return null;
        }

        if (! array_key_exists($branchId, $this->branchCache)) {
            $this->branchCache[$branchId] = Branch::query()->find($branchId);
        }

        return $this->branchCache[$branchId];
    }

    /**
     * @return array<string, bool>
     */
    protected function campusAllowedPermissionMap(?Branch $branch): array
    {
        $cacheKey = 'b'.($branch?->id ?? 0);
        if (isset($this->allowedPermissionMapCache[$cacheKey])) {
            return $this->allowedPermissionMapCache[$cacheKey];
        }

        $enabled = $this->permissionEnabledMap($branch);
        $map = [];
        foreach ($enabled as $slug => $isEnabled) {
            $map[$slug] = $isEnabled && $this->campusAllowsPermission($branch, $slug);
        }

        $this->allowedPermissionMapCache[$cacheKey] = $map;

        return $map;
    }

    /**
     * @param  list<int>  $branchIds
     * @return array<string, bool>
     */
    protected function unionAllowedPermissionMap(array $branchIds): array
    {
        $map = [];
        foreach ($this->permissionCatalog() as $permission) {
            $map[$permission->slug] = false;
        }

        if ($branchIds === []) {
            foreach ($map as $slug => $_) {
                $map[$slug] = true;
            }

            return $map;
        }

        foreach ($branchIds as $id) {
            $branchMap = $this->campusAllowedPermissionMap($this->branchById($id));
            foreach ($map as $slug => $enabled) {
                if (! $enabled && ($branchMap[$slug] ?? true)) {
                    $map[$slug] = true;
                }
            }
        }

        return $map;
    }

    protected function forgetBranchCache(int $branchId): void
    {
        unset(
            $this->branchCache[$branchId],
            $this->permissionMapCache['b'.$branchId],
            $this->allowedPermissionMapCache['b'.$branchId],
            $this->moduleMapCache['b'.$branchId]
        );
    }

    /**
     * A campus action is allowed only when that slug is on and the module view flag is on.
     */
    protected function campusAllowsPermission(?Branch $branch, string $permissionSlug): bool
    {
        $moduleSlug = $this->moduleSlugFromPermission($permissionSlug);
        if (! $this->isAlwaysOn($moduleSlug)) {
            $viewSlug = $moduleSlug.'.view';
            if ($permissionSlug !== $viewSlug && $this->permissionExists($viewSlug) && ! $this->isPermissionEnabled($branch, $viewSlug)) {
                return false;
            }
        }

        return $this->isPermissionEnabled($branch, $permissionSlug);
    }

    /**
     * @param  list<string>  $slugs
     */
    protected function slugsAreAlwaysOn(array $slugs): bool
    {
        foreach ($slugs as $slug) {
            if (! $this->isAlwaysOn($this->moduleSlugFromPermission($slug))) {
                return false;
            }
        }

        return $slugs !== [];
    }

    /**
     * @param  array<int>|string  $accessibleIds
     * @return list<int>
     */
    public function resolveAccessibleBranchIdList(array|string $accessibleIds, Request $request): array
    {
        if ($accessibleIds !== 'all') {
            return array_values(array_map('intval', $accessibleIds));
        }

        $schoolId = app(TenantContext::class)->currentSchoolId();
        $query = Branch::query()->where('is_active', true);
        if ($schoolId) {
            $query->where('school_id', $schoolId);
        } elseif ($request->user()) {
            return $this->branchIdsForUser($request->user());
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    protected function branchIdFromRoute(Request $request): ?int
    {
        $path = $request->path();
        if (! preg_match('#(?:^|/)branches/([^/]+)#', $path)) {
            return null;
        }

        $id = $request->route('id');
        if (is_numeric($id)) {
            return (int) $id;
        }

        return null;
    }
}
