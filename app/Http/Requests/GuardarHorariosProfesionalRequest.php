<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class GuardarHorariosProfesionalRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user('contable')?->can('ADMINISTRAR_CATALOGO') && $this->user('contable')?->can('INVENTARIO_GESTIONAR');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'horarios' => ['present', 'array', 'list', 'max:70'],
            'horarios.*' => ['required', 'array:dia_semana,hora_inicio,hora_fin,sucursal_id,consultorio_id'],
            'horarios.*.dia_semana' => ['required', 'integer', 'between:1,7'],
            'horarios.*.hora_inicio' => ['required', 'date_format:H:i'],
            'horarios.*.hora_fin' => ['required', 'date_format:H:i'],
            'horarios.*.sucursal_id' => ['required', 'integer', 'min:1'],
            'horarios.*.consultorio_id' => ['required', 'integer', 'min:1'],
        ];
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $anteriores = [];
            foreach ($this->input('horarios') as $indice => $horario) {
                if ($horario['hora_inicio'] >= $horario['hora_fin']) {
                    $validator->errors()->add("horarios.$indice.hora_fin", 'La hora de fin debe ser posterior a la de inicio. Divide los turnos nocturnos en dos días.');
                }
                foreach ($anteriores[$horario['dia_semana']] ?? [] as $anterior) {
                    if ($horario['hora_inicio'] < $anterior['hora_fin'] && $horario['hora_fin'] > $anterior['hora_inicio']) {
                        $validator->errors()->add("horarios.$indice.hora_inicio", 'Los turnos del médico no pueden superponerse, aunque sean en distintas sucursales o consultorios.');
                    }
                }
                $anteriores[$horario['dia_semana']][] = $horario;
            }
        }];
    }
}
