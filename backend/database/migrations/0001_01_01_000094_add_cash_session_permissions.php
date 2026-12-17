<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * COB-02 a COB-04 (docs/matriz-permisos.md, "Fase 2A"; historial 2.171): crea los permisos de las sesiones y los
 * movimientos de caja, y el de aprobar un cierre con diferencia (SEG-04), y se los da a los roles de los talleres ya
 * creados según la matriz. `RolesAndPermissionsSeeder` los crea en un taller nuevo, pero solo corre en el alta. En una
 * base nueva todavía no hay roles: solo crea los permisos.
 */
return new class extends Migration
{
    /**
     * @var array<string, string[]>
     */
    private const PERMISSIONS = [
        'cash-sessions.index' => ['administrador', 'cajero'],
        'cash-sessions.show' => ['administrador', 'cajero'],
        'cash-sessions.open' => ['administrador', 'cajero'],
        'cash-sessions.close' => ['administrador', 'cajero'],
        'cash-sessions.approve-difference' => ['administrador'],
        'cash-movements.store' => ['administrador', 'cajero'],
        'cash-movements.cancel' => ['administrador'],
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
