<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * CON-03 (docs/matriz-permisos.md, "Fase 3"; diseño, sección 6; historial 2.196): crea los permisos de los lotes de pago
 * y se los da a los roles de los talleres ya creados: el administrador todos y el cajero consultar y registrar. Anular
 * (SEG-02) y aprobar la anulación (SEG-04) son solo del administrador. La política `payment_batch_cancel` no se crea:
 * sin fila, la operación vale `none`. La acreditación del lote usa los `payment-settlements.*` de CON-02a.
 * `RolesAndPermissionsSeeder` los crea en un taller nuevo, pero solo corre en el alta. En una base nueva todavía no hay
 * roles: solo crea los permisos.
 */
return new class extends Migration
{
    /**
     * @var array<string, string[]>
     */
    private const PERMISSIONS = [
        'payment-batches.index' => ['administrador', 'cajero'],
        'payment-batches.show' => ['administrador', 'cajero'],
        'payment-batches.store' => ['administrador', 'cajero'],
        'payment-batches.cancel' => ['administrador'],
        'payment-batches.approve-cancel' => ['administrador'],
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
