<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Taller de demostración (historial 2.116; reglas 6.35): solo en uno marcado se cargan en producción los datos de
 * ejemplo. Se marca en el alta (`tenants:create --demo`) y no se cambia después: un taller demo no pasa a comercial.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('is_demo');
        });
    }
};
