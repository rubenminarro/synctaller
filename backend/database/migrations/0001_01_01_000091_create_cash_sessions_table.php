<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COB-02 (docs/diseno-cob-caja.md, historial 2.171): sesiones de caja. `open_register_id` repite la caja mientras la
 * sesión no está cerrada y queda en `null` al cerrar: su índice único garantiza una sola sesión sin cerrar por caja en
 * la base, también en MySQL, y no solo en el código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_register_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->unsignedBigInteger('open_register_id')->nullable()->unique();
            $table->decimal('opening_amount', 14, 2);
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('opened_at');
            $table->decimal('expected_cash', 14, 2)->nullable();
            $table->decimal('counted_cash', 14, 2)->nullable();
            $table->decimal('difference', 14, 2)->nullable();
            $table->text('difference_reason')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            $table->index(['cash_register_id', 'status']);
            $table->index('opened_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_sessions');
    }
};
