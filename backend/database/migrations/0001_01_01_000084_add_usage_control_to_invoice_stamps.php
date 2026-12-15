<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FAC-02 (historial 2.164): rango del timbrado y marcas de sus avisos internos.
 *
 * `first_number` es el primer número del rango: el próximo número del alta, que después no se edita. En los timbrados
 * existentes se toma el menor número que usaron sus facturas o, si no tienen, su próximo número actual (por INT-02 un
 * timbrado no siempre empieza en 1). `last_number`, el número final autorizado, es opcional y no se completa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_stamps', function (Blueprint $table) {
            $table->unsignedInteger('first_number')->default(1)->after('expedition_point');
            $table->unsignedInteger('last_number')->nullable()->after('first_number');
            $table->timestamp('expiry_alerted_at')->nullable()->after('is_active');
            $table->timestamp('usage_alerted_at')->nullable()->after('expiry_alerted_at');
        });

        foreach (DB::table('invoice_stamps')->get(['id', 'next_number']) as $stamp) {
            $used = DB::table('invoices')
                ->where('invoice_stamp_id', $stamp->id)
                ->whereNotNull('number')
                ->pluck('number')
                ->map(fn (string $number) => (int) substr($number, strrpos($number, '-') + 1));

            DB::table('invoice_stamps')->where('id', $stamp->id)->update([
                'first_number' => $used->isEmpty() ? $stamp->next_number : $used->min(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('invoice_stamps', function (Blueprint $table) {
            $table->dropColumn(['first_number', 'last_number', 'expiry_alerted_at', 'usage_alerted_at']);
        });
    }
};
