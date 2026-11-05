<?php

namespace Database\Seeders;

use App\Models\UnidadMedida;
use Illuminate\Database\Seeder;

class UnidadesMedidaSeeder extends Seeder
{
    /**
     * Catálogo fijo inicial de unidades de medida (spec 003), para evitar variantes
     * del mismo valor por error de digitación (ej. "galon" vs "Galón" vs "GAL").
     */
    public function run(): void
    {
        // 'paso' = incremento mínimo que se puede pedir de esa unidad fraccionable
        // (solo aplica al Galón y a Libra, que se piden en cuartos ¼). Metro y
        // Kilogramo ya NO usan fracciones de la unidad grande (confundía: "0.30 m"
        // o "0.25 kg" no es como se piensa en el taller) — en vez de eso tienen una
        // "unidad alterna" más chica (Centímetro, Gramo) para pedir en esa escala
        // directamente. Ver UnidadMedida::unidadAlterna() e
        // input-cantidad-insumo.blade.php.
        $unidades = [
            'Unidad' => ['abreviatura' => 'und', 'fraccionable' => false, 'paso' => 1],
            'Galón' => ['abreviatura' => 'gal', 'fraccionable' => true, 'paso' => 0.25],
            'Litro' => ['abreviatura' => 'lt', 'fraccionable' => true, 'paso' => 0.25],
            'Metro' => ['abreviatura' => 'm', 'fraccionable' => false, 'paso' => 1],
            'Centímetro' => ['abreviatura' => 'cm', 'fraccionable' => false, 'paso' => 1],
            'Gramo' => ['abreviatura' => 'g', 'fraccionable' => false, 'paso' => 1],
            'Onza' => ['abreviatura' => 'oz', 'fraccionable' => false, 'paso' => 1],
            'Libra' => ['abreviatura' => 'lb', 'fraccionable' => true, 'paso' => 0.25],
            'Kilogramo' => ['abreviatura' => 'kg', 'fraccionable' => false, 'paso' => 1],
            'Caja' => ['abreviatura' => 'caja', 'fraccionable' => false, 'paso' => 1],
            'Par' => ['abreviatura' => 'par', 'fraccionable' => false, 'paso' => 1],
            'Rollo' => ['abreviatura' => 'rollo', 'fraccionable' => false, 'paso' => 1],
        ];

        foreach ($unidades as $nombre => $datos) {
            UnidadMedida::updateOrCreate(['nombre' => $nombre], $datos);
        }

        // Unidades alternas: cuántas unidades chicas equivalen a 1 de la grande.
        $alternas = [
            'Metro' => ['alterna' => 'Centímetro', 'factor' => 100],
            'Kilogramo' => ['alterna' => 'Gramo', 'factor' => 1000],
        ];

        foreach ($alternas as $nombre => $datos) {
            $unidad = UnidadMedida::where('nombre', $nombre)->first();
            $alterna = UnidadMedida::where('nombre', $datos['alterna'])->first();

            if ($unidad && $alterna) {
                $unidad->update(['unidad_alterna_id' => $alterna->id, 'factor_alterna' => $datos['factor']]);
            }
        }
    }
}
