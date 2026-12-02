<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ticket (referencia opcional del cliente) y observación libre de la
 * cotización (ej. "Se entrega 5 días hábiles después de la OC"). Ambos se
 * imprimen en el PDF.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->string('ticket', 100)->nullable()->after('sede');
            $table->text('observacion')->nullable()->after('direccion_entrega');
        });
    }

    public function down(): void
    {
        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->dropColumn(['ticket', 'observacion']);
        });
    }
};
