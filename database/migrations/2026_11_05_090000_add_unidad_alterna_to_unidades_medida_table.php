<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unidades_medida', function (Blueprint $table) {
            $table->foreignId('unidad_alterna_id')->nullable()->after('paso')
                ->constrained('unidades_medida')->nullOnDelete();
            $table->decimal('factor_alterna', 8, 2)->nullable()->after('unidad_alterna_id');
        });
    }

    public function down(): void
    {
        Schema::table('unidades_medida', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unidad_alterna_id');
            $table->dropColumn('factor_alterna');
        });
    }
};
