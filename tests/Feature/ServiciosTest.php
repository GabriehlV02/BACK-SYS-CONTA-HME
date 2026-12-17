<?php

namespace Tests\Feature;

use App\Flows\Usuarios\Models\UsuarioSistema;
use App\Models\CategoriaInventario;
use App\Models\ClasificacionInventario;
use App\Models\ItemInventario;
use App\Models\ProductoBase;
use App\Models\Servicio;
use App\Models\SubcategoriaInventario;
use App\Models\TipoInventario;
use App\Models\UnidadInventario;
use Database\Seeders\GestionAccesosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServiciosTest extends TestCase
{
    use RefreshDatabase;

    public function test_crea_categoria_de_laboratorio_y_la_separa_del_catalogo_general(): void
    {
        $this->administrador();
        $id = $this->postJson('/api/v1/inventario/configuracion/categorias', [
            'nombre' => 'Hematología QA', 'prefijo' => 'HQA', 'ambito' => 'LABORATORIO',
        ])->assertCreated()->assertJsonPath('data.ambito', 'LABORATORIO')->json('data.id');
        $categoria = CategoriaInventario::findOrFail($id);
        $this->assertDatabaseHas('categorias_inventario', ['id' => $id, 'ambito' => 'LABORATORIO']);
        $general = $this->getJson('/api/v1/inventario/opciones')->assertOk()->json('data.categorias');
        $laboratorio = $this->getJson('/api/v1/inventario/opciones?ambito=LABORATORIO')->assertOk()->json('data.categorias');
        $this->assertArrayNotHasKey($categoria->clave, $general);
        $this->assertArrayHasKey($categoria->clave, $laboratorio);
    }

    public function test_laboratorio_exige_categoria_del_catalogo_y_la_conserva_al_editar(): void
    {
        $this->administrador();
        TipoInventario::firstOrCreate(['clave' => 'LABORATORIOS'], [
            'nombre' => 'Laboratorios', 'tipo_base' => 'SERVICIO', 'activo' => true,
        ]);
        $categoria = CategoriaInventario::factory()->create(['activo' => true, 'ambito' => 'LABORATORIO']);
        $datos = ['nombre' => 'Hemograma QA', 'descripcion' => 'Análisis QA', 'precioVenta' => '25.00', 'tipoOpcion' => 'LABORATORIOS'];
        $this->postJson('/api/v1/inventario/servicios', $datos)->assertUnprocessable()->assertJsonValidationErrors('categoria_id');
        $datos['categoria'] = 'CATEGORIA INEXISTENTE QA';
        $this->postJson('/api/v1/inventario/servicios', $datos)->assertUnprocessable()->assertJsonValidationErrors('categoria_id');
        $general = CategoriaInventario::factory()->create(['activo' => true, 'ambito' => 'GENERAL']);
        $datos['categoria'] = $general->clave;
        $this->postJson('/api/v1/inventario/servicios', $datos)->assertUnprocessable()->assertJsonValidationErrors('categoria_id');
        $opciones = $this->getJson('/api/v1/inventario/opciones?ambito=LABORATORIO')->assertOk()->json('data.categorias');
        $this->assertArrayHasKey($categoria->clave, $opciones);
        $this->assertArrayNotHasKey($general->clave, $opciones);
        $datos['categoria'] = $categoria->clave;
        $id = $this->postJson('/api/v1/inventario/servicios', $datos)->assertCreated()->json('data.id');
        $this->assertDatabaseHas('servicios', ['id' => $id, 'categoria_id' => $categoria->id]);
        $otra = CategoriaInventario::factory()->create(['activo' => true, 'ambito' => 'LABORATORIO']);
        $datos['categoria'] = $otra->clave;
        $this->putJson("/api/v1/inventario/servicios/{$id}", $datos)->assertOk()->assertJsonPath('data.categoria', $otra->clave);
        $this->assertDatabaseHas('servicios', ['id' => $id, 'categoria_id' => $otra->id]);
        $categoria->update(['activo' => false]);
        $datos['categoria'] = $categoria->clave;
        $this->putJson("/api/v1/inventario/servicios/{$id}", $datos)->assertUnprocessable()->assertJsonValidationErrors('categoria_id');
        $this->assertDatabaseHas('servicios', ['id' => $id, 'categoria_id' => $otra->id]);
    }

    private function insumoPaquete(string $precio): ItemInventario
    {
        $tipo = TipoInventario::factory()->create(['tipo_base' => 'INSUMO', 'activo' => true]);
        $producto = ProductoBase::factory()->create(['tipo_id' => $tipo->id, 'estado' => 'ACTIVO']);

        return ItemInventario::factory()->create(['producto_base_id' => $producto->id, 'precio_1' => $precio, 'estado' => 'ACTIVO']);
    }

    public function test_paquete_suma_servicio_e_insumos_y_conserva_desglose_al_editar(): void
    {
        $this->administrador();
        $guantes = $this->insumoPaquete('3.25');
        $suero = $this->insumoPaquete('20.00');
        $datos = ['nombre' => 'Puesta de suero QA', 'descripcion' => 'Paquete QA', 'tipoOpcion' => 'PROCEDIMIENTOS', 'precioVenta' => '0.01', 'precioServicio' => '50.00',
            'insumos' => [['itemId' => $guantes->id, 'cantidad' => 2], ['itemId' => $suero->id, 'cantidad' => 1]]];
        $id = $this->postJson('/api/v1/inventario/servicios', $datos)->assertCreated()->assertJsonPath('data.precioVenta', '76.50')->assertJsonPath('data.precioServicio', '50.00')->assertJsonCount(2, 'data.insumos')->json('data.id');
        $this->assertDatabaseHas('procedimiento_insumos', ['servicio_id' => $id, 'item_id' => $guantes->id, 'cantidad' => 2, 'precio_unitario' => '3.25']);
        $guantes->update(['precio_1' => '9.00']);
        $datos['insumos'][0]['cantidad'] = 1;
        $datos['precioServicio'] = '60.00';
        $this->putJson('/api/v1/inventario/servicios/'.$id, $datos)->assertOk()->assertJsonPath('data.precioVenta', '83.25')->assertJsonCount(2, 'data.insumos');
        $this->getJson('/api/v1/inventario/servicios')->assertOk()->assertJsonFragment(['precioServicio' => '60.00']);
        $this->putJson('/api/v1/inventario/servicios/'.$id, [...$datos, 'insumos' => []])->assertOk()->assertJsonPath('data.precioVenta', '60.00')->assertJsonCount(0, 'data.insumos');
        $this->assertDatabaseCount('procedimiento_insumos', 0);
    }

    public function test_paquete_rechaza_insumos_duplicados_inactivos_cantidad_invalida_y_precios_inyectados(): void
    {
        $this->administrador();
        $item = $this->insumoPaquete('5.00');
        $datos = ['nombre' => 'Paquete invalido QA', 'descripcion' => 'Prueba', 'tipoOpcion' => 'PROCEDIMIENTOS', 'precioVenta' => '50.00', 'precioServicio' => '50.00'];
        $fila = ['itemId' => $item->id, 'cantidad' => 1];
        $this->postJson('/api/v1/inventario/servicios', [...$datos, 'insumos' => [$fila, $fila]])->assertUnprocessable();
        $this->postJson('/api/v1/inventario/servicios', [...$datos, 'insumos' => [[...$fila, 'cantidad' => 0]]])->assertUnprocessable();
        $this->postJson('/api/v1/inventario/servicios', [...$datos, 'insumos' => [[...$fila, 'precioUnitario' => '0.01']]])->assertUnprocessable();
        $item->update(['estado' => 'INACTIVO']);
        $this->postJson('/api/v1/inventario/servicios', [...$datos, 'insumos' => [$fila]])->assertUnprocessable();
        $item->update(['estado' => 'ACTIVO']);
        $item->productoBase->update(['estado' => 'INACTIVO']);
        $this->postJson('/api/v1/inventario/servicios', [...$datos, 'insumos' => [$fila]])->assertUnprocessable();
        $otroTipo = TipoInventario::factory()->create(['tipo_base' => 'SERVICIO', 'activo' => true]);
        $this->postJson('/api/v1/inventario/servicios', [...$datos, 'tipoOpcion' => $otroTipo->clave, 'insumos' => [$fila]])->assertUnprocessable();
        $this->assertDatabaseCount('servicios', 0);
        $this->assertDatabaseCount('procedimiento_insumos', 0);
    }

    public function test_paquete_redondea_centavos_y_rechaza_total_excesivo_sin_guardado_parcial(): void
    {
        $this->administrador();
        $item = $this->insumoPaquete('5.00');
        $datos = ['nombre' => 'Paquete fraccionado QA', 'descripcion' => 'Prueba', 'tipoOpcion' => 'PROCEDIMIENTOS', 'precioVenta' => '0', 'precioServicio' => '0', 'insumos' => [['itemId' => $item->id, 'cantidad' => '0.001']]];
        $id = $this->postJson('/api/v1/inventario/servicios', $datos)->assertCreated()->assertJsonPath('data.precioVenta', '0.01')->json('data.id');
        $this->putJson('/api/v1/inventario/servicios/'.$id, [...$datos, 'precioServicio' => '9999999999.99'])->assertUnprocessable();
        $this->assertDatabaseHas('servicios', ['id' => $id, 'precio_venta' => '0.01', 'precio_servicio' => '0.00']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Servicio::query()->delete();
    }

    public function test_registra_y_edita_servicio_con_nombre_precio_y_descripcion(): void
    {
        $this->administrador();
        TipoInventario::factory()->create(['tipo_base' => 'SERVICIO', 'activo' => true]);
        $datos = ['nombre' => 'Consulta nueva', 'descripcion' => 'Atención ambulatoria', 'precioVenta' => '75.50'];
        $id = $this->postJson('/api/v1/inventario/servicios', $datos)->assertCreated()->assertJsonPath('data.unidadMedida', '')->json('data.id');
        $this->assertDatabaseHas('servicios', ['id' => $id, 'categoria_id' => null, 'subcategoria_id' => null, 'unidad_id' => null]);
        $this->putJson('/api/v1/inventario/servicios/'.$id, [...$datos, 'precioVenta' => '90.00'])->assertOk()->assertJsonPath('data.precioVenta', '90.00');
        $this->getJson('/api/v1/ventas/catalogo')->assertOk()->assertJsonFragment(['nombre' => 'Consulta nueva']);
    }

    public function test_registra_y_edita_procedimiento_en_catalogo_compartido(): void
    {
        $this->administrador();
        $datos = ['nombre' => 'Curacion QA', 'descripcion' => 'Procedimiento de prueba', 'tipoOpcion' => 'PROCEDIMIENTOS', 'precioVenta' => '35.00'];
        $id = $this->postJson('/api/v1/inventario/servicios', $datos)->assertCreated()->assertJsonPath('data.tipoOpcion', 'PROCEDIMIENTOS')->json('data.id');
        $this->assertDatabaseHas('servicios', ['id' => $id, 'tipo_id' => TipoInventario::where('clave', 'PROCEDIMIENTOS')->value('id'), 'precio_venta' => '35.00']);
        $this->putJson('/api/v1/inventario/servicios/'.$id, [...$datos, 'precioVenta' => '45.00'])->assertOk()->assertJsonPath('data.precioVenta', '45.00');
        $this->getJson('/api/v1/ventas/catalogo')->assertOk()->assertJsonFragment(['nombre' => 'Curacion QA']);
        $migracion = require database_path('migrations/2026_12_04_173024_registrar_tipo_procedimientos_en_inventario.php');
        $migracion->up();
        $migracion->down();
        $this->assertSame(1, TipoInventario::where('clave', 'PROCEDIMIENTOS')->count());
        $this->assertDatabaseHas('servicios', ['id' => $id, 'precio_venta' => '45.00']);
    }

    private function administrador(): void
    {
        $this->seed(GestionAccesosSeeder::class);
        $this->actingAs(UsuarioSistema::factory()->conRol()->create(), 'contable');
    }

    public function test_equipo_medico_guarda_modalidad_y_la_conserva_al_editar_otro_campo(): void
    {
        $this->administrador();
        $tipo = TipoInventario::factory()->create(['nombre' => 'EQUIPOS MEDICOS', 'clave' => 'EQUIPOS MEDICOS', 'tipo_base' => 'SERVICIO']);
        $datos = ['nombre' => 'Monitor QA', 'descripcion' => 'Equipo de prueba', 'tipoOpcion' => $tipo->clave, 'precioVenta' => '40.00', 'modalidadCobro' => 'POR_HORA'];
        $id = $this->postJson('/api/v1/inventario/servicios', $datos)->assertCreated()->assertJsonPath('data.modalidadCobro', 'POR_HORA')->json('data.id');
        $this->assertDatabaseHas('servicios', ['id' => $id, 'modalidad_cobro' => 'POR_HORA', 'unidad_id' => null]);
        unset($datos['modalidadCobro']);
        $this->putJson('/api/v1/inventario/servicios/'.$id, [...$datos, 'precioVenta' => '45.00'])->assertOk()->assertJsonPath('data.modalidadCobro', 'POR_HORA');
        $this->putJson('/api/v1/inventario/servicios/'.$id, [...$datos, 'modalidadCobro' => 'USO_UNICO'])->assertOk()->assertJsonPath('data.modalidadCobro', 'USO_UNICO');
        $this->assertDatabaseHas('servicios', ['id' => $id, 'modalidad_cobro' => 'USO_UNICO']);
        $this->getJson('/api/v1/inventario/servicios')->assertOk()->assertJsonFragment(['id' => $id, 'modalidadCobro' => 'USO_UNICO']);
    }

    public function test_equipo_medico_exige_modalidad_valida_sin_aceptar_columna_inyectada(): void
    {
        $this->administrador();
        $tipo = TipoInventario::factory()->create(['nombre' => 'Equipos médicos', 'clave' => 'EQUIPOS MEDICOS', 'tipo_base' => 'SERVICIO']);
        $datos = ['nombre' => 'Monitor QA', 'descripcion' => 'Equipo de prueba', 'tipoOpcion' => $tipo->clave, 'precioVenta' => '40.00'];
        $this->postJson('/api/v1/inventario/servicios', [...$datos, 'modalidad_cobro' => 'POR_HORA'])->assertUnprocessable()->assertJsonValidationErrors('modalidad_cobro');
        $this->postJson('/api/v1/inventario/servicios', [...$datos, 'modalidadCobro' => 'POR_DIA'])->assertUnprocessable()->assertJsonValidationErrors('modalidad_cobro');
        $this->assertDatabaseCount('servicios', 0);
    }

    public function test_migracion_inicializa_equipos_existentes_sin_cambiar_precios_ni_servicios_generales(): void
    {
        $tipo = TipoInventario::factory()->create(['nombre' => 'EQUIPOS MEDICOS', 'clave' => 'EQUIPOS MEDICOS', 'tipo_base' => 'SERVICIO']);
        $hora = UnidadInventario::factory()->create(['nombre' => 'HORA']);
        $equipoHora = Servicio::factory()->create(['tipo_id' => $tipo->id, 'unidad_id' => $hora->id, 'precio_venta' => '30.00']);
        $equipoUnico = Servicio::factory()->create(['tipo_id' => $tipo->id, 'unidad_id' => null, 'precio_venta' => '50.00']);
        $otro = Servicio::factory()->create(['unidad_id' => $hora->id]);
        $migracion = require database_path('migrations/2026_12_04_150758_add_modalidad_cobro_to_servicios_table.php');
        $migracion->down();
        $migracion->up();
        $this->assertDatabaseHas('servicios', ['id' => $equipoHora->id, 'modalidad_cobro' => 'POR_HORA', 'precio_venta' => '30.00']);
        $this->assertDatabaseHas('servicios', ['id' => $equipoUnico->id, 'modalidad_cobro' => 'USO_UNICO', 'precio_venta' => '50.00']);
        $this->assertDatabaseHas('servicios', ['id' => $otro->id, 'modalidad_cobro' => null]);
        $this->assertDatabaseCount('servicios', 3);
    }

    private function datos(): array
    {
        $categoria = CategoriaInventario::factory()->create();
        $subcategoria = SubcategoriaInventario::factory()->create(['categoria_id' => $categoria->id]);
        $tipo = TipoInventario::factory()->create(['tipo_base' => 'SERVICIO']);
        $unidad = UnidadInventario::factory()->create();

        return ['nombre' => 'Consulta médica general', 'descripcion' => 'Atención médica ambulatoria', 'tipoOpcion' => $tipo->clave,
            'tipo' => 'SERVICIO', 'categoria' => $categoria->clave, 'grupo' => $subcategoria->clave,
            'unidadMedida' => $unidad->clave, 'precioVenta' => '50.25', 'estado' => 'ACTIVO', 'clasificacion' => '',
            'usarNumeroSerie' => false, 'imagen' => ''];
    }

    public function test_registra_lista_y_cuenta_servicios_con_precio_exacto(): void
    {
        $this->administrador();
        $datos = $this->datos();
        $respuesta = $this->postJson('/api/v1/inventario/servicios', $datos)->assertCreated()
            ->assertJsonPath('data.precioVenta', '50.25')->assertJsonPath('data.tipo', 'Servicio')->assertJsonPath('data.stock', 0);
        $id = $respuesta->json('data.id');
        $respuesta->assertJsonPath('data.codigo', 'SRV-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT));
        $this->assertDatabaseHas('servicios', ['id' => $id, 'nombre' => $datos['nombre'], 'precio_venta' => '50.25']);
        $this->getJson('/api/v1/inventario/servicios')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/inventario/configuracion')->assertOk()->assertJsonFragment(['clave' => $datos['tipoOpcion'], 'cantidad' => 1]);
    }

    public function test_actualiza_servicio_conservando_codigo_y_puede_desactivarlo(): void
    {
        $this->administrador();
        $datos = $this->datos();
        $respuesta = $this->postJson('/api/v1/inventario/servicios', $datos)->assertCreated();
        $datos['estado'] = 'INACTIVO';
        $datos['precioVenta'] = '75.50';
        $this->putJson('/api/v1/inventario/servicios/'.$respuesta->json('data.id'), $datos)->assertOk()
            ->assertJsonPath('data.codigo', $respuesta->json('data.codigo'))->assertJsonPath('data.precioVenta', '75.50');
        $this->assertDatabaseHas('servicios', ['id' => $respuesta->json('data.id'), 'estado' => 'INACTIVO', 'precio_venta' => '75.50']);
    }

    public function test_rechaza_duplicado_ignorando_tildes_y_espacios(): void
    {
        $this->administrador();
        $datos = $this->datos();
        $this->postJson('/api/v1/inventario/servicios', $datos)->assertCreated();
        $datos['nombre'] = '  CONSULTA MEDICA GENERAL  ';
        $this->postJson('/api/v1/inventario/servicios', $datos)->assertUnprocessable()->assertJsonValidationErrors('clave');
        $this->assertDatabaseCount('servicios', 1);
    }

    public static function preciosInvalidos(): array
    {
        return [['-1'], ['10.123'], ['10000000000'], ['abc']];
    }

    #[DataProvider('preciosInvalidos')]
    public function test_rechaza_precio_invalido(string $precio): void
    {
        $this->administrador();
        $this->postJson('/api/v1/inventario/servicios', [...$this->datos(), 'precioVenta' => $precio])
            ->assertUnprocessable()->assertJsonValidationErrors('precio_venta');
        $this->assertDatabaseCount('servicios', 0);
    }

    public function test_exige_tipo_servicio_y_catalogos_activos(): void
    {
        $this->administrador();
        $datos = $this->datos();
        TipoInventario::where('clave', $datos['tipoOpcion'])->update(['tipo_base' => 'PRODUCTO']);
        $this->postJson('/api/v1/inventario/servicios', $datos)->assertUnprocessable()->assertJsonValidationErrors('tipo_id');
        TipoInventario::where('clave', $datos['tipoOpcion'])->update(['tipo_base' => 'SERVICIO', 'activo' => false]);
        $this->postJson('/api/v1/inventario/servicios', $datos)->assertUnprocessable()->assertJsonValidationErrors('tipo_id');
        TipoInventario::where('clave', $datos['tipoOpcion'])->update(['activo' => true]);
        UnidadInventario::where('clave', $datos['unidadMedida'])->update(['activo' => false]);
        CategoriaInventario::where('clave', $datos['categoria'])->update(['activo' => false]);
        $this->postJson('/api/v1/inventario/servicios', $datos)->assertUnprocessable()->assertJsonValidationErrors(['unidad_id', 'categoria_id']);
    }

    public function test_no_acepta_subcategoria_de_otra_categoria_ni_relaciones_inyectadas(): void
    {
        $this->administrador();
        $datos = $this->datos();
        $otra = SubcategoriaInventario::factory()->create();
        $datos['grupo'] = $otra->clave;
        $datos['subcategoria_id'] = $otra->id;
        $this->postJson('/api/v1/inventario/servicios', $datos)->assertUnprocessable()->assertJsonValidationErrors('subcategoria_id');
    }

    public function test_guarda_clasificacion_y_codigo_opcional_y_rechaza_imagen_externa(): void
    {
        $this->administrador();
        $datos = $this->datos();
        $datos['clasificacion'] = ClasificacionInventario::factory()->create()->clave;
        $datos['usarNumeroSerie'] = true;
        $datos['numeroSerie'] = 'LAB-01';
        $respuesta = $this->postJson('/api/v1/inventario/servicios', $datos)->assertCreated()
            ->assertJsonPath('data.numeroSerie', 'LAB-01')->assertJsonPath('data.clasificacion', $datos['clasificacion']);
        $datos['imagen'] = 'https://externo.test/imagen.svg';
        $this->putJson('/api/v1/inventario/servicios/'.$respuesta->json('data.id'), $datos)->assertUnprocessable()->assertJsonValidationErrors('imagen');
    }

    public function test_exige_permisos_y_sesion_en_las_rutas(): void
    {
        $this->getJson('/api/v1/inventario/servicios')->assertUnauthorized();
        $this->postJson('/api/v1/inventario/servicios', [])->assertUnauthorized();
        $this->administrador();
        $datos = $this->datos();
        $servicio = Servicio::factory()->create();
        $permiso = DB::table('permisos')->where('codigo', 'INVENTARIO_GESTIONAR')->value('id');
        DB::table('permiso_rol')->where('permiso_id', $permiso)->delete();
        $this->getJson('/api/v1/inventario/servicios')->assertOk();
        $this->postJson('/api/v1/inventario/servicios', $datos)->assertForbidden();
        $this->putJson('/api/v1/inventario/servicios/'.$servicio->id, $datos)->assertForbidden();
        $permiso = DB::table('permisos')->where('codigo', 'INVENTARIO_VER')->value('id');
        DB::table('permiso_rol')->where('permiso_id', $permiso)->delete();
        $this->getJson('/api/v1/inventario/servicios')->assertForbidden();
    }

    public function test_lista_vacia_no_inventa_servicios_y_exige_campos_obligatorios(): void
    {
        $this->administrador();
        $this->getJson('/api/v1/inventario/servicios')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/inventario/servicios', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['nombre', 'descripcion', 'precio_venta']);
    }
}
