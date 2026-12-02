<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Descripción libre por línea de cotización (detalle que se imprime bajo el
 * nombre del ítem) y dirección de entrega propia de la cotización, que suele
 * ser distinta a la dirección registrada del cliente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('detalle_cotizacion', function (Blueprint $table) {
            $table->text('descripcion')->nullable()->after('origen');
        });

        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->string('direccion_entrega', 255)->nullable()->after('fecha_promesa_entrega');
        });
    }

    public function down(): void
    {
        Schema::table('detalle_cotizacion', function (Blueprint $table) {
            $table->dropColumn('descripcion');
        });

        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->dropColumn('direccion_entrega');
        });
    }
};
