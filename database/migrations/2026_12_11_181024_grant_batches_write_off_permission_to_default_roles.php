<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Adds "batches.write_off" to every tenant's default Administrador and
 * Encargado roles, additively — same reasoning as
 * grant_batches_permissions_to_default_roles: never `roles:seed-defaults`,
 * which would undo a business's own changes to its roles. The permission
 * stays hidden and denied for every tenant without the "write_off" option.
 */
return new class extends Migration
{
    private const PERMISSION = 'batches.write_off';

    private const ROLES = ['Administrador', 'Encargado'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $tables = config('permission.table_names');
        $now = now();

        DB::table($tables['permissions'])->insertOrIgnore([
            'name' => self::PERMISSION, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $permissionId = DB::table($tables['permissions'])->where('guard_name', 'web')->where('name', self::PERMISSION)->value('id');
        $roleIds = DB::table($tables['roles'])->whereIn('name', self::ROLES)->where('is_default', true)->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table($tables['role_has_permissions'])->insertOrIgnore([
                'permission_id' => $permissionId,
                'role_id' => $roleId,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $tables = config('permission.table_names');
        $ids = DB::table($tables['permissions'])->where('name', self::PERMISSION)->pluck('id');

        DB::table($tables['role_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['model_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['permissions'])->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
