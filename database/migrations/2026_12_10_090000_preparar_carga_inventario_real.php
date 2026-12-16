<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Carga del inventario real del taller (Excel "INVENTARIO SERVIREPARAR"):
 *
 * - `inventario.ubicacion` pasa de 20 a 100 caracteres: el taller ubica por
 *   descripción ("MESA NEGRA NIVEL #1", "ESTANTE DE PINTURA NEGRO"), no con el
 *   código PASILLO-ESTANTE-NIVEL que se había supuesto.
 * - Nuevo origen de movimiento `inventario_inicial`: el saldo con el que arranca
 *   cada ítem entra como lote (para que el costeo FIFO y el valor del inventario
 *   funcionen), pero no debe confundirse con una compra a proveedor.
 * - Categoría "Químicos y Filtros" (hoja propia del Excel real).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventario', function (Blueprint $table) {
            $table->string('ubicacion', 100)->nullable()->change();
        });

        DB::statement("ALTER TABLE movimientos_inventario MODIFY origen ENUM('ot','manual','entrada_proveedor','devolucion','ajuste_auditoria','despacho','prestamo','inventario_inicial') NOT NULL");

        if (! DB::table('categorias_inventario')->where('nombre', 'Químicos y Filtros')->exists()) {
            DB::table('categorias_inventario')->insert([
                'nombre' => 'Químicos y Filtros',
                'prefijo_codigo' => 'CON-',
                'activo' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::statement("UPDATE movimientos_inventario SET origen = 'entrada_proveedor' WHERE origen = 'inventario_inicial'");
        DB::statement("ALTER TABLE movimientos_inventario MODIFY origen ENUM('ot','manual','entrada_proveedor','devolucion','ajuste_auditoria','despacho','prestamo') NOT NULL");

        // No se recorta `ubicacion` a 20: truncaría ubicaciones reales ya cargadas.
    }
};
