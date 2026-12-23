<?php

namespace App\Flows\Inventario\Http;

use App\Flows\Inventario\AccesoAlmacenes;
use App\Flows\Inventario\ConsultarMovimientosItem;
use App\Http\Controllers\Controller;
use App\Models\AlmacenInventario;
use App\Models\ItemInventario;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StockBajoController extends Controller
{
    public function __construct(private AccesoAlmacenes $acceso) {}

    public function index(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'umbral' => ['sometimes', 'numeric', 'min:0', 'max:1000000', 'decimal:0,3'],
            'almacen_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'buscar' => ['sometimes', 'nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $ids = $this->almacenes($datos);
        $umbral = (float) ($datos['umbral'] ?? 10);
        $query = $this->items($ids)->where('items_inventario.estado', 'ACTIVO')->whereRaw('COALESCE(stock.disponible, 0) <= CAST(? AS NUMERIC)', [$umbral]);
        $buscar = trim($datos['buscar'] ?? '');
        if ($buscar !== '') {
            $query->where(function (Builder $q) use ($buscar): void {
                $q->whereLike('nombre_comercial', '%'.$buscar.'%')->orWhereLike('marca', '%'.$buscar.'%');
                if (preg_match('/^(?:ITM-)?0*(\d+)$/i', $buscar, $coincidencia)) {
                    $q->orWhere('items_inventario.id', (int) $coincidencia[1]);
                }
            });
        }
        $pagina = $query->orderBy('stock_actual')->orderBy('items_inventario.id')->paginate(25)->through(fn (ItemInventario $item): array => $this->presentar($item));
        $almacenes = $this->acceso->almacenes(AlmacenInventario::with('sucursal'))->orderBy('nombre')->get()->map(fn (AlmacenInventario $a): array => ['id' => $a->id, 'nombre' => $a->nombre, 'sucursal' => $a->sucursal?->nombre]);

        return response()->json([...$pagina->toArray(), 'umbral' => $umbral, 'almacenes' => $almacenes]);
    }

    public function movimientos(Request $request, ItemInventario $item, ConsultarMovimientosItem $consulta): JsonResponse
    {
        $datos = $request->validate([
            'almacen_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'desde' => ['sometimes', 'date_format:Y-m-d'],
            'hasta' => ['sometimes', 'date_format:Y-m-d'],
            'agrupacion' => ['sometimes', Rule::in(['semana', 'mes'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $ids = $this->almacenes($datos);
        abort_unless($this->acceso->items(ItemInventario::query())->whereKey($item->id)->exists(), 404);
        $visible = $this->items($ids, false)->whereKey($item->id)->first();
        abort_unless($visible, 404);
        $hoy = CarbonImmutable::today('America/La_Paz');
        $desde = isset($datos['desde']) ? CarbonImmutable::parse($datos['desde'], 'America/La_Paz') : $hoy->subMonthsNoOverflow(5)->startOfMonth();
        $hasta = isset($datos['hasta']) ? CarbonImmutable::parse($datos['hasta'], 'America/La_Paz') : $hoy;
        abort_if($hasta->lessThan($desde) || $desde->diffInDays($hasta) > 366, 422, 'Selecciona un rango ordenado de hasta 366 días.');

        return response()->json(['item' => $this->presentar($visible), ...$consulta->handle($item->id, $ids, $desde, $hasta, $datos['agrupacion'] ?? 'mes', (int) ($datos['page'] ?? 1))]);
    }

    public function reporteMensual(Request $request, ConsultarMovimientosItem $consulta): JsonResponse
    {
        $datos = $request->validate([
            'mes' => ['sometimes', 'date_format:Y-m'],
            'almacen_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $ids = $this->almacenes($datos);
        $desde = isset($datos['mes']) ? CarbonImmutable::createFromFormat('!Y-m', $datos['mes'], 'America/La_Paz') : CarbonImmutable::today('America/La_Paz')->startOfMonth();
        $almacenes = $this->acceso->almacenes(AlmacenInventario::with('sucursal'))->orderBy('nombre')->get()
            ->map(fn (AlmacenInventario $a): array => ['id' => $a->id, 'nombre' => $a->nombre, 'sucursal' => $a->sucursal?->nombre]);

        return response()->json(['mes' => $desde->format('Y-m'), 'almacenes' => $almacenes,
            ...$consulta->handle(null, $ids, $desde, $desde->endOfMonth()->startOfDay(), 'mes', (int) ($datos['page'] ?? 1))]);
    }

    /** @param array<string, mixed> $datos @return list<int>|null */
    private function almacenes(array $datos): ?array
    {
        if (isset($datos['almacen_id'])) {
            $this->acceso->exigir((int) $datos['almacen_id']);

            return [(int) $datos['almacen_id']];
        }

        return $this->acceso->ids();
    }

    /** @param list<int>|null $ids */
    private function items(?array $ids, bool $filtrarPorExistencia = true): Builder
    {
        $stock = DB::table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')
            ->when($ids !== null, fn ($q) => $q->whereIn('e.almacen_id', $ids))
            ->selectRaw('l.item_id, SUM(e.cantidad) as disponible')->groupBy('l.item_id');

        return ItemInventario::query()->with('unidad')
            ->when($filtrarPorExistencia && $ids !== null, fn (Builder $q) => $q->whereHas('lotes.existencias', fn (Builder $e) => $e->whereIn('almacen_id', $ids)))
            ->leftJoinSub($stock, 'stock', 'stock.item_id', '=', 'items_inventario.id')
            ->select('items_inventario.*')->selectRaw('COALESCE(stock.disponible, 0) as stock_actual');
    }

    /** @return array{id: int, codigo: string, nombre: string, marca: string, presentacion: string, unidad: string, stock: float} */
    private function presentar(ItemInventario $item): array
    {
        return ['id' => $item->id, 'codigo' => $item->codigo, 'nombre' => $item->nombre_comercial, 'marca' => $item->marca, 'presentacion' => $item->presentacion, 'unidad' => $item->unidad->nombre, 'stock' => (float) $item->stock_actual];
    }
}
