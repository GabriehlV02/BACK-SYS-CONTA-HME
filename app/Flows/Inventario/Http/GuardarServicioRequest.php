<?php

namespace App\Flows\Inventario\Http;

use App\Models\CategoriaInventario;
use App\Models\ClasificacionInventario;
use App\Models\SubcategoriaInventario;
use App\Models\TipoInventario;
use App\Models\UnidadInventario;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class GuardarServicioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $nombre = is_string($this->input('nombre')) ? Str::squish($this->input('nombre')) : '';
        $clave = fn (string $campo): string => is_string($this->input($campo)) ? Str::upper(Str::ascii(trim($this->input($campo)))) : '';
        $categoria = CategoriaInventario::where('clave', $clave('categoria'))->first();
        $tipo = is_string($this->input('tipoOpcion')) ? 'tipoOpcion' : 'tipo';
        $servicio = $this->route('servicio');
        $tipoId = $this->has($tipo) ? TipoInventario::where('clave', $clave($tipo))->value('id') : ($servicio?->tipo_id ?? TipoInventario::where('tipo_base', 'SERVICIO')->where('activo', true)->orderBy('clave')->value('id'));
        $this->merge([
            'nombre' => $nombre, 'clave' => Str::upper(Str::ascii($nombre)),
            'tipo_id' => $tipoId,
            'categoria_id' => $this->has('categoria') ? $categoria?->id : $servicio?->categoria_id,
            'subcategoria_id' => $this->has('grupo') ? ($categoria ? SubcategoriaInventario::where('categoria_id', $categoria->id)->where('clave', $clave('grupo'))->value('id') : null) : $servicio?->subcategoria_id,
            'unidad_id' => $this->has('unidadMedida') ? UnidadInventario::where('clave', $clave('unidadMedida'))->value('id') : $servicio?->unidad_id,
            'clasificacion_id' => $this->has('clasificacion') ? ($clave('clasificacion') !== '' ? ClasificacionInventario::where('clave', $clave('clasificacion'))->value('id') : null) : $servicio?->clasificacion_id,
            'precio_venta' => $this->input('precioVenta'),
            'modalidad_cobro' => $this->has('modalidadCobro') ? $this->input('modalidadCobro') : $servicio?->modalidad_cobro,
            'numero_serie' => $this->has('usarNumeroSerie') ? ($this->boolean('usarNumeroSerie') ? $this->input('numeroSerie') : null) : $servicio?->numero_serie,
            'estado' => $this->has('estado') ? $clave('estado') : ($servicio?->estado ?? 'ACTIVO'),
        ]);
    }

    public function rules(): array
    {
        return [
            'nombre' => ['required', 'string', 'max:150'],
            'clave' => ['required', 'string', 'max:150', Rule::unique('servicios', 'clave')->ignore($this->route('servicio'))],
            'descripcion' => ['required', 'string', 'max:1000'],
            'tipo_id' => ['required', 'uuid', Rule::exists('tipos_inventario', 'id')->where('activo', true)->where('tipo_base', 'SERVICIO')],
            'categoria_id' => [Rule::requiredIf($this->filled('categoria') || TipoInventario::whereKey($this->input('tipo_id'))->whereIn('clave', ['LABORATORIO', 'LABORATORIOS'])->exists()), 'nullable', 'uuid', Rule::exists('categorias_inventario', 'id')->where('activo', true)->where('ambito', TipoInventario::whereKey($this->input('tipo_id'))->whereIn('clave', ['LABORATORIO', 'LABORATORIOS'])->exists() ? 'LABORATORIO' : 'GENERAL')],
            'subcategoria_id' => [Rule::requiredIf($this->filled('grupo')), 'nullable', 'uuid', Rule::exists('subcategorias_inventario', 'id')->where('activo', true)->where('categoria_id', $this->input('categoria_id'))],
            'unidad_id' => [Rule::requiredIf($this->filled('unidadMedida')), 'nullable', 'uuid', Rule::exists('unidades_inventario', 'id')->where('activo', true)],
            'clasificacion' => ['nullable', 'string', Rule::exists('clasificaciones_inventario', 'clave')->where('activo', true)],
            'clasificacion_id' => ['nullable', 'uuid', Rule::exists('clasificaciones_inventario', 'id')->where('activo', true)],
            'precio_venta' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'estado' => ['required', Rule::in(['ACTIVO', 'INACTIVO'])],
            'modalidad_cobro' => [Rule::requiredIf($this->esEquipoMedico()), 'nullable', Rule::in(['POR_HORA', 'USO_UNICO'])],
            'usarNumeroSerie' => ['sometimes', 'boolean'],
            'numero_serie' => ['nullable', 'string', 'max:100', Rule::requiredIf($this->boolean('usarNumeroSerie'))],
            'imagen' => ['nullable', 'string', 'max:2000000', 'regex:~^data:image/(?:png|jpeg|webp);base64,[A-Za-z0-9+/=]+$~'],
            'stock' => ['prohibited'], 'lote' => ['prohibited'],
            'precioServicio' => [Rule::prohibitedIf(! $this->esProcedimiento()), 'sometimes', 'required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'insumos' => [Rule::prohibitedIf(! $this->esProcedimiento()), 'sometimes', 'array', 'max:100'],
            'insumos.*' => ['array:itemId,cantidad'],
            'insumos.*.itemId' => ['required', 'integer', 'distinct', Rule::exists('items_inventario', 'id')->where('estado', 'ACTIVO')],
            'insumos.*.cantidad' => ['required', 'numeric', 'min:0.001', 'max:1000000', 'decimal:0,3'],
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'Escribe el nombre del servicio.',
            'clave.unique' => 'Ya existe un servicio con ese nombre.',
            'tipo_id.required' => 'Selecciona un tipo de servicio activo.',
            'tipo_id.exists' => 'Selecciona un tipo de servicio activo.',
            'categoria_id.required' => 'Selecciona una categoría activa.',
            'categoria_id.exists' => 'Selecciona una categoría activa.',
            'subcategoria_id.required' => 'Selecciona una subcategoría activa de la categoría elegida.',
            'subcategoria_id.exists' => 'Selecciona una subcategoría activa de la categoría elegida.',
            'unidad_id.required' => 'Selecciona una unidad de medida activa.',
            'unidad_id.exists' => 'Selecciona una unidad de medida activa.',
            'precio_venta.min' => 'El precio no puede ser negativo.',
            'precio_venta.decimal' => 'El precio admite hasta dos decimales.',
            'modalidad_cobro.required' => 'Selecciona si el equipo se cobra por hora o por uso único.',
            'modalidad_cobro.in' => 'La modalidad debe ser por hora o por uso único.',
        ];
    }

    public function datosServicio(): array
    {
        return $this->safe()->except(['clasificacion', 'usarNumeroSerie', 'precioServicio', 'insumos']);
    }

    public function esProcedimiento(): bool
    {
        return TipoInventario::whereKey($this->input('tipo_id'))->where('clave', 'PROCEDIMIENTOS')->exists();
    }

    private function esEquipoMedico(): bool
    {
        $tipo = TipoInventario::find($this->input('tipo_id'));

        return $tipo && (Str::upper(Str::ascii(Str::squish($tipo->nombre))) === 'EQUIPOS MEDICOS'
            || Str::upper(Str::ascii(Str::squish($tipo->clave))) === 'EQUIPOS MEDICOS');
    }
}
