<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * FAC-03 (docs/matriz-permisos.md, historial 2.165): crea los permisos de la verificación y de los adjuntos de las notas
 * de crédito y se los da a los roles de los talleres ya creados, según la matriz. `RolesAndPermissionsSeeder` los crea
 * en un taller nuevo, pero solo corre en el alta. En una base nueva todavía no hay roles: solo crea los permisos.
 */
return new class extends Migration
{
    /** Permiso => roles que lo reciben. */
    private const PERMISSIONS = [
        'invoice-credit-notes.verify' => ['administrador'],
        'credit-note-documents.store' => ['administrador', 'cajero'],
        'credit-note-documents.download' => ['administrador', 'cajero'],
        'credit-note-documents.destroy' => ['administrador'],
    ];

    public function up(): void
    {
        $now = now();

        foreach (array_keys(self::PERMISSIONS) as $permission) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $permission,
                'guard_name' => 'api',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $permissionIds = DB::table('permissions')
            ->where('guard_name', 'api')
            ->whereIn('name', array_keys(self::PERMISSIONS))
            ->pluck('id', 'name');
        $roleIds = DB::table('roles')->where('guard_name', 'api')->pluck('id', 'name');

        foreach (self::PERMISSIONS as $permission => $roles) {
            foreach ($roles as $role) {
                if (isset($roleIds[$role])) {
                    DB::table('role_has_permissions')->insertOrIgnore([
                        'permission_id' => $permissionIds[$permission],
                        'role_id' => $roleIds[$role],
                    ]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')
            ->where('guard_name', 'api')
            ->whereIn('name', array_keys(self::PERMISSIONS))
            ->pluck('id');

        DB::table('role_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
