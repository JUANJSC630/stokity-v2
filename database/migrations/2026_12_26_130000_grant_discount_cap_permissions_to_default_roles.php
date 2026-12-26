<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Adds the steps above the base discount cap of the POS, additively: "pos.discount_extended" (up to 30%, config/pos.php)
 * for every default Encargado and Administrador, and "pos.discount_unlimited" (no cap) for every default Administrador.
 * Until now "pos.apply_discount" allowed any percentage; from now on it allows up to 10%.
 *
 * Every role that is not a default one ("is_default" false) and already holds "pos.apply_discount" gets
 * "pos.discount_extended" (30%), so a business does not lose overnight what its custom roles could do. Only the default
 * Vendedor falls to the base 10%. A role is a default one only when its "is_default" flag is set AND it carries one of the
 * three default names, so a custom role someone named "Encargado" is a custom role (30%), and never an Administrador.
 *
 * Deliberately NOT `roles:seed-defaults`: that command re-syncs the default roles' whole permission set, which would
 * undo any change a business made to its roles. This only inserts the missing rows and never removes anything.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['pos.discount_extended', 'pos.discount_unlimited'];

    /** @var array<string, list<string>> default role => permissions it gets */
    private const GRANTS = [
        'Administrador' => ['pos.discount_extended', 'pos.discount_unlimited'],
        'Encargado' => ['pos.discount_extended'],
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

        $discountId = DB::table($tables['permissions'])->where('guard_name', 'web')->where('name', 'pos.apply_discount')->value('id');
        $customRoleIds = $discountId === null ? collect() : DB::table($tables['roles'])
            ->where('is_default', false)
            ->whereIn('id', DB::table($tables['role_has_permissions'])->where('permission_id', $discountId)->select('role_id'))
            ->pluck('id');

        foreach ($customRoleIds as $roleId) {
            DB::table($tables['role_has_permissions'])->insertOrIgnore([
                'permission_id' => $permissionIds['pos.discount_extended'],
                'role_id' => $roleId,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * The permissions did not exist before this migration, so removing them (and, with them, every grant) restores the previous state.
     */
    public function down(): void
    {
        $tables = config('permission.table_names');
        $ids = DB::table($tables['permissions'])->where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)->pluck('id');

        DB::table($tables['role_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['model_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['permissions'])->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
