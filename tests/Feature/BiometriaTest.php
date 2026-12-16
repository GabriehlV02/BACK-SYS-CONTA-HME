<?php

namespace Tests\Feature;

use App\Flows\Usuarios\Http\Biometria;
use App\Flows\Usuarios\Models\UsuarioSistema;
use Database\Seeders\GestionAccesosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BiometriaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['biometria.clave' => base64_encode(str_repeat('b', 32)), 'biometria.estacion' => 'hme-test']);
    }

    private function administrador(): UsuarioSistema
    {
        $this->seed(GestionAccesosSeeder::class);
        $admin = UsuarioSistema::factory()->conRol()->create();
        $this->actingAs($admin, 'contable');

        return $admin;
    }

    private function captura(array $ticket, ?string $identidad = null, int $dedo = 2): array
    {
        $datos = base64_encode(json_encode(['ticket' => $ticket, 'identidad' => $identidad ?? (string) Str::uuid(), 'dedo' => $dedo, 'nuevo' => true], JSON_THROW_ON_ERROR));

        return ['datos' => $datos, 'firma' => hash_hmac('sha256', 'resultado.'.$datos, str_repeat('b', 32))];
    }

    private function datosUsuario(): array
    {
        return ['tipo_usuario' => 'EMPRESA', 'nombres' => 'Ana', 'usuario' => 'ana', 'password' => 'Segura-12345',
            'password_confirmation' => 'Segura-12345', 'rol_id' => DB::table('roles')->where('codigo', 'ADMINISTRADOR')->value('id')];
    }

    private function huellas(UsuarioSistema $admin, ?string $destino = null): array
    {
        $registro = (string) Str::uuid();

        return array_map(function (int $indice) use ($registro, $destino): array {
            $ticket = $this->withHeader('X-HME-Origin', 'http://localhost:5150')->postJson('/api/v1/usuarios/huellas/reto',
                ['indice' => $indice, 'registro' => $registro, 'destino' => $destino])->assertOk()->json();

            return $this->captura($ticket, null, $indice === 1 ? 2 : 7);
        }, [1, 2]);
    }

    public function test_registra_dos_huellas_y_cualquiera_permite_login_sin_contrasena(): void
    {
        $admin = $this->administrador();
        $huellas = $this->huellas($admin);
        $id = $this->postJson('/api/v1/usuarios', [...$this->datosUsuario(), 'huellas' => $huellas])->assertCreated()->json('data.id');
        $this->assertDatabaseCount('usuario_huellas', 2);
        $listado = $this->getJson('/api/v1/usuarios')->assertOk()->json('data');
        $registrado = collect($listado)->firstWhere('id', $id);
        $this->assertCount(2, $registrado['huellas']);
        $this->assertArrayNotHasKey('identidad', $registrado['huellas'][0]);
        $registros = DB::table('usuario_huellas')->where('usuario_id', $id)->get();
        foreach ($registros as $huella) {
            Auth::guard('contable')->logout();
            $ticket = $this->withHeader('X-HME-Origin', 'http://localhost:5150')->postJson('/api/biometria/reto')->assertOk()->json();
            $captura = $this->captura($ticket, $huella->identidad, $huella->dedo);
            $this->postJson('/api/biometria/login', $captura)->assertOk()->assertJsonPath('usuario.usuario', 'ana');
            Auth::guard('contable')->logout();
            $this->postJson('/api/biometria/login', $captura)->assertUnprocessable();
        }
    }

    public function test_rechaza_firma_falsa_y_no_guarda_un_usuario_parcial(): void
    {
        $admin = $this->administrador();
        $huellas = $this->huellas($admin);
        $huellas[1]['firma'] = str_repeat('0', 64);
        $this->postJson('/api/v1/usuarios', [...$this->datosUsuario(), 'huellas' => $huellas])->assertUnprocessable();
        $this->assertDatabaseMissing('usuarios_sistema', ['usuario' => 'ana']);
        $this->assertDatabaseCount('usuario_huellas', 0);
    }

    public function test_rechaza_un_solo_dedo_y_la_misma_huella_dos_veces(): void
    {
        $admin = $this->administrador();
        $huellas = $this->huellas($admin);
        $this->postJson('/api/v1/usuarios', [...$this->datosUsuario(), 'huellas' => [$huellas[0]]])->assertUnprocessable();
        $identidad = json_decode(base64_decode($huellas[0]['datos']), true)['identidad'];
        $resultado = json_decode(base64_decode($huellas[1]['datos']), true);
        $huellas[1] = $this->captura($resultado['ticket'], $identidad, 7);
        $this->postJson('/api/v1/usuarios', [...$this->datosUsuario(), 'huellas' => $huellas])->assertUnprocessable();
        $this->assertDatabaseCount('usuario_huellas', 0);
    }

    public function test_login_rechaza_huella_no_registrada_y_usuario_inactivo(): void
    {
        $admin = $this->administrador();
        $huellas = $this->huellas($admin);
        $id = $this->postJson('/api/v1/usuarios', [...$this->datosUsuario(), 'huellas' => $huellas])->assertCreated()->json('data.id');
        $huella = DB::table('usuario_huellas')->where('usuario_id', $id)->first();
        Auth::guard('contable')->logout();
        $ticket = app(Biometria::class)->reto('login-contable', 'http://localhost:5150');
        $this->postJson('/api/biometria/login', $this->captura($ticket))->assertUnauthorized();
        DB::table('usuarios_sistema')->where('id', $id)->update(['estado' => 'INACTIVO']);
        $ticket = app(Biometria::class)->reto('login-contable', 'http://localhost:5150');
        $this->postJson('/api/biometria/login', $this->captura($ticket, $huella->identidad, $huella->dedo))->assertUnauthorized();
    }

    public function test_rechaza_captura_de_otro_administrador_y_operacion_de_login_como_registro(): void
    {
        $admin = $this->administrador();
        $huellas = $this->huellas($admin);
        $otro = UsuarioSistema::factory()->conRol()->create();
        $this->actingAs($otro, 'contable')->postJson('/api/v1/usuarios', [...$this->datosUsuario(), 'huellas' => $huellas])->assertUnprocessable();
        $ticket = app(Biometria::class)->reto('login-contable', 'http://localhost:5150');
        $this->postJson('/api/v1/usuarios', [...$this->datosUsuario(), 'huellas' => [$this->captura($ticket), $this->captura($ticket, null, 7)]])->assertUnprocessable();
        $this->assertDatabaseMissing('usuarios_sistema', ['usuario' => 'ana']);
    }

    public function test_origen_no_autorizado_y_servicio_sin_clave_no_habilitan_login(): void
    {
        $this->withHeader('X-HME-Origin', 'https://sitio-ajeno.example')->postJson('/api/biometria/reto')->assertUnprocessable();
        config(['biometria.clave' => null]);
        $this->withHeader('X-HME-Origin', 'http://localhost:5150')->postJson('/api/biometria/reto')->assertStatus(503);
    }

    public function test_rechaza_solicitudes_vencidas_y_de_otro_equipo(): void
    {
        $ticket = app(Biometria::class)->reto('login-contable', 'http://localhost:5150');
        $contenido = json_decode(base64_decode($ticket['datos']), true);
        $contenido['exp'] = time() - 1;
        $ticket['datos'] = base64_encode(json_encode($contenido));
        $ticket['firma'] = hash_hmac('sha256', 'ticket.'.$ticket['datos'], str_repeat('b', 32));
        Cache::put('biometria:'.$contenido['id'], $ticket['datos'], 600);
        $this->postJson('/api/biometria/login', $this->captura($ticket))->assertUnprocessable();
        $ticket = app(Biometria::class)->reto('login-contable', 'http://localhost:5150');
        config(['biometria.estacion' => 'otro-equipo']);
        $this->postJson('/api/biometria/login', $this->captura($ticket))->assertUnprocessable();
    }

    public function test_otro_usuario_no_puede_apropiarse_de_huellas_ya_vinculadas(): void
    {
        $admin = $this->administrador();
        $id = $this->postJson('/api/v1/usuarios', [...$this->datosUsuario(), 'huellas' => $this->huellas($admin)])->assertCreated()->json('data.id');
        $guardadas = DB::table('usuario_huellas')->where('usuario_id', $id)->orderBy('indice')->get();
        $huellas = $this->huellas($admin);
        foreach ($huellas as $indice => &$huella) {
            $resultado = json_decode(base64_decode($huella['datos']), true);
            $huella = $this->captura($resultado['ticket'], $guardadas[$indice]->identidad, $guardadas[$indice]->dedo);
        }
        unset($huella);
        $this->postJson('/api/v1/usuarios', [...$this->datosUsuario(), 'usuario' => 'otra', 'huellas' => $huellas])->assertUnprocessable();
        $this->assertDatabaseMissing('usuarios_sistema', ['usuario' => 'otra']);
        $this->assertDatabaseCount('usuario_huellas', 2);
    }
}
