<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las sedes (ciudades) de cotización pasan de config a base de datos para
 * que el usuario pueda agregar ciudades nuevas desde la propia cotización.
 * La sigla es el prefijo del consecutivo (`BAQ-0446`), por eso se amplía la
 * columna `cotizaciones.sede` a 5 caracteres.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sedes_cotizacion', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 5)->unique();
            $table->string('nombre', 60);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        $ahora = now();
        DB::table('sedes_cotizacion')->insert(array_map(fn ($codigo, $nombre) => [
            'codigo' => $codigo,
            'nombre' => $nombre,
            'activo' => true,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ], array_keys(self::SEDES_INICIALES), self::SEDES_INICIALES));

        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->string('sede', 5)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->string('sede', 3)->nullable()->change();
        });

        Schema::dropIfExists('sedes_cotizacion');
    }

    private const SEDES_INICIALES = [
        'CTG' => 'Cartagena',
        'BAQ' => 'Barranquilla',
        'SMR' => 'Santa Marta',
        'MTR' => 'Montería',
        'RCH' => 'Riohacha',
    ];
};
