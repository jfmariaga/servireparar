<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Ciudad/sede de cotización. `codigo` es el prefijo del consecutivo
 * (`BAQ-0446`); se pueden agregar nuevas desde la pantalla de la cotización.
 */
class SedeCotizacion extends Model
{
    protected $table = 'sedes_cotizacion';

    protected $fillable = ['codigo', 'nombre', 'activo'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function scopeActivas(Builder $query): Builder
    {
        return $query->where('activo', true);
    }

    /** @return array<string, string> codigo => nombre */
    public static function opciones(): array
    {
        return static::activas()->orderBy('id')->pluck('nombre', 'codigo')->all();
    }
}
