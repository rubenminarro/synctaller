<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * CON-05 (docs/matriz-permisos.md, "Fase 3"; diseño, sección 6; historial 2.200): crea el permiso de los reportes de
 * pendientes, comisiones y diferencias y se lo da al administrador y al cajero de los talleres ya creados (P-7).
 * `RolesAndPermissionsSeeder` lo crea en un taller nuevo, pero solo corre en el alta. En una base nueva todavía no hay
 * roles: solo crea el permiso.
 */
return new class extends Migration
{
    /**
     * @var array<string, string[]>
     */
    private const PERMISSIONS = [
        'reports.settlements' => ['administrador', 'cajero'],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::PERMISSIONS as $permission => $roles) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $permission,
                'guard_name' => 'api',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $permissionId = DB::table('permissions')->where('guard_name', 'api')->where('name', $permission)->value('id');
            $roleIds = DB::table('roles')->where('guard_name', 'api')->whereIn('name', $roles)->pluck('id');

            foreach ($roleIds as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->where('guard_name', 'api')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');

        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
