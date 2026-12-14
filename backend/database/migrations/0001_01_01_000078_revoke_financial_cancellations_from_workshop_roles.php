<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * SEG-02 (docs/matriz-permisos.md, aprobada en D-13): registrar no es anular. Les quita a los roles `cajero` y
 * `deposito` de los talleres ya creados los permisos de anular documentos financieros, que desde ahora son solo del
 * administrador. `RolesAndPermissionsSeeder` ya no los asigna, pero corre solo al dar de alta un taller, y volver a
 * correrlo pisaría lo que cada taller ajustó en sus roles: esta migración quita solo esos permisos de esos roles. Si
 * un taller los vuelve a asignar desde la pantalla de roles, quedan (decisión del usuario, historial 2.153). En una
 * base nueva no hay roles todavía y no hace nada.
 */
return new class extends Migration
{
    private const REVOKED = [
        'cajero' => [
            'invoices.cancel',
            'invoice-credit-notes.cancel',
            'invoice-withholdings.cancel',
            'payments.cancel',
            'supplier-payments.cancel',
        ],
        'deposito' => [
            'purchases.cancel',
        ],
    ];

    public function up(): void
    {
        foreach (self::REVOKED as $role => $permissions) {
            $roleId = DB::table('roles')->where('name', $role)->where('guard_name', 'api')->value('id');

            if ($roleId === null) {
                continue;
            }

            $permissionIds = DB::table('permissions')
                ->where('guard_name', 'api')
                ->whereIn('name', $permissions)
                ->pluck('id');

            DB::table('role_has_permissions')
                ->where('role_id', $roleId)
                ->whereIn('permission_id', $permissionIds)
                ->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Devuelve los permisos a los roles, como estaban antes de SEG-02.
     */
    public function down(): void
    {
        foreach (self::REVOKED as $role => $permissions) {
            $roleId = DB::table('roles')->where('name', $role)->where('guard_name', 'api')->value('id');

            if ($roleId === null) {
                continue;
            }

            DB::table('permissions')
                ->where('guard_name', 'api')
                ->whereIn('name', $permissions)
                ->pluck('id')
                ->each(fn ($permissionId) => DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                ]));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
