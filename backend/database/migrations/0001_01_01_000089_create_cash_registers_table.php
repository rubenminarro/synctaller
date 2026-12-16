<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COB-01 (docs/diseno-cob-caja.md, historial 2.170): cajas o puestos y sus usuarios autorizados. Operar una caja exige
 * el permiso y figurar entre sus autorizados; las sesiones llegan con COB-02.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_registers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('cash_register_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_register_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['cash_register_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_register_user');
        Schema::dropIfExists('cash_registers');
    }
};
