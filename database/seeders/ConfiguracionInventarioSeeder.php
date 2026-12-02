<?php

namespace Database\Seeders;

use App\Models\TipoInventario;
use Illuminate\Database\Seeder;

class ConfiguracionInventarioSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['Producto', 'PRODUCTO', 'Artículos destinados a la venta o distribución.', 'PRODUCTO'],
            ['Insumo', 'INSUMO', 'Materiales utilizados en la operación del hospital.', 'INSUMO'],
            ['Servicio', 'SERVICIO', 'Prestaciones y servicios ofrecidos por el hospital.', 'SERVICIO'],
            ['Consulta médica', 'CONSULTA', 'Servicios de consulta médica disponibles para recepción y caja.', 'SERVICIO'],
        ] as [$nombre, $clave, $descripcion, $tipoBase]) {
            TipoInventario::firstOrCreate(['clave' => $clave], [
                'nombre' => $nombre, 'descripcion' => $descripcion, 'tipo_base' => $tipoBase, 'activo' => true,
            ]);
        }
    }
}
