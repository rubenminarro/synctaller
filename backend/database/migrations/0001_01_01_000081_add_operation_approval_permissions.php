<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * SEG-04 (docs/matriz-permisos.md, sección "Fase 0, SEG-04"): crea los permisos de la autorización adicional y se los
 * da al rol `administrador` de los talleres ya creados. `RolesAndPermissionsSeeder` los crea en un taller nuevo, pero
 * solo corre en el alta. Los 3 permisos de las operaciones de la Fase 2 se crean con su fase (P-6, historial 2.156).
 * En una base nueva todavía no hay roles: solo crea los permisos y el seeder se los da al administrador.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'operation-policies.index',
        'operation-policies.update',
        'operation-approvals.index',
        'operation-approvals.show',
        'invoices.approve-cancel',
        'payments.approve-cancel',
        'invoice-credit-notes.approve-cancel',
        'invoice-withholdings.approve-cancel',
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
