<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Role;
use App\Models\School;
use App\Models\TransportDriver;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DemoDriverSeeder extends Seeder
{
    private const PASSWORD = 'Admin@123';

    public function run(): void
    {
        $school = School::where('code', 'GV-DEMO')->first();
        $branch = Branch::where('code', 'GV-DEMO-MAIN')->first();
        if (! $school || ! $branch) {
            $this->command?->warn('Demo school missing; skip Driver seed.');

            return;
        }

        $driverRole = Role::where('slug', 'driver')->first();

        $driverUser = User::updateOrCreate(
            ['email' => 'driver@greenvalley.demo'],
            [
                'first_name' => 'Ramesh',
                'last_name' => 'Yadav',
                'password' => Hash::make(self::PASSWORD),
                'phone' => '+919810009002',
                'role' => 'Driver',
                'user_type' => 'Driver',
                'branch_id' => $branch->id,
                'company_id' => $school->company_id,
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );
        $this->attachRole($driverUser, $driverRole?->id, (int) $branch->id);
        $this->syncDriverPermissions($driverRole?->id);

        $driver = TransportDriver::where('branch_id', $branch->id)->orderBy('id')->first();
        if ($driver) {
            $driver->user_id = $driverUser->id;
            $driver->name = 'Ramesh Yadav';
            $driver->save();
        }

        $this->command?->info('  Driver: driver@greenvalley.demo / '.self::PASSWORD);
    }

    private function syncDriverPermissions(?int $roleId): void
    {
        if (! $roleId) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('slug', ['dashboard.view', 'transport.view'])
            ->pluck('id');

        foreach ($permissionIds as $permissionId) {
            $exists = DB::table('role_permissions')
                ->where('role_id', $roleId)
                ->where('permission_id', $permissionId)
                ->exists();
            if (! $exists) {
                DB::table('role_permissions')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function attachRole(User $user, ?int $roleId, int $branchId): void
    {
        if (! $roleId) {
            return;
        }

        $exists = DB::table('user_roles')
            ->where('user_id', $user->id)
            ->where('role_id', $roleId)
            ->where('branch_id', $branchId)
            ->exists();

        if (! $exists) {
            $user->roles()->attach($roleId, [
                'is_primary' => true,
                'branch_id' => $branchId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
