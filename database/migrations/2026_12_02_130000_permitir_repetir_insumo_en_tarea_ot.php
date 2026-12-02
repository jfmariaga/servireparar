<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una tarea en curso puede pedir más de un insumo que Bodega ya le entregó
 * (ej. 2 discos más): eso es una línea + solicitud nuevas, no un cambio de la
 * ya entregada. Por eso se quita el único (detalle_ot_id, inventario_id).
 * Se crea antes un índice simple para la llave foránea de detalle_ot_id, que
 * en MySQL usaba el índice único.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('detalle_ot_insumos', function (Blueprint $table) {
            $table->index('detalle_ot_id', 'detalle_ot_insumos_detalle_ot_id_index');
        });

        Schema::table('detalle_ot_insumos', function (Blueprint $table) {
            $table->dropUnique(['detalle_ot_id', 'inventario_id']);
        });
    }

    public function down(): void
    {
        Schema::table('detalle_ot_insumos', function (Blueprint $table) {
            $table->unique(['detalle_ot_id', 'inventario_id']);
        });

        Schema::table('detalle_ot_insumos', function (Blueprint $table) {
            $table->dropIndex('detalle_ot_insumos_detalle_ot_id_index');
        });
    }
};
