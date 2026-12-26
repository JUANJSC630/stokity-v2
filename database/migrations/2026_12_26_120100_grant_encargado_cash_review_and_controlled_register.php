<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * C-09, approved by the owner: every default Encargado gets "cash_sessions.view_all" (review the closed cash sessions of
 * others, since it can already close them) and "controlled_drugs.view_register" (it answers for the controlled products
 * of its branch). "sales.view_deleted" stays administrator-only.
 *
 * Additive (insertOrIgnore), never `roles:seed-defaults`, and custom roles are not touched. It cannot tell "never had
 * it" from "the administrator took it away", so it grants it again to the default Encargado of every business.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['cash_sessions.view_all', 'controlled_drugs.view_register'];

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

        $permissionIds = DB::table($tables['permissions'])->where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)->pluck('id');
        $roleIds = DB::table($tables['roles'])->where('is_default', true)->where('name', 'Encargado')->pluck('id');

        foreach ($roleIds as $roleId) {
            foreach ($permissionIds as $permissionId) {
                DB::table($tables['role_has_permissions'])->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Intentionally empty: both permissions existed before this migration and some Encargado may have held them by
     * their own choice, and the rows this one inserted cannot be told apart from those.
     */
    public function down(): void {}
};
