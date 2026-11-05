<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UnidadMedida extends Model
{
    /** @use HasFactory<\Database\Factories\UnidadMedidaFactory> */
    use HasFactory;

    protected $table = 'unidades_medida';

    protected $fillable = [
        'nombre', 'abreviatura', 'activo', 'fraccionable', 'paso', 'unidad_alterna_id', 'factor_alterna',
    ];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
            'fraccionable' => 'boolean',
            'paso' => 'decimal:2',
            'factor_alterna' => 'decimal:2',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(Inventario::class, 'unidad_medida_id');
    }

    /**
     * Unidad "pequeña" en la que también se puede pedir este insumo en la OT
     * (ej. Metro → Centímetro, Kilogramo → Gramo), para no forzar al usuario a
     * pensar en decimales de la unidad grande. `factor_alterna` = cuántas
     * unidades alternas equivalen a 1 de esta unidad (100 cm = 1 m).
     */
    public function unidadAlterna(): BelongsTo
    {
        return $this->belongsTo(self::class, 'unidad_alterna_id');
    }

    public function scopeActivas(Builder $query): Builder
    {
        return $query->where('activo', true);
    }

    public function scopeFraccionables(Builder $query): Builder
    {
        return $query->where('fraccionable', true);
    }
}
