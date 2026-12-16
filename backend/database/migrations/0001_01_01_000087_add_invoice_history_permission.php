<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * FAC-06 (docs/matriz-permisos.md, historial 2.166): crea el permiso del historial de la factura y se lo da al
 * administrador y al cajero de los talleres ya creados, según la matriz. `RolesAndPermissionsSeeder` lo crea en un
 * taller nuevo, pero solo corre en el alta. En una base nueva todavía no hay roles: solo crea el permiso.
 */
return new class extends Migration
{
    private const PERMISSION = 'invoices.history';

    private const ROLES = ['administrador', 'cajero'];

    public function up(): void
    {
        $now = now();

        DB::table('permissions')->insertOrIgnore([
            'name' => self::PERMISSION,
            'guard_name' => 'api',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $permissionId = DB::table('permissions')->where('guard_name', 'api')->where('name', self::PERMISSION)->value('id');
        $roleIds = DB::table('roles')->where('guard_name', 'api')->whereIn('name', self::ROLES)->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('guard_name', 'api')->where('name', self::PERMISSION)->value('id');

        if ($permissionId !== null) {
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
