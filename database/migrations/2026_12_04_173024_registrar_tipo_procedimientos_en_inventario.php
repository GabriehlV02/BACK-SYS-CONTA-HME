<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('tipos_inventario')->insertOrIgnore([
            'id' => 'f0bc27fe-dde2-4a56-9f65-b3adc50ca8f5',
            'nombre' => 'PROCEDIMIENTOS', 'clave' => 'PROCEDIMIENTOS',
            'descripcion' => 'PROCEDIMIENTOS MÉDICOS Y DE ENFERMERÍA',
            'tipo_base' => 'SERVICIO', 'activo' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('tipos_inventario')
            ->where('id', 'f0bc27fe-dde2-4a56-9f65-b3adc50ca8f5')
            ->whereNotIn('id', DB::table('servicios')->select('tipo_id'))
            ->whereNotIn('id', DB::table('productos_base')->select('tipo_id'))
            ->delete();
    }
};
