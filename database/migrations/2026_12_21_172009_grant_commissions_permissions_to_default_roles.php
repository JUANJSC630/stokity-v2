<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Adds the optional "commissions" module permissions to every tenant's default roles, additively. Deliberately
 * NOT `roles:seed-defaults`: that command re-syncs the default roles' whole permission set, which would undo any
 * change a business made to its Encargado or Vendedor. This only inserts the missing rows and never removes
 * anything. The permissions stay hidden and denied for every tenant without the module
 * (PermissionCatalog::hiddenFor()). The Encargado gets none: the administrator can give it from the role editor.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['commissions.view', 'commissions.view_own'];

    /** @var array<string, list<string>> default role => permissions it gets */
    private const GRANTS = [
        'Administrador' => ['commissions.view', 'commissions.view_own'],
        'Vendedor' => ['commissions.view_own'],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $tables = config('permission.table_names');
        $now = now();

        foreach (self::PERMISSIONS as $name) {
            DB::table($tables['permissions'])->insertOrIgnore([
                'name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $permissionIds = DB::table($tables['permissions'])
            ->where('guard_name', 'web')
            ->whereIn('name', self::PERMISSIONS)
            ->pluck('id', 'name');

        foreach (self::GRANTS as $roleName => $permissions) {
            $roleIds = DB::table($tables['roles'])->where('name', $roleName)->where('is_default', true)->pluck('id');

            foreach ($roleIds as $roleId) {
                foreach ($permissions as $permission) {
                    DB::table($tables['role_has_permissions'])->insertOrIgnore([
                        'permission_id' => $permissionIds[$permission],
                        'role_id' => $roleId,
                    ]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $tables = config('permission.table_names');
        $ids = DB::table($tables['permissions'])->whereIn('name', self::PERMISSIONS)->pluck('id');

        DB::table($tables['role_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['model_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['permissions'])->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
