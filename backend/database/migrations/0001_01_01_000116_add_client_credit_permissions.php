<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * COB-07 y COB-09 (docs/matriz-permisos.md, "Fase 2B"; diseño, sección 6; historial 2.202): crea los permisos de los
 * saldos a favor y se los da a los roles de los talleres ya creados: el administrador todos y el cajero consultar,
 * aplicar y devolver. Anular aplicaciones y devoluciones y dar de baja (`client-credits.cancel`) y aprobar las
 * operaciones de SEG-04 son solo del administrador. `client-credits.store` no se crea: no hay alta manual de saldos.
 * Las políticas `client_refund` y `client_credit_cancel` no se crean: sin fila, la operación vale `none`.
 * `RolesAndPermissionsSeeder` los crea en un taller nuevo, pero solo corre en el alta. En una base nueva todavía no hay
 * roles: solo crea los permisos.
 */
return new class extends Migration
{
    /**
     * @var array<string, string[]>
     */
    private const PERMISSIONS = [
        'client-credits.index' => ['administrador', 'cajero'],
        'client-credits.show' => ['administrador', 'cajero'],
        'client-credits.apply' => ['administrador', 'cajero'],
        'client-credits.refund' => ['administrador', 'cajero'],
        'client-credits.cancel' => ['administrador'],
        'client-credits.approve-cancel' => ['administrador'],
        'client-refunds.approve' => ['administrador'],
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
