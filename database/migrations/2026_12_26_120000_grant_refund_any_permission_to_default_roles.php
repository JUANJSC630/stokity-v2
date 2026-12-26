<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Also gives every default Encargado "cash_sessions.view_all" and "controlled_drugs.view_register" (it can close the cash
 * sessions of others, so it reviews them; it answers for the controlled products of its branch). "sales.view_deleted"
 * stays administrator-only. Custom roles are not touched by this part.
 *
 * Adds "sales.refund_any" (return the sales of other sellers) additively. Until now anyone with "sales.refund"
 * could return any sale of the branch; from now on a seller only returns their own unless they hold this one.
 *
 * Granted to every default Administrador and Encargado, and, so no business loses what it already had, to every
 * custom role that holds "sales.refund" AND some management permission (sales.update, sales.delete or
 * cash_sessions.close_any). A custom role that only sells and returns (a pure seller) stays restricted to its own sales.
 *
 * Deliberately NOT `roles:seed-defaults`: that command re-syncs the default roles' whole permission set, which would
 * undo any change a business made to its roles. This only inserts the missing rows and never removes anything.
 */
return new class extends Migration
{
    private const PERMISSION = 'sales.refund_any';

    /** @var list<string> a custom role holding any of these is not a pure seller */
    private const MANAGEMENT_PERMISSIONS = ['sales.update', 'sales.delete', 'cash_sessions.close_any'];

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
        $ids = fn (array $names) => DB::table($tables['permissions'])->where('guard_name', 'web')->whereIn('name', $names)->pluck('id');

        $refundId = DB::table($tables['permissions'])->where('guard_name', 'web')->where('name', 'sales.refund')->value('id');
        $managementIds = $ids(self::MANAGEMENT_PERMISSIONS);

        $roleIds = DB::table($tables['roles'])
            ->where('is_default', true)
            ->whereIn('name', ['Administrador', 'Encargado'])
            ->pluck('id');

        $customManagers = $refundId === null ? collect() : DB::table($tables['roles'])
            ->where('is_default', false)
            ->whereIn('id', DB::table($tables['role_has_permissions'])->where('permission_id', $refundId)->select('role_id'))
            ->whereIn('id', DB::table($tables['role_has_permissions'])->whereIn('permission_id', $managementIds)->select('role_id'))
            ->pluck('id');

        foreach ($roleIds->merge($customManagers)->unique() as $roleId) {
            DB::table($tables['role_has_permissions'])->insertOrIgnore([
                'permission_id' => $permissionId,
                'role_id' => $roleId,
            ]);
        }

        $encargadoPermissions = ['cash_sessions.view_all', 'controlled_drugs.view_register'];
        foreach ($encargadoPermissions as $name) {
            DB::table($tables['permissions'])->insertOrIgnore([
                'name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $encargadoIds = DB::table($tables['permissions'])->where('guard_name', 'web')->whereIn('name', $encargadoPermissions)->pluck('id');
        $encargadoRoles = DB::table($tables['roles'])->where('is_default', true)->where('name', 'Encargado')->pluck('id');

        foreach ($encargadoRoles as $roleId) {
            foreach ($encargadoIds as $id) {
                DB::table($tables['role_has_permissions'])->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]);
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
        $encargadoRoles = DB::table($tables['roles'])->where('is_default', true)->where('name', 'Encargado')->pluck('id');
        $grantedIds = DB::table($tables['permissions'])->whereIn('name', ['cash_sessions.view_all', 'controlled_drugs.view_register'])->pluck('id');
        DB::table($tables['role_has_permissions'])->whereIn('role_id', $encargadoRoles)->whereIn('permission_id', $grantedIds)->delete();

        $ids = DB::table($tables['permissions'])->where('name', self::PERMISSION)->pluck('id');

        DB::table($tables['role_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['model_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['permissions'])->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
