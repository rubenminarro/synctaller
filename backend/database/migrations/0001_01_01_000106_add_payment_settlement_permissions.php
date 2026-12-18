<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * CON-02a (docs/matriz-permisos.md, "Fase 3"; historial 2.192): crea los permisos de la acreditación de los cobros y se
 * los da a los roles de los talleres ya creados: el administrador todos y el cajero consultar, confirmar y rechazar.
 * Anular (P-4 del diseño) y aprobar una diferencia (SEG-04) son solo del administrador. `RolesAndPermissionsSeeder` los
 * crea en un taller nuevo, pero solo corre en el alta. En una base nueva todavía no hay roles: solo crea los permisos.
 */
return new class extends Migration
{
    /**
     * @var array<string, string[]>
     */
    private const PERMISSIONS = [
        'payment-settlements.index' => ['administrador', 'cajero'],
        'payment-settlements.show' => ['administrador', 'cajero'],
        'payment-settlements.confirm' => ['administrador', 'cajero'],
        'payment-settlements.reject' => ['administrador', 'cajero'],
        'payment-settlements.cancel' => ['administrador'],
        'payment-settlements.approve-difference' => ['administrador'],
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
