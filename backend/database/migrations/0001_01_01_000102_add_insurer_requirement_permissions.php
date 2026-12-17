<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * SIN-03 (docs/matriz-permisos.md, "Fase 4"; docs/diseno-sin-03.md): crea los permisos de los requisitos de las
 * aseguradoras y se los da a los roles de los talleres ya creados según la matriz. `RolesAndPermissionsSeeder` los crea en un
 * taller nuevo, pero solo corre en el alta. En una base nueva todavía no hay roles: solo crea los permisos.
 */
return new class extends Migration
{
    /**
     * @var array<string, string[]>
     */
    private const PERMISSIONS = [
        'insurer-requirements.index' => ['administrador', 'recepcionista', 'jefe-taller', 'cajero'],
        'insurer-requirements.store' => ['administrador', 'recepcionista'],
        'insurer-requirements.update' => ['administrador', 'recepcionista'],
        'insurer-requirements.destroy' => ['administrador', 'recepcionista'],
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
