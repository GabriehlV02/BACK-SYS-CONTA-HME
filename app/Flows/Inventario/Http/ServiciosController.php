<?php

namespace App\Flows\Inventario\Http;

use App\Flows\Inventario\AccesoAlmacenes;
use App\Http\Controllers\Controller;
use App\Models\ItemInventario;
use App\Models\Servicio;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiciosController extends Controller
{
    private const RELACIONES = ['tipo', 'categoria', 'subcategoria', 'unidad', 'clasificacion', 'insumos.unidad'];

    public function index(): JsonResponse
    {
        return response()->json(['data' => Servicio::with(self::RELACIONES)->orderBy('nombre')->orderBy('id')->get()->map($this->datos(...))]);
    }

    public function store(GuardarServicioRequest $request): JsonResponse
    {
        $servicio = DB::transaction(function () use ($request): Servicio {
            $servicio = Servicio::create($request->datosServicio());
            $this->guardarPaquete($request, $servicio);

            return $servicio;
        });

        return response()->json(['data' => $this->datos($servicio->load(self::RELACIONES))], 201);
    }

    public function update(GuardarServicioRequest $request, Servicio $servicio): JsonResponse
    {
        $servicio = DB::transaction(function () use ($request, $servicio): Servicio {
            $servicio = Servicio::whereKey($servicio->id)->lockForUpdate()->firstOrFail();
            $servicio->update($request->datosServicio());
            $this->guardarPaquete($request, $servicio);

            return $servicio;
        });

        return response()->json(['data' => $this->datos($servicio->load(self::RELACIONES))]);
    }

    private function datos(Servicio $servicio): array
    {
        return [
            'id' => $servicio->id, 'codigo' => 'SRV-'.str_pad((string) $servicio->id, 6, '0', STR_PAD_LEFT),
            'nombre' => $servicio->nombre, 'descripcion' => $servicio->descripcion,
            'tipo' => 'Servicio', 'tipoOpcion' => $servicio->tipo->clave,
            'categoria' => $servicio->categoria?->clave ?? '', 'grupo' => $servicio->subcategoria?->clave ?? '',
            'unidadMedida' => $servicio->unidad?->clave ?? '', 'clasificacion' => $servicio->clasificacion?->clave ?? '',
            'precioVenta' => $servicio->precio_venta, 'estado' => $servicio->estado, 'stock' => 0,
            'modalidadCobro' => $servicio->modalidad_cobro,
            'numeroSerie' => $servicio->numero_serie ?? '', 'usarNumeroSerie' => filled($servicio->numero_serie),
            'imagen' => $servicio->imagen,
            'precioServicio' => $servicio->precio_servicio ?? $servicio->precio_venta,
            'insumos' => $servicio->insumos->map(fn (ItemInventario $item): array => [
                'itemId' => $item->id, 'codigo' => $item->codigo, 'nombre' => $item->nombre_comercial,
                'unidad' => $item->unidad?->nombre ?? '', 'cantidad' => $item->pivot->cantidad,
                'precioUnitario' => $item->pivot->precio_unitario,
                'subtotal' => $this->subtotal($item->pivot->precio_unitario, $item->pivot->cantidad),
            ])->values(),
        ];
    }

    private function subtotal(string $precio, string $cantidad): string
    {
        return bcdiv(bcadd(bcmul($precio, $cantidad, 5), '0.005', 5), '1', 2);
    }

    private function guardarPaquete(GuardarServicioRequest $request, Servicio $servicio): void
    {
        if (! $request->esProcedimiento()) {
            $servicio->insumos()->detach();
            $servicio->precio_servicio = null;
            $servicio->save();

            return;
        }
        $anteriores = $servicio->insumos()->get()->keyBy('id');
        $filas = $request->validated('insumos') ?? $anteriores->map(fn (ItemInventario $item): array => ['itemId' => $item->id, 'cantidad' => $item->pivot->cantidad])->values()->all();
        $precioServicio = (string) ($request->validated('precioServicio') ?? ($anteriores->isNotEmpty() ? $servicio->precio_servicio : null) ?? $servicio->precio_venta);
        $total = bcadd($precioServicio, '0', 2);
        $items = app(AccesoAlmacenes::class)->items(ItemInventario::query())
            ->whereIn('id', array_column($filas, 'itemId'))->where('estado', 'ACTIVO')
            ->whereHas('productoBase', fn ($query) => $query->where('estado', 'ACTIVO')
                ->whereHas('tipo', fn ($tipo) => $tipo->where('activo', true)->whereIn('tipo_base', ['INSUMO', 'PRODUCTO'])))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $composicion = [];
        foreach ($filas as $indice => $fila) {
            $item = $items->get($fila['itemId']);
            if (! $item) {
                throw ValidationException::withMessages(["insumos.$indice.itemId" => 'Selecciona un insumo activo y accesible del catálogo.']);
            }
            $precio = (string) ($anteriores->get($item->id)?->pivot->precio_unitario ?? $item->precio_1);
            $composicion[$item->id] = ['cantidad' => $fila['cantidad'], 'precio_unitario' => $precio];
            $total = bcadd($total, $this->subtotal($precio, (string) $fila['cantidad']), 2);
        }
        if (bccomp($total, '9999999999.99', 2) > 0) {
            throw ValidationException::withMessages(['insumos' => 'El total del paquete supera el importe permitido.']);
        }
        $servicio->insumos()->sync($composicion);
        $servicio->precio_servicio = $precioServicio;
        $servicio->precio_venta = $total;
        $servicio->save();
    }
}
