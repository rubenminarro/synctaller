<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FAC-08 (historial 2.168; N-2.3, historial 2.160): establecimientos con dirección propia. Se enlazan con el timbrado
 * por el código (`invoice_stamps.establishment`), sin clave foránea: los timbrados existentes no cambian. La casa
 * matriz no se registra: usa el domicilio principal del taller.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('establishments', function (Blueprint $table) {
            $table->id();
            $table->char('code', 3)->unique();
            $table->string('name', 120)->nullable();
            $table->string('address', 255);
            $table->string('city', 120)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('establishments');
    }
};
