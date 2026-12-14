<?php

namespace App\Models;

use Database\Factories\AlmacenInventarioFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class AlmacenInventario extends Model
{
    /** @use HasFactory<AlmacenInventarioFactory> */
    use HasFactory;

    protected $table = 'almacenes_inventario';

    protected $fillable = ['nombre', 'codigo', 'sucursal_id', 'tipos_item', 'activo'];

    public static function generarCodigo(): string
    {
        return 'ALM-'.Str::upper(Str::random(20));
    }

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'tipos_item' => 'array'];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(SucursalInventario::class, 'sucursal_id');
    }

    public function existencias(): HasMany
    {
        return $this->hasMany(ExistenciaLote::class, 'almacen_id');
    }

    public function cajas(): BelongsToMany
    {
        return $this->belongsToMany(Caja::class, 'almacen_caja', 'almacen_id', 'caja_id');
    }
}
