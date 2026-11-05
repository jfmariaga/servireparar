<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unidades_medida', function (Blueprint $table) {
            $table->decimal('paso', 6, 2)->default(1)->after('fraccionable');
        });

        DB::table('unidades_medida')->where('fraccionable', true)->update(['paso' => 0.25]);
    }

    public function down(): void
    {
        Schema::table('unidades_medida', function (Blueprint $table) {
            $table->dropColumn('paso');
        });
    }
};
