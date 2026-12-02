<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los servicios de una cotización pasan a ser texto libre (ya no se eligen de
 * la maestra `servicios`). Se copia el nombre del servicio a las líneas
 * existentes para que las cotizaciones antiguas sigan mostrándolo igual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('detalle_cotizacion', function (Blueprint $table) {
            $table->string('nombre', 255)->nullable()->after('inventario_id');
        });

        DB::table('detalle_cotizacion')
            ->where('tipo_item', 'servicio')
            ->whereNotNull('servicio_id')
            ->orderBy('id')
            ->each(function ($detalle) {
                DB::table('detalle_cotizacion')->where('id', $detalle->id)->update([
                    'nombre' => DB::table('servicios')->where('id', $detalle->servicio_id)->value('nombre'),
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('detalle_cotizacion', function (Blueprint $table) {
            $table->dropColumn('nombre');
        });
    }
};
