<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CON-02b (docs/diseno-con-02.md, regla 8; historial 2.194): procesadoras de tarjeta. Solo el catálogo: las
 * liquidaciones que la usan están en la migración siguiente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_processors', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('tax_id', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_processors');
    }
};
