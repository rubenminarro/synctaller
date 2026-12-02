<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Registro de lo que el catálogo inicial ya sembró en el taller (historial 2.116; reglas 6.35). Cada ítem del catálogo
 * (`database/data/catalog`) tiene una clave estable; si la clave está acá, la resincronización no lo vuelve a crear
 * aunque el taller lo haya renombrado, desactivado o borrado. `record_id` es el registro que se creó o se adoptó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_seeds', function (Blueprint $table) {
            $table->id();
            $table->string('key', 150)->unique();
            $table->string('table', 64);
            $table->unsignedBigInteger('record_id')->nullable();
            $table->timestamp('seeded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_seeds');
    }
};
