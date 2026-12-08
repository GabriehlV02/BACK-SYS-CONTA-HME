<?php

namespace Tests\Feature;

use App\Flows\Usuarios\Models\UsuarioSistema;
use App\Models\AlmacenInventario;
use App\Models\CarritoVenta;
use App\Models\ExistenciaLote;
use App\Models\IngresoStock;
use App\Models\ItemInventario;
use App\Models\LoteItem;
use Database\Seeders\GestionAccesosSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockBajoTest extends TestCase
{
    use RefreshDatabase;

    private function administrador(): void
    {
        $this->seed(GestionAccesosSeeder::class);
        $this->actingAs(UsuarioSistema::factory()->conRol()->create(), 'contable');
    }

    public function test_exige_sesion_y_permiso_para_stock_y_movimientos(): void
    {
        $this->getJson('/api/v1/stock/bajo')->assertUnauthorized();
        $this->getJson('/api/v1/stock/items/1/movimientos')->assertUnauthorized();
        $this->administrador();
        DB::table('permiso_rol')->whereIn('permiso_id', DB::table('permisos')->whereIn('codigo', ['INVENTARIO_VER', 'INVENTARIO_GESTIONAR'])->select('id'))->delete();
        $this->getJson('/api/v1/stock/bajo')->assertForbidden();
    }

    public function test_suma_lotes_por_item_y_filtra_por_umbral_sin_modificar_stock(): void
    {
        $this->administrador();
        $bajo = ItemInventario::factory()->create();
        $almacen = AlmacenInventario::factory()->create();
        foreach ([2.125, 3.5] as $cantidad) {
            ExistenciaLote::factory()->create(['lote_id' => LoteItem::factory()->create(['item_id' => $bajo->id])->id, 'almacen_id' => $almacen->id, 'cantidad' => $cantidad]);
        }
        $alto = ItemInventario::factory()->create();
        ExistenciaLote::factory()->create(['lote_id' => LoteItem::factory()->create(['item_id' => $alto->id])->id, 'cantidad' => 20]);
        $agotado = ItemInventario::factory()->create();

        $respuesta = $this->getJson('/api/v1/stock/bajo?umbral=6')->assertOk()->assertJsonPath('total', 2);

        $filas = collect($respuesta->json('data'))->keyBy('id');
        $this->assertSame(5.625, $filas[$bajo->id]['stock']);
        $this->assertSame(0, $filas[$agotado->id]['stock']);
        $this->assertDatabaseCount('existencias_lote', 3);
        $this->getJson('/api/v1/stock/bajo?umbral=5')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_detalle_agrupa_compras_ventas_y_consumos_sin_contar_ventas_sin_salida(): void
    {
        $this->administrador();
        $lote = LoteItem::factory()->create();
        $almacen = AlmacenInventario::factory()->create();
        ExistenciaLote::factory()->create(['lote_id' => $lote->id, 'almacen_id' => $almacen->id, 'cantidad' => 4]);
        $ingreso = IngresoStock::factory()->create(['almacen_id' => $almacen->id, 'fecha' => '2026-11-02']);
        $ingreso->detalles()->create(['lote_id' => $lote->id, 'cantidad' => 10.5, 'costo_unitario' => 1, 'subtotal' => 10.5, 'datos' => []]);
        $venta = CarritoVenta::factory()->create(['estado' => 'COMPLETADA']);
        DB::table('ventas_clinicas_salidas')->insert(['venta_id' => $venta->id, 'lote_id' => $lote->id, 'almacen_id' => $almacen->id, 'cantidad' => 2.125, 'created_at' => '2026-11-03 15:00:00', 'updated_at' => '2026-11-03 15:00:00']);
        $anulada = CarritoVenta::factory()->create(['estado' => 'ANULADA']);
        DB::table('ventas_clinicas_salidas')->insert(['venta_id' => $anulada->id, 'lote_id' => $lote->id, 'almacen_id' => $almacen->id, 'cantidad' => 99, 'created_at' => '2026-11-03 15:00:00', 'updated_at' => '2026-11-03 15:00:00']);
        DB::table('clinico_consumos_inventario')->insert(['id' => (string) Str::uuid(), 'emergencia_id' => (string) Str::uuid(), 'usuario_id' => (string) Str::uuid(), 'almacen_id' => $almacen->id, 'item_id' => $lote->item_id, 'cantidad' => 1.25, 'huella' => str_repeat('a', 64), 'datos_clinicos' => '{}', 'lotes' => '[]', 'created_at' => '2026-11-04 12:00:00', 'updated_at' => '2026-11-04 12:00:00']);
        CarritoVenta::factory()->create(['estado' => 'COMPLETADA']);
        $url = '/api/v1/stock/items/'.$lote->item_id.'/movimientos?desde=2026-11-01&hasta=2026-11-30';

        $mensual = $this->getJson($url.'&agrupacion=mes')->assertOk()->assertJsonCount(3, 'movimientos')->assertJsonPath('totales.entradas', 10.5)->assertJsonPath('totales.salidas', 3.375)->assertJsonPath('totales.neto', 7.125)->assertJsonCount(1, 'periodos');
        $this->assertSame('2026-11-01', $mensual->json('periodos.0.inicio'));
        $this->getJson($url.'&agrupacion=semana')->assertOk()->assertJsonPath('periodos.0.inicio', '2026-10-26')->assertJsonPath('periodos.1.salidas', 3.375);
    }

    public function test_respeta_almacenes_asignados_y_no_revela_items_ajenos(): void
    {
        $this->seed(GestionAccesosSeeder::class);
        $rol = (string) Str::uuid();
        $sistema = DB::table('sistemas')->where('codigo', 'CONTABLE')->value('id');
        DB::table('roles')->insert(['id' => $rol, 'codigo' => 'OPERADOR_STOCK', 'nombre' => 'Operador', 'activo' => true]);
        DB::table('rol_sistema')->insert(['rol_id' => $rol, 'sistema_id' => $sistema]);
        DB::table('permiso_rol')->insert(['rol_id' => $rol, 'permiso_id' => DB::table('permisos')->where('codigo', 'INVENTARIO_VER')->where('sistema_id', $sistema)->value('id')]);
        $usuario = UsuarioSistema::factory()->conRol('OPERADOR_STOCK')->create();
        $propio = AlmacenInventario::factory()->create();
        $ajeno = AlmacenInventario::factory()->create(['sucursal_id' => $propio->sucursal_id]);
        $usuario->sucursalesAsignadas()->attach($propio->sucursal_id);
        $usuario->almacenesAsignados()->attach($propio->id);
        $lote = LoteItem::factory()->create();
        ExistenciaLote::factory()->create(['lote_id' => $lote->id, 'almacen_id' => $propio->id, 'cantidad' => 3]);
        ExistenciaLote::factory()->create(['lote_id' => $lote->id, 'almacen_id' => $ajeno->id, 'cantidad' => 100]);
        $oculto = LoteItem::factory()->create();
        ExistenciaLote::factory()->create(['lote_id' => $oculto->id, 'almacen_id' => $ajeno->id]);
        $this->actingAs($usuario, 'contable');
        foreach ([$propio->id => 2, $ajeno->id => 50] as $almacenId => $cantidad) {
            DB::table('clinico_consumos_inventario')->insert(['id' => (string) Str::uuid(), 'emergencia_id' => (string) Str::uuid(), 'usuario_id' => $usuario->id, 'almacen_id' => $almacenId, 'item_id' => $lote->item_id, 'cantidad' => $cantidad, 'huella' => str_repeat('b', 64), 'datos_clinicos' => '{}', 'lotes' => '[]', 'created_at' => '2026-11-04 12:00:00', 'updated_at' => '2026-11-04 12:00:00']);
        }

        $this->getJson('/api/v1/stock/bajo')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.stock', 3)->assertJsonCount(1, 'almacenes');
        $this->getJson('/api/v1/stock/items/'.$lote->item_id.'/movimientos?desde=2026-11-01&hasta=2026-11-30')->assertOk()->assertJsonPath('totales.salidas', 2)->assertJsonCount(1, 'movimientos');
        $this->getJson('/api/v1/stock/items/'.$oculto->item_id.'/movimientos')->assertNotFound();
        $this->getJson('/api/v1/stock/items/'.$lote->item_id.'/movimientos?almacen_id='.$ajeno->id)->assertForbidden();
    }

    public function test_rechaza_filtros_y_rangos_invalidos(): void
    {
        $this->administrador();
        $item = ItemInventario::factory()->create();
        $this->getJson('/api/v1/stock/bajo?umbral=-1')->assertUnprocessable();
        $this->getJson('/api/v1/stock/items/'.$item->id.'/movimientos?agrupacion=dia')->assertUnprocessable();
        $this->getJson('/api/v1/stock/items/'.$item->id.'/movimientos?desde=2026-11-30&hasta=2026-11-01')->assertUnprocessable();
        $this->getJson('/api/v1/stock/items/'.$item->id.'/movimientos?desde=2020-01-01&hasta=2026-11-01')->assertUnprocessable();
    }

    public function test_traspaso_registra_cada_lado_segun_el_almacen_consultado(): void
    {
        $this->administrador();
        $lote = LoteItem::factory()->create();
        $origen = AlmacenInventario::factory()->create();
        $destino = AlmacenInventario::factory()->create();
        DB::table('clinico_solicitudes_insumos')->insert(['id' => (string) Str::uuid(), 'solicitado_por' => (string) Str::uuid(), 'solicitante' => 'Prueba', 'almacen_destino_id' => $destino->id, 'almacen_origen_id' => $origen->id, 'estado' => 'dispensada', 'detalles' => '[]', 'movimientos' => json_encode([['item_id' => $lote->item_id, 'lote_id' => $lote->id, 'cantidad' => 3.125]]), 'dispensado_en' => '2026-11-02 10:00:00']);
        $url = '/api/v1/stock/items/'.$lote->item_id.'/movimientos?desde=2026-11-01&hasta=2026-11-30';

        $this->getJson($url)->assertOk()->assertJsonCount(2, 'movimientos')->assertJsonPath('totales.entradas', 3.125)->assertJsonPath('totales.salidas', 3.125)->assertJsonPath('totales.neto', 0);
        $this->getJson($url.'&almacen_id='.$origen->id)->assertOk()->assertJsonCount(1, 'movimientos')->assertJsonPath('totales.entradas', 0)->assertJsonPath('totales.salidas', 3.125);
        $this->getJson($url.'&almacen_id='.$destino->id)->assertOk()->assertJsonCount(1, 'movimientos')->assertJsonPath('totales.entradas', 3.125)->assertJsonPath('totales.salidas', 0);
    }

    public function test_incluye_devoluciones_en_ambos_almacenes_sin_duplicar_el_saldo_global(): void
    {
        $this->administrador();
        Schema::create('farmacia_devoluciones', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('almacen_origen_id');
            $table->unsignedBigInteger('almacen_destino_id');
            $table->json('movimientos');
            $table->timestamps();
        });
        $lote = LoteItem::factory()->create();
        $origen = AlmacenInventario::factory()->create();
        $destino = AlmacenInventario::factory()->create();
        ExistenciaLote::factory()->create(['lote_id' => $lote->id, 'almacen_id' => $origen->id]);
        ExistenciaLote::factory()->create(['lote_id' => $lote->id, 'almacen_id' => $destino->id]);
        DB::table('farmacia_devoluciones')->insert(['id' => (string) Str::uuid(), 'almacen_origen_id' => $origen->id, 'almacen_destino_id' => $destino->id,
            'movimientos' => json_encode([['item_id' => $lote->item_id, 'lote' => $lote->numero, 'cantidad' => 1.5], ['item_id' => 999999, 'cantidad' => 20]]), 'created_at' => '2026-11-12 10:00:00', 'updated_at' => '2026-11-12 10:00:00']);
        $url = '/api/v1/stock/items/'.$lote->item_id.'/movimientos?desde=2026-11-01&hasta=2026-11-30';
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'movimientos')->assertJsonPath('totales.entradas', 1.5)->assertJsonPath('totales.salidas', 1.5)->assertJsonPath('totales.neto', 0);
        $this->getJson($url.'&almacen_id='.$origen->id)->assertOk()->assertJsonCount(1, 'movimientos')->assertJsonPath('totales.salidas', 1.5)->assertJsonPath('totales.entradas', 0);
        $this->getJson($url.'&almacen_id='.$destino->id)->assertOk()->assertJsonCount(1, 'movimientos')->assertJsonPath('totales.entradas', 1.5)->assertJsonPath('totales.salidas', 0);
    }

    public function test_pagina_los_movimientos_sin_recortar_los_totales_del_periodo(): void
    {
        $this->administrador();
        $lote = LoteItem::factory()->create();
        $almacen = AlmacenInventario::factory()->create();
        $venta = CarritoVenta::factory()->create();
        $salidas = array_fill(0, 51, ['venta_id' => $venta->id, 'lote_id' => $lote->id, 'almacen_id' => $almacen->id, 'cantidad' => 0.125, 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00']);
        $salidas[] = [...$salidas[0], 'cantidad' => 100, 'created_at' => '2026-11-02 00:00:00'];
        DB::table('ventas_clinicas_salidas')->insert($salidas);
        $url = '/api/v1/stock/items/'.$lote->item_id.'/movimientos?desde=2026-11-01&hasta=2026-11-01';

        $primera = $this->getJson($url)->assertOk()->assertJsonCount(50, 'movimientos')->assertJsonPath('totales.salidas', 6.375)->assertJsonPath('paginacion.total', 51);
        $segunda = $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(1, 'movimientos')->assertJsonPath('totales.salidas', 6.375);
        $this->assertNotContains($segunda->json('movimientos.0.id'), array_column($primera->json('movimientos'), 'id'));
    }

    public function test_la_fecha_de_una_compra_no_cambia_de_mes_si_el_servidor_usa_utc(): void
    {
        $this->administrador();
        config(['app.timezone' => 'UTC']);
        $lote = LoteItem::factory()->create();
        $ingreso = IngresoStock::factory()->create(['fecha' => '2026-11-01']);
        $ingreso->detalles()->create(['lote_id' => $lote->id, 'cantidad' => 2.5, 'costo_unitario' => 1, 'subtotal' => 2.5, 'datos' => []]);

        $this->getJson('/api/v1/stock/items/'.$lote->item_id.'/movimientos?desde=2026-11-01&hasta=2026-11-01')->assertOk()->assertJsonPath('periodos.0.inicio', '2026-11-01')->assertJsonPath('periodos.0.entradas', 2.5)->assertJsonPath('movimientos.0.fecha', '2026-11-01T00:00:00-04:00');
    }
}
