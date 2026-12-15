<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * FAC-01 (docs/matriz-permisos.md, historial 2.162): crea el permiso del reporte de documentos sin copia del emisor y se lo
 * da al rol `administrador` de los talleres ya creados. `RolesAndPermissionsSeeder` lo crea en un taller nuevo, pero
 * solo corre en el alta. En una base nueva todavía no hay roles: solo crea el permiso y el seeder se lo da al
 * administrador.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'reports.issuer-snapshots',
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::PERMISSIONS as $permission) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $permission,
                'guard_name' => 'api',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleId = DB::table('roles')->where('name', 'administrador')->where('guard_name', 'api')->value('id');

        if ($roleId !== null) {
            DB::table('permissions')
                ->where('guard_name', 'api')
                ->whereIn('name', self::PERMISSIONS)
                ->pluck('id')
                ->each(fn ($permissionId) => DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                ]));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')
            ->where('guard_name', 'api')
            ->whereIn('name', self::PERMISSIONS)
            ->pluck('id');

        DB::table('role_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
