<?php

namespace App\Flows\Inventario;

use App\Models\ItemInventario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ConsultarMovimientosItem
{
    /** @param list<int>|null $almacenIds @return array<string, mixed> */
    public function handle(?int $itemId, ?array $almacenIds, CarbonImmutable $desde, CarbonImmutable $hasta, string $agrupacion, int $pagina): array
    {
        $almacenes = DB::table('almacenes_inventario as a')->leftJoin('sucursales_inventario as s', 's.id', '=', 'a.sucursal_id')
            ->when($almacenIds !== null, fn ($q) => $q->whereIn('a.id', $almacenIds))->get(['a.id', 'a.nombre', 's.nombre as sucursal'])
            ->mapWithKeys(fn (object $a): array => [$a->id => trim($a->nombre.' · '.($a->sucursal ?? ''), ' ·')])->all();
        $eventos = [];
        $agregar = function (string $id, string $fecha, string $tipo, string $origen, float $cantidad, int $almacenId, string $referencia, string $lote, int $productoId, string $ventaId = '') use (&$eventos, $almacenes): void {
            $mil = (int) round($cantidad * 1000);
            if ($mil <= 0) {
                return;
            }
            abort_if(count($eventos) >= 10000, 422, 'Hay demasiados movimientos. Reduce el rango de fechas para consultar el detalle.');
            $zona = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) ? 'America/La_Paz' : config('app.timezone');
            $eventos[] = ['id' => $id, 'fecha' => CarbonImmutable::parse($fecha, $zona)->setTimezone('America/La_Paz')->toIso8601String(),
                'tipo' => $tipo, 'origen' => $origen, 'cantidad' => $mil / 1000, 'almacenId' => $almacenId,
                'almacen' => $almacenes[$almacenId] ?? 'Almacén', 'referencia' => $referencia, 'lote' => $lote, 'itemId' => $productoId, 'ventaId' => $ventaId];
        };
        $inicio = $desde->startOfDay()->setTimezone(config('app.timezone'))->toDateTimeString();
        $fin = $hasta->addDay()->startOfDay()->setTimezone(config('app.timezone'))->toDateTimeString();
        $entradas = DB::table('detalles_ingreso_stock as d')->join('ingresos_stock as i', 'i.id', '=', 'd.ingreso_id')->join('lotes_items as l', 'l.id', '=', 'd.lote_id')
            ->when($itemId !== null, fn ($q) => $q->where('l.item_id', $itemId))->whereBetween('i.fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->when($almacenIds !== null, fn ($q) => $q->whereIn('i.almacen_id', $almacenIds))
            ->select(['d.id', 'i.fecha', 'd.cantidad', 'i.almacen_id', 'i.id as referencia', 'l.numero as lote', 'l.item_id']);
        foreach ($entradas->limit(10001)->cursor() as $fila) {
            $agregar('ingreso-'.$fila->id, $fila->fecha, 'entrada', 'Compra', (float) $fila->cantidad, (int) $fila->almacen_id, 'ING-'.$fila->referencia, $fila->lote ?? '', (int) $fila->item_id);
        }
        $ventas = DB::table('ventas_clinicas_salidas as s')->join('lotes_items as l', 'l.id', '=', 's.lote_id')->join('carritos_venta as v', 'v.id', '=', 's.venta_id')
            ->when($itemId !== null, fn ($q) => $q->where('l.item_id', $itemId))->where('v.estado', 'COMPLETADA')->where('s.created_at', '>=', $inicio)->where('s.created_at', '<', $fin)
            ->when($almacenIds !== null, fn ($q) => $q->whereIn('s.almacen_id', $almacenIds))
            ->select(['s.id', 's.created_at as fecha', 's.cantidad', 's.almacen_id', 'v.codigo as referencia', 'l.numero as lote', 'l.item_id', 's.venta_id']);
        foreach ($ventas->limit(10001)->cursor() as $fila) {
            $agregar('venta-'.$fila->id, $fila->fecha, 'salida', 'Venta', (float) $fila->cantidad, (int) $fila->almacen_id, $fila->referencia, $fila->lote ?? '', (int) $fila->item_id, (string) $fila->venta_id);
        }
        $consumos = DB::table('clinico_consumos_inventario')->when($itemId !== null, fn ($q) => $q->where('item_id', $itemId))->where('created_at', '>=', $inicio)->where('created_at', '<', $fin)
            ->when($almacenIds !== null, fn ($q) => $q->whereIn('almacen_id', $almacenIds))->select(['id', 'created_at', 'cantidad', 'almacen_id', 'item_id']);
        foreach ($consumos->limit(10001)->cursor() as $fila) {
            $agregar('consumo-'.$fila->id, $fila->created_at, 'salida', 'Consumo clínico', (float) $fila->cantidad, (int) $fila->almacen_id, 'CON-'.strtoupper(substr($fila->id, 0, 8)), '', (int) $fila->item_id);
        }
        $traspasos = DB::table('clinico_solicitudes_insumos')->where('estado', 'dispensada')->where('dispensado_en', '>=', $inicio)->where('dispensado_en', '<', $fin)
            ->when($almacenIds !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('almacen_origen_id', $almacenIds)->orWhereIn('almacen_destino_id', $almacenIds)))
            ->select(['id', 'movimientos', 'dispensado_en', 'almacen_origen_id', 'almacen_destino_id']);
        $revisados = 0;
        foreach ($traspasos->limit(10001)->cursor() as $fila) {
            abort_if(++$revisados > 10000, 422, 'Hay demasiados traspasos. Reduce el rango de fechas para consultar el detalle.');
            foreach (json_decode($fila->movimientos ?? '[]', true, 512, JSON_THROW_ON_ERROR) as $indice => $linea) {
                if ($itemId !== null && (int) ($linea['item_id'] ?? 0) !== $itemId) {
                    continue;
                }
                foreach (['salida' => $fila->almacen_origen_id, 'entrada' => $fila->almacen_destino_id] as $tipo => $almacenId) {
                    if ($almacenIds !== null && ! in_array((int) $almacenId, $almacenIds, true)) {
                        continue;
                    }
                    $agregar('traspaso-'.$fila->id.'-'.$indice.'-'.$tipo, $fila->dispensado_en, $tipo, 'Traspaso de insumos', (float) $linea['cantidad'], (int) $almacenId, 'SOL-'.strtoupper(substr($fila->id, 0, 8)), '', (int) $linea['item_id']);
                }
            }
        }
        if (Schema::hasTable('farmacia_devoluciones')) {
            $devoluciones = DB::table('farmacia_devoluciones')->where('created_at', '>=', $inicio)->where('created_at', '<', $fin)
                ->when($almacenIds !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('almacen_origen_id', $almacenIds)->orWhereIn('almacen_destino_id', $almacenIds)));
            $revisados = 0;
            foreach ($devoluciones->limit(10001)->cursor() as $fila) {
                abort_if(++$revisados > 10000, 422, 'Hay demasiadas devoluciones. Reduce el rango de fechas.');
                foreach (json_decode($fila->movimientos, true, 512, JSON_THROW_ON_ERROR) as $indice => $linea) {
                    $productoId = (int) ($linea['item_id'] ?? $linea['itemId'] ?? 0);
                    abort_if($productoId <= 0, 422, 'Una devolución de farmacia no identifica el producto. Revisa la devolución antes de emitir el reporte.');
                    if ($itemId !== null && $productoId !== $itemId) {
                        continue;
                    }
                    foreach (['salida' => $fila->almacen_origen_id, 'entrada' => $fila->almacen_destino_id] as $tipo => $almacenId) {
                        if ($almacenIds !== null && ! in_array((int) $almacenId, $almacenIds, true)) {
                            continue;
                        }
                        $agregar('devolucion-'.$fila->id.'-'.$indice.'-'.$tipo, $fila->created_at, $tipo, 'Devolución de farmacia', (float) $linea['cantidad'], (int) $almacenId, 'DEV-'.strtoupper(substr($fila->id, 0, 8)), $linea['lote'] ?? '', $productoId);
                    }
                }
            }
        }
        $periodos = [];
        $primerPeriodo = $agrupacion === 'semana' ? $desde->startOfWeek(CarbonImmutable::MONDAY) : $desde->startOfMonth();
        for ($cursor = $primerPeriodo; $cursor->lessThanOrEqualTo($hasta); $cursor = $agrupacion === 'semana' ? $cursor->addWeek() : $cursor->addMonth()) {
            $ultimoDia = $agrupacion === 'semana' ? $cursor->addDays(6) : $cursor->endOfMonth()->startOfDay();
            $periodos[$cursor->toDateString()] = ['inicio' => $cursor->toDateString(), 'desde' => $cursor->max($desde)->toDateString(), 'hasta' => $ultimoDia->min($hasta)->toDateString(), 'entradas' => 0, 'salidas' => 0];
        }
        $totales = ['entradas' => 0, 'salidas' => 0];
        foreach ($eventos as $evento) {
            $fecha = CarbonImmutable::parse($evento['fecha']);
            $clave = ($agrupacion === 'semana' ? $fecha->startOfWeek(CarbonImmutable::MONDAY) : $fecha->startOfMonth())->toDateString();
            $campo = $evento['tipo'] === 'entrada' ? 'entradas' : 'salidas';
            $mil = (int) round($evento['cantidad'] * 1000);
            $periodos[$clave][$campo] += $mil;
            $totales[$campo] += $mil;
        }
        $resumen = array_map(fn (array $p): array => [...$p, 'entradas' => $p['entradas'] / 1000, 'salidas' => $p['salidas'] / 1000, 'neto' => ($p['entradas'] - $p['salidas']) / 1000], array_values($periodos));
        $ordenados = collect($eventos)->sortBy([['fecha', 'desc'], ['id', 'asc']])->values();
        $reporte = [];
        if ($itemId === null) {
            $resumir = function (Collection $filas): array {
                $cantidad = fn (Collection $seleccion): float => $seleccion->sum(fn (array $e): int => (int) round($e['cantidad'] * 1000)) / 1000;
                $ventas = $filas->where('origen', 'Venta');

                return ['entradas' => $cantidad($filas->where('tipo', 'entrada')), 'salidas' => $cantidad($filas->where('tipo', 'salida')),
                    'vendidas' => $cantidad($ventas), 'ventas' => $ventas->pluck('ventaId')->unique()->count(),
                    'consumos' => $cantidad($filas->where('origen', 'Consumo clínico')), 'operaciones' => $filas->count()];
            };
            $reporte['resumen'] = $resumir($ordenados);
            $porAlmacen = $ordenados->groupBy('almacenId');
            $reporte['porAlmacen'] = collect($almacenes)->map(fn (string $nombre, int $id): array => [
                'id' => $id, 'nombre' => $nombre, ...$resumir($porAlmacen->get($id, collect())),
            ])->values()->all();
            $items = ItemInventario::with('unidad')->whereIn('id', $ordenados->pluck('itemId')->unique())->get()->keyBy('id');
            $reporte['porItem'] = $ordenados->groupBy(fn (array $e): string => $e['almacenId'].'-'.$e['itemId'])
                ->map(function (Collection $filas) use ($items, $resumir): array {
                    $primero = $filas->first();
                    $item = $items->get($primero['itemId']);

                    return ['itemId' => $primero['itemId'], 'codigo' => $item?->codigo ?? '—', 'nombre' => $item?->nombre_comercial ?? 'Ítem no disponible',
                        'unidad' => $item?->unidad?->nombre ?? '—', 'almacenId' => $primero['almacenId'], 'almacen' => $primero['almacen'], ...$resumir($filas)];
                })->sortByDesc('vendidas')->values()->all();
            $ordenados = $ordenados->map(fn (array $e): array => [...$e, 'codigo' => $items->get($e['itemId'])?->codigo ?? '—',
                'item' => $items->get($e['itemId'])?->nombre_comercial ?? 'Ítem no disponible', 'unidad' => $items->get($e['itemId'])?->unidad?->nombre ?? '—']);
        }

        return ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(), 'agrupacion' => $agrupacion,
            ...$reporte,
            'totales' => ['entradas' => $totales['entradas'] / 1000, 'salidas' => $totales['salidas'] / 1000, 'neto' => ($totales['entradas'] - $totales['salidas']) / 1000],
            'periodos' => $resumen, 'movimientos' => $ordenados->slice(($pagina - 1) * 50, 50)->values()->all(),
            'paginacion' => ['pagina' => $pagina, 'ultima' => max(1, (int) ceil($ordenados->count() / 50)), 'total' => $ordenados->count()]];
    }
}
