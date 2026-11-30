<?php

namespace Tests\Feature;

use App\Flows\Usuarios\Models\UsuarioSistema;
use App\Models\Consultorio;
use App\Models\Profesional;
use Database\Seeders\GestionAccesosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HorariosProfesionalesTest extends TestCase
{
    use RefreshDatabase;

    private function administrar(): void
    {
        $this->seed(GestionAccesosSeeder::class);
        $this->actingAs(UsuarioSistema::factory()->conRol()->create(), 'contable');
    }

    private ?Consultorio $consultorio = null;

    private function sala(): Consultorio
    {
        return $this->consultorio ??= Consultorio::factory()->create();
    }

    private function medico(array $estado = []): Profesional
    {
        $usuario = UsuarioSistema::factory()->create();
        $usuario->sucursalesAsignadas()->attach($this->sala()->sucursal_id);

        return Profesional::factory()->create(['usuario_id' => $usuario->id, ...$estado]);
    }

    private function turno(int $dia = 1, string $inicio = '08:00', string $fin = '12:00'): array
    {
        return ['dia_semana' => $dia, 'hora_inicio' => $inicio, 'hora_fin' => $fin, 'sucursal_id' => $this->sala()->sucursal_id, 'consultorio_id' => $this->sala()->id];
    }

    public function test_exige_sesion_y_separa_consulta_de_edicion(): void
    {
        $medico = $this->medico();
        $url = '/api/v1/profesionales/'.$medico->id.'/horarios';
        $this->getJson('/api/v1/profesionales/horarios')->assertUnauthorized();
        $this->putJson($url, ['horarios' => []])->assertUnauthorized();
        $this->administrar();
        DB::table('permiso_rol')->whereIn('permiso_id', DB::table('permisos')->where('codigo', 'INVENTARIO_GESTIONAR')->select('id'))->delete();
        $this->getJson('/api/v1/profesionales/horarios')->assertOk();
        $this->putJson($url, ['horarios' => [$this->turno()]])->assertForbidden();
        $this->assertDatabaseCount('horarios_profesionales', 0);
    }

    public function test_guarda_y_lee_varios_turnos_por_medico(): void
    {
        $this->administrar();
        $medico = $this->medico();
        Profesional::factory()->create(['tipo' => 'Enfermero/a']);
        $horarios = [$this->turno(3), $this->turno(1, '14:00', '18:00'), $this->turno()];
        $this->putJson('/api/v1/profesionales/'.$medico->id.'/horarios', ['horarios' => $horarios])
            ->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.hora_inicio', '08:00')->assertJsonPath('data.1.hora_inicio', '14:00');
        $this->getJson('/api/v1/profesionales/horarios')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $medico->id)->assertJsonCount(3, 'data.0.horarios')->assertJsonPath('zona_horaria', 'America/La_Paz');
        $this->assertDatabaseHas('horarios_profesionales', ['profesional_id' => $medico->id, 'dia_semana' => 3, 'hora_fin' => '12:00']);
    }

    public function test_reemplaza_y_quita_turnos_solo_del_medico_seleccionado(): void
    {
        $this->administrar();
        $uno = $this->medico();
        $otro = $this->medico();
        foreach ([$uno, $otro] as $medico) {
            $this->putJson('/api/v1/profesionales/'.$medico->id.'/horarios', ['horarios' => [$this->turno()]])->assertOk();
        }
        $url = '/api/v1/profesionales/'.$uno->id.'/horarios';
        $this->putJson($url, ['horarios' => [$this->turno(5)]])->assertOk();
        $this->assertDatabaseCount('horarios_profesionales', 2);
        $this->assertDatabaseMissing('horarios_profesionales', ['profesional_id' => $uno->id, 'dia_semana' => 1]);
        $this->putJson($url, ['horarios' => []])->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('horarios_profesionales', 1);
        $this->assertDatabaseHas('horarios_profesionales', ['profesional_id' => $otro->id, 'dia_semana' => 1]);
    }

    public function test_rechaza_superposiciones_sin_perder_el_horario_anterior(): void
    {
        $this->administrar();
        $medico = $this->medico();
        $url = '/api/v1/profesionales/'.$medico->id.'/horarios';
        $this->putJson($url, ['horarios' => [$this->turno()]])->assertOk();
        $this->putJson($url, ['horarios' => [$this->turno(), [...$this->turno(1, '11:00', '13:00'), 'consultorio_id' => $this->sala()->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('horarios.1.hora_inicio');
        $this->assertDatabaseCount('horarios_profesionales', 1);
        $this->assertDatabaseHas('horarios_profesionales', ['profesional_id' => $medico->id, 'hora_inicio' => '08:00', 'hora_fin' => '12:00']);
        $this->putJson($url, ['horarios' => [$this->turno(), $this->turno(1, '12:00', '14:00')]])->assertOk();
    }

    public function test_valida_dias_horas_y_campos_permitidos(): void
    {
        $this->administrar();
        $medico = $this->medico();
        $url = '/api/v1/profesionales/'.$medico->id.'/horarios';
        foreach ([['hora_inicio' => '25:00'], ['dia_semana' => 8], ['consultorio' => ''], ['profesional_id' => $medico->id]] as $cambio) {
            $this->putJson($url, ['horarios' => [[...$this->turno(), ...$cambio]]])->assertUnprocessable();
        }
        foreach ([['12:00', '08:00'], ['12:00', '12:00'], ['22:00', '06:00']] as [$inicio, $fin]) {
            $this->putJson($url, ['horarios' => [$this->turno(1, $inicio, $fin)]])->assertUnprocessable()->assertJsonValidationErrors('horarios.0.hora_fin');
        }
        $this->putJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('horarios');
        $this->assertDatabaseCount('horarios_profesionales', 0);
    }

    public function test_no_guarda_horarios_para_enfermeria_o_medicos_inactivos(): void
    {
        $this->administrar();
        foreach ([['tipo' => 'Enfermero/a'], ['activo' => false]] as $estado) {
            $medico = $this->medico($estado);
            $this->putJson('/api/v1/profesionales/'.$medico->id.'/horarios', ['horarios' => [$this->turno()]])
                ->assertUnprocessable()->assertJsonValidationErrors('profesional');
        }
        $this->putJson('/api/v1/profesionales/00000000-0000-4000-8000-000000000001/horarios', ['horarios' => []])->assertNotFound();
        $this->assertDatabaseCount('horarios_profesionales', 0);
    }

    public function test_un_medico_puede_tener_turnos_en_varias_sucursales_sin_perder_los_anteriores(): void
    {
        $this->administrar();
        $medico = $this->medico();
        $otra = Consultorio::factory()->create();
        $medico->usuario->sucursalesAsignadas()->attach($otra->sucursal_id);
        $otroTurno = [...$this->turno(1, '14:00', '18:00'), 'sucursal_id' => $otra->sucursal_id, 'consultorio_id' => $otra->id];
        $url = '/api/v1/profesionales/'.$medico->id.'/horarios';
        $this->putJson($url, ['horarios' => [$this->turno(), $otroTurno]])->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/profesionales/horarios')->assertOk()->assertJsonCount(2, 'data.0.sucursales');
        $this->putJson($url, ['horarios' => [$this->turno(1, '09:00', '11:00'), $otroTurno]])->assertOk();
        $this->assertDatabaseHas('horarios_profesionales', ['profesional_id' => $medico->id, 'sucursal_id' => $otra->sucursal_id, 'consultorio_id' => $otra->id, 'hora_inicio' => '14:00']);
        $this->putJson($url, ['horarios' => [$this->turno(), [...$otroTurno, 'hora_inicio' => '11:00', 'hora_fin' => '13:00']]])
            ->assertUnprocessable()->assertJsonValidationErrors('horarios.1.hora_inicio');
        $this->assertDatabaseCount('horarios_profesionales', 2);
    }

    public function test_valida_pertenencia_de_sucursal_y_consultorio_y_sus_estados(): void
    {
        $this->administrar();
        $medico = $this->medico();
        $otra = Consultorio::factory()->create();
        $url = '/api/v1/profesionales/'.$medico->id.'/horarios';
        $this->putJson($url, ['horarios' => [[...$this->turno(), 'sucursal_id' => $otra->sucursal_id, 'consultorio_id' => $otra->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('horarios.0.sucursal_id');
        $this->putJson($url, ['horarios' => [[...$this->turno(), 'consultorio_id' => $otra->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('horarios.0.consultorio_id');
        $this->sala()->update(['activo' => false]);
        $this->putJson($url, ['horarios' => [$this->turno()]])->assertUnprocessable()->assertJsonValidationErrors('horarios.0.consultorio_id');
        $this->sala()->update(['activo' => true]);
        $this->sala()->sucursal->update(['activo' => false]);
        $this->putJson($url, ['horarios' => [$this->turno()]])->assertUnprocessable()->assertJsonValidationErrors('horarios.0.sucursal_id');
        $this->assertDatabaseCount('horarios_profesionales', 0);
    }

    public function test_conserva_lectura_de_horarios_antiguos_hasta_asignar_una_sede(): void
    {
        $this->administrar();
        $medico = $this->medico();
        DB::table('horarios_profesionales')->insert(['profesional_id' => $medico->id, 'dia_semana' => 1, 'hora_inicio' => '08:00', 'hora_fin' => '12:00', 'consultorio' => 'Sala anterior']);
        $this->getJson('/api/v1/profesionales/horarios')->assertOk()->assertJsonPath('data.0.horarios.0.sucursal_id', null)->assertJsonPath('data.0.horarios.0.consultorio', 'Sala anterior');
        $this->putJson('/api/v1/profesionales/'.$medico->id.'/horarios', ['horarios' => [$this->turno()]])->assertOk()->assertJsonPath('data.0.consultorio_id', $this->sala()->id);
        $this->assertDatabaseCount('horarios_profesionales', 1);
    }
}
