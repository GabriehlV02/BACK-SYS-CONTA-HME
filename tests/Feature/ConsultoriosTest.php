<?php

namespace Tests\Feature;

use App\Flows\Usuarios\Models\UsuarioSistema;
use App\Models\AlmacenInventario;
use App\Models\SucursalInventario;
use Database\Seeders\GestionAccesosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConsultoriosTest extends TestCase
{
    use RefreshDatabase;

    private function administrador(): void
    {
        $this->seed(GestionAccesosSeeder::class);
        $this->actingAs(UsuarioSistema::factory()->conRol()->create(), 'contable');
    }

    public function test_sesion_y_permisos_protegen_el_registro(): void
    {
        $url = '/api/v1/configuracion/consultorios';
        $this->getJson($url)->assertUnauthorized();
        $this->postJson($url, [])->assertUnauthorized();
        $this->administrador();
        DB::table('permiso_rol')->where('permiso_id', DB::table('permisos')->where('codigo', 'INVENTARIO_GESTIONAR')->value('id'))->delete();
        $this->getJson($url)->assertOk();
        $this->postJson($url, [])->assertForbidden();
        $this->assertDatabaseCount('consultorios', 0);
    }

    public function test_registra_consultorio_y_persiste_su_sucursal(): void
    {
        $this->administrador();
        $sucursal = SucursalInventario::factory()->create();
        $id = $this->postJson('/api/v1/configuracion/consultorios', ['nombre' => 'Consultorio de cardiologia', 'sucursalId' => $sucursal->id, 'ubicacion' => 'Planta baja', 'activo' => false])
            ->assertCreated()->assertJsonPath('data.estado', 'Activo')->assertJsonPath('data.sucursal', $sucursal->nombre)->json('data.id');
        $this->assertDatabaseHas('consultorios', ['id' => $id, 'sucursal_id' => $sucursal->id, 'ubicacion' => 'Planta baja', 'activo' => true]);
        $this->getJson('/api/v1/configuracion/consultorios')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    }

    public function test_genera_codigos_distintos_en_backend_y_no_utiliza_el_codigo_enviado(): void
    {
        $this->administrador();
        $sucursal = SucursalInventario::factory()->create();
        $datos = ['nombre' => 'Consultorio 1', 'sucursalId' => $sucursal->id];
        $primero = $this->postJson('/api/v1/configuracion/consultorios', $datos)->assertCreated()->assertJsonPath('data.ubicacion', '')->json('data.codigo');
        $segundo = $this->postJson('/api/v1/configuracion/consultorios', [...$datos, 'codigo' => 'CODIGO-MANUAL'])->assertCreated()->json('data.codigo');
        $this->assertMatchesRegularExpression('/^CON-[A-Z0-9]{20}$/', $primero);
        $this->assertMatchesRegularExpression('/^CON-[A-Z0-9]{20}$/', $segundo);
        $this->assertNotSame($primero, $segundo);
        $this->assertDatabaseMissing('consultorios', ['codigo' => 'CODIGO-MANUAL']);
        $this->assertDatabaseCount('consultorios', 2);
    }

    public function test_valida_campos_y_exige_sucursal_activa(): void
    {
        $this->administrador();
        $this->postJson('/api/v1/configuracion/consultorios', [])->assertUnprocessable()->assertJsonValidationErrors(['nombre', 'sucursalId']);
        $inactiva = SucursalInventario::factory()->create(['activo' => false]);
        foreach ([$inactiva->id, 999999] as $id) {
            $this->postJson('/api/v1/configuracion/consultorios', ['nombre' => 'Consultorio', 'codigo' => 'C1', 'sucursalId' => $id])->assertUnprocessable()->assertJsonValidationErrors('sucursalId');
        }
        $this->assertDatabaseCount('consultorios', 0);
    }

    public function test_solo_expone_consultorios_de_sucursales_autorizadas(): void
    {
        $this->administrador();
        $propio = AlmacenInventario::factory()->create();
        $ajeno = AlmacenInventario::factory()->create();
        $primero = $this->postJson('/api/v1/configuracion/consultorios', ['nombre' => 'Visible', 'codigo' => 'C1', 'sucursalId' => $propio->sucursal_id])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/configuracion/consultorios', ['nombre' => 'Ajeno', 'codigo' => 'C2', 'sucursalId' => $ajeno->sucursal_id])->assertCreated();
        $rol = (string) Str::uuid();
        DB::table('roles')->insert(['id' => $rol, 'codigo' => 'OPERADOR_CONSULTORIOS', 'nombre' => 'Operador', 'activo' => true]);
        DB::table('rol_sistema')->insert(['rol_id' => $rol, 'sistema_id' => DB::table('sistemas')->where('codigo', 'CONTABLE')->value('id')]);
        DB::table('permiso_rol')->insert(['rol_id' => $rol, 'permiso_id' => DB::table('permisos')->where('codigo', 'INVENTARIO_VER')->value('id')]);
        $usuario = UsuarioSistema::factory()->conRol('OPERADOR_CONSULTORIOS')->create();
        $usuario->sucursalesAsignadas()->attach($propio->sucursal_id);
        $usuario->almacenesAsignados()->attach($propio->id);
        $this->actingAs($usuario, 'contable');
        $this->getJson('/api/v1/configuracion/consultorios')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $primero);
        $this->postJson('/api/v1/configuracion/consultorios', [])->assertForbidden();
    }
}
