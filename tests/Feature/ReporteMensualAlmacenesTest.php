<?php

namespace Tests\Feature;

use App\Flows\Usuarios\Models\UsuarioSistema;
use App\Models\AlmacenInventario;
use App\Models\CarritoVenta;
use App\Models\IngresoStock;
use App\Models\LoteItem;
use Database\Seeders\GestionAccesosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReporteMensualAlmacenesTest extends TestCase
{
    use RefreshDatabase;

    private function administrador(): void
    {
        $this->seed(GestionAccesosSeeder::class);
        $this->actingAs(UsuarioSistema::factory()->conRol()->create(), 'contable');
    }

    private function salida(CarritoVenta $venta, LoteItem $lote, AlmacenInventario $almacen, float $cantidad, string $fecha = '2026-11-10 12:00:00'): void
    {
        DB::table('ventas_clinicas_salidas')->insert(['venta_id' => $venta->id, 'lote_id' => $lote->id,
            'almacen_id' => $almacen->id, 'cantidad' => $cantidad, 'created_at' => $fecha, 'updated_at' => $fecha]);
    }

    public function test_totaliza_el_mes_y_ventas_por_almacen_sin_contar_anuladas_consumos_o_traspasos_como_ventas(): void
    {
        $this->administrador();
        config(['app.timezone' => 'UTC']);
        $origen = AlmacenInventario::factory()->create();
        $destino = AlmacenInventario::factory()->create();
        $lote = LoteItem::factory()->create();
        $otro = LoteItem::factory()->create();
        $venta = CarritoVenta::factory()->create();
        $this->salida($venta, $lote, $origen, 2.125);
        $this->salida($venta, $otro, $origen, 1.5);
        $this->salida($venta, $lote, $destino, 4.25);
        $this->salida(CarritoVenta::factory()->create(['estado' => 'ANULADA']), $lote, $origen, 99);
        $this->salida($venta, $lote, $origen, 77, '2026-11-01 03:59:59');
        $this->salida($venta, $lote, $origen, 88, '2026-12-01 04:00:00');
        $ingreso = IngresoStock::factory()->create(['almacen_id' => $origen->id, 'fecha' => '2026-11-01']);
        $ingreso->detalles()->create(['lote_id' => $lote->id, 'cantidad' => 10, 'costo_unitario' => 1, 'subtotal' => 10, 'datos' => []]);
        DB::table('clinico_consumos_inventario')->insert(['id' => (string) Str::uuid(), 'emergencia_id' => (string) Str::uuid(), 'usuario_id' => (string) Str::uuid(), 'almacen_id' => $origen->id, 'item_id' => $lote->item_id, 'cantidad' => 0.5, 'huella' => str_repeat('a', 64), 'datos_clinicos' => '{}', 'lotes' => '[]', 'created_at' => '2026-11-15 12:00:00', 'updated_at' => '2026-11-15 12:00:00']);
        DB::table('clinico_solicitudes_insumos')->insert(['id' => (string) Str::uuid(), 'solicitado_por' => (string) Str::uuid(), 'solicitante' => 'Prueba', 'almacen_destino_id' => $destino->id, 'almacen_origen_id' => $origen->id, 'estado' => 'dispensada', 'detalles' => '[]', 'movimientos' => json_encode([['item_id' => $lote->item_id, 'cantidad' => 3]]), 'dispensado_en' => '2026-11-20 12:00:00']);

        $respuesta = $this->getJson('/api/v1/stock/reporte-mensual?mes=2026-11')->assertOk()
            ->assertJsonPath('resumen.vendidas', 7.875)->assertJsonPath('resumen.ventas', 1)
            ->assertJsonPath('resumen.entradas', 13)->assertJsonPath('resumen.salidas', 11.375)
            ->assertJsonPath('resumen.consumos', 0.5)->assertJsonCount(7, 'movimientos');

        $almacenes = collect($respuesta->json('porAlmacen'))->keyBy('id');
        $this->assertSame(3.625, $almacenes[$origen->id]['vendidas']);
        $this->assertSame(4.25, $almacenes[$destino->id]['vendidas']);
        $this->assertSame(1, $almacenes[$origen->id]['ventas']);
        $this->assertSame(1, $almacenes[$destino->id]['ventas']);
        $this->assertSame(3, count($respuesta->json('porItem')));
        $this->assertSame($lote->item->nombre_comercial, collect($respuesta->json('movimientos'))->firstWhere('origen', 'Compra')['item']);
        $this->getJson('/api/v1/stock/reporte-mensual?mes=2026-11&almacen_id='.$destino->id)->assertOk()
            ->assertJsonPath('resumen.vendidas', 4.25)->assertJsonPath('resumen.entradas', 3)->assertJsonCount(1, 'porAlmacen');
    }

    public function test_pagina_sin_recortar_resumen_y_cuenta_ventas_distintas_con_codigo_repetido(): void
    {
        $this->administrador();
        $almacen = AlmacenInventario::factory()->create();
        $lote = LoteItem::factory()->create();
        $venta = CarritoVenta::factory()->create();
        for ($i = 0; $i < 51; $i++) {
            $this->salida($venta, $lote, $almacen, 0.125);
        }
        $otraVenta = CarritoVenta::factory()->create(['codigo' => $venta->codigo]);
        $this->salida($otraVenta, $lote, $almacen, 1);

        $this->getJson('/api/v1/stock/reporte-mensual?mes=2026-11&page=2')->assertOk()
            ->assertJsonCount(2, 'movimientos')->assertJsonPath('resumen.vendidas', 7.375)
            ->assertJsonPath('resumen.ventas', 2)->assertJsonPath('porItem.0.vendidas', 7.375)
            ->assertJsonPath('paginacion.total', 52)->assertJsonPath('paginacion.ultima', 2);
    }

    public function test_restringe_el_reporte_a_los_almacenes_asignados(): void
    {
        $this->seed(GestionAccesosSeeder::class);
        $rol = (string) Str::uuid();
        $sistema = DB::table('sistemas')->where('codigo', 'CONTABLE')->value('id');
        DB::table('roles')->insert(['id' => $rol, 'codigo' => 'OPERADOR_REPORTE', 'nombre' => 'Operador', 'activo' => true]);
        DB::table('rol_sistema')->insert(['rol_id' => $rol, 'sistema_id' => $sistema]);
        DB::table('permiso_rol')->insert(['rol_id' => $rol, 'permiso_id' => DB::table('permisos')->where('codigo', 'INVENTARIO_VER')->where('sistema_id', $sistema)->value('id')]);
        $usuario = UsuarioSistema::factory()->conRol('OPERADOR_REPORTE')->create();
        $propio = AlmacenInventario::factory()->create();
        $ajeno = AlmacenInventario::factory()->create(['sucursal_id' => $propio->sucursal_id]);
        $usuario->sucursalesAsignadas()->attach($propio->sucursal_id);
        $usuario->almacenesAsignados()->attach($propio->id);
        $lote = LoteItem::factory()->create();
        $venta = CarritoVenta::factory()->create();
        $this->salida($venta, $lote, $propio, 2);
        $this->salida($venta, $lote, $ajeno, 99);
        $this->actingAs($usuario, 'contable');

        $this->getJson('/api/v1/stock/reporte-mensual?mes=2026-11')->assertOk()
            ->assertJsonPath('resumen.vendidas', 2)->assertJsonCount(1, 'movimientos')
            ->assertJsonCount(1, 'almacenes')->assertJsonCount(1, 'porAlmacen')->assertJsonCount(1, 'porItem');
        $this->getJson('/api/v1/stock/reporte-mensual?mes=2026-11&almacen_id='.$ajeno->id)->assertForbidden();
    }

    public function test_exige_sesion_permiso_y_un_mes_valido(): void
    {
        $this->getJson('/api/v1/stock/reporte-mensual')->assertUnauthorized();
        $this->administrador();
        $this->getJson('/api/v1/stock/reporte-mensual?mes=2026-13')->assertUnprocessable()->assertJsonValidationErrors('mes');
        $this->getJson('/api/v1/stock/reporte-mensual?mes=2026-11&page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
        $this->getJson('/api/v1/stock/reporte-mensual?mes=2026-11&almacen_id=-1')->assertUnprocessable()->assertJsonValidationErrors('almacen_id');
        DB::table('permiso_rol')->whereIn('permiso_id', DB::table('permisos')->whereIn('codigo', ['INVENTARIO_VER', 'INVENTARIO_GESTIONAR'])->select('id'))->delete();

        $this->getJson('/api/v1/stock/reporte-mensual?mes=2026-11')->assertForbidden();
    }

    public function test_mes_sin_movimientos_muestra_ceros_y_conserva_almacenes(): void
    {
        $this->administrador();
        $almacen = AlmacenInventario::factory()->create();

        $this->getJson('/api/v1/stock/reporte-mensual?mes=2026-11')->assertOk()
            ->assertJsonPath('resumen.vendidas', 0)->assertJsonPath('resumen.ventas', 0)
            ->assertJsonPath('paginacion.total', 0)->assertJsonCount(0, 'movimientos')
            ->assertJsonCount(0, 'porItem')->assertJsonPath('porAlmacen.0.id', $almacen->id);
    }
}
