<?php

namespace App\Http\Controllers;

use App\Http\Requests\GuardarHorariosProfesionalRequest;
use App\Models\Consultorio;
use App\Models\Profesional;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HorariosProfesionalesController extends Controller
{
    public function index(): JsonResponse
    {
        $horarios = $this->consulta()->get()->groupBy('profesional_id');
        $medicos = Profesional::with('usuario.sucursalesAsignadas')->where('tipo', 'Médico/a')->orderByDesc('activo')->orderBy('apellidos')->orderBy('nombres')
            ->get(['id', 'usuario_id', 'nombres', 'apellidos', 'especialidades', 'activo'])
            ->map(fn (Profesional $medico): array => [
                'id' => $medico->id, 'nombres' => $medico->nombres, 'apellidos' => $medico->apellidos,
                'especialidades' => $medico->especialidades, 'activo' => $medico->activo,
                'sucursales' => $medico->usuario?->sucursalesAsignadas->where('activo', true)->map(fn ($sucursal): array => ['id' => $sucursal->id, 'nombre' => $sucursal->nombre])->values()->all() ?? [],
                'horarios' => $this->presentar($horarios->get($medico->id, collect())->all()),
            ]);

        return response()->json(['data' => $medicos, 'zona_horaria' => 'America/La_Paz']);
    }

    public function update(GuardarHorariosProfesionalRequest $request, Profesional $profesional): JsonResponse
    {
        $datos = $request->validated();
        DB::transaction(function () use ($datos, $profesional): void {
            $medico = Profesional::whereKey($profesional->id)->lockForUpdate()->firstOrFail();
            if ($medico->tipo !== 'Médico/a' || ! $medico->activo) {
                throw ValidationException::withMessages(['profesional' => 'Selecciona un médico activo para registrar sus horarios.']);
            }
            $sedes = $medico->usuario?->sucursalesAsignadas()->where('activo', true)->pluck('sucursales_inventario.id')->all() ?? [];
            $consultorios = Consultorio::whereIn('id', array_column($datos['horarios'], 'consultorio_id'))->where('activo', true)->get()->keyBy('id');
            foreach ($datos['horarios'] as $indice => $horario) {
                if (! in_array((int) $horario['sucursal_id'], array_map('intval', $sedes), true)) {
                    throw ValidationException::withMessages(["horarios.$indice.sucursal_id" => 'La sucursal debe estar activa y asignada al usuario del médico.']);
                }
                $consultorio = $consultorios->get($horario['consultorio_id']);
                if (! $consultorio || (int) $consultorio->sucursal_id !== (int) $horario['sucursal_id']) {
                    throw ValidationException::withMessages(["horarios.$indice.consultorio_id" => 'Selecciona un consultorio activo de la sucursal elegida.']);
                }
            }
            DB::table('horarios_profesionales')->where('profesional_id', $medico->id)->delete();
            if ($datos['horarios'] !== []) {
                DB::table('horarios_profesionales')->insert(array_map(fn (array $horario): array => [
                    'profesional_id' => $medico->id, 'dia_semana' => $horario['dia_semana'],
                    'hora_inicio' => $horario['hora_inicio'], 'hora_fin' => $horario['hora_fin'],
                    'sucursal_id' => $horario['sucursal_id'], 'consultorio_id' => $horario['consultorio_id'],
                    'consultorio' => $consultorios->get($horario['consultorio_id'])->nombre,
                    'created_at' => now(), 'updated_at' => now(),
                ], $datos['horarios']));
            }
        });

        return response()->json(['data' => $this->presentar($this->consulta()->where('h.profesional_id', $profesional->id)->get()->all()), 'message' => 'Horarios de atención guardados.']);
    }

    private function consulta(): Builder
    {
        return DB::table('horarios_profesionales as h')->leftJoin('sucursales_inventario as s', 's.id', '=', 'h.sucursal_id')
            ->leftJoin('consultorios as c', 'c.id', '=', 'h.consultorio_id')
            ->select('h.*', 's.nombre as sucursal_nombre', 'c.nombre as consultorio_nombre')->orderBy('h.dia_semana')->orderBy('h.hora_inicio');
    }

    /** @param list<object> $horarios @return list<array<string, mixed>> */
    private function presentar(array $horarios): array
    {
        return array_map(fn (object $horario): array => [
            'id' => (int) $horario->id, 'dia_semana' => (int) $horario->dia_semana,
            'hora_inicio' => substr($horario->hora_inicio, 0, 5), 'hora_fin' => substr($horario->hora_fin, 0, 5),
            'sucursal_id' => $horario->sucursal_id !== null ? (int) $horario->sucursal_id : null,
            'consultorio_id' => $horario->consultorio_id !== null ? (int) $horario->consultorio_id : null,
            'sucursal' => $horario->sucursal_nombre, 'consultorio' => $horario->consultorio_nombre ?? $horario->consultorio,
        ], $horarios);
    }
}
