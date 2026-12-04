<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('servicios', function (Blueprint $table) {
            $table->string('modalidad_cobro', 20)->nullable();
        });
        $tipos = DB::table('tipos_inventario')->where('tipo_base', 'SERVICIO')->get(['id', 'clave', 'nombre'])
            ->filter(fn (object $tipo): bool => Str::upper(Str::ascii(Str::squish($tipo->nombre))) === 'EQUIPOS MEDICOS'
                || Str::upper(Str::ascii(Str::squish($tipo->clave))) === 'EQUIPOS MEDICOS')->pluck('id');
        $unidadesPorHora = DB::table('unidades_inventario')->get(['id', 'nombre'])
            ->filter(fn (object $unidad): bool => (bool) preg_match('/^(hora|horas|hr|hrs)$/i', trim($unidad->nombre)))->pluck('id');
        DB::table('servicios')->whereIn('tipo_id', $tipos)->update(['modalidad_cobro' => 'USO_UNICO']);
        DB::table('servicios')->whereIn('tipo_id', $tipos)->whereIn('unidad_id', $unidadesPorHora)->update(['modalidad_cobro' => 'POR_HORA']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('servicios', function (Blueprint $table) {
            $table->dropColumn('modalidad_cobro');
        });
    }
};
