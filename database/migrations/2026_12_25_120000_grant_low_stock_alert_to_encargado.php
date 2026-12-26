<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * The low stock alert of the dashboard now needs "dashboard.low_stock.view". The default Encargado always saw it without
 * holding the permission, so it is granted here, additively and never through `roles:seed-defaults`, which would undo
 * what a business changed in its roles.
 */
return new class extends Migration
{
    private const PERMISSION = 'dashboard.low_stock.view';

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
        $roleIds = DB::table($tables['roles'])->where('name', 'Encargado')->where('is_default', true)->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table($tables['role_has_permissions'])->insertOrIgnore([
                'permission_id' => $permissionId,
                'role_id' => $roleId,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Nothing to undo: the permission existed before, and a role that already held it cannot be told apart.
     */
    public function down(): void {}
};
