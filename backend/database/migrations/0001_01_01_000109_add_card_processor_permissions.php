<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * CON-02b (docs/matriz-permisos.md, "Fase 3"; historial 2.194): crea los permisos de las procesadoras de tarjeta (P-3
 * del diseño) y se los da a los roles de los talleres ya creados: el administrador todos y el cajero consultar.
 * Configurarlas es solo del administrador, como las cuentas bancarias. Las liquidaciones usan los permisos
 * `payment-settlements.*` de CON-02a. `RolesAndPermissionsSeeder` los crea en un taller nuevo, pero solo corre en el
 * alta. En una base nueva todavía no hay roles: solo crea los permisos.
 */
return new class extends Migration
{
    /**
     * @var array<string, string[]>
     */
    private const PERMISSIONS = [
        'card-processors.index' => ['administrador', 'cajero'],
        'card-processors.show' => ['administrador', 'cajero'],
        'card-processors.store' => ['administrador'],
        'card-processors.update' => ['administrador'],
        'card-processors.destroy' => ['administrador'],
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
