<?php

namespace App\Http\Controllers;

use App\Flows\Inventario\AccesoAlmacenes;
use App\Models\Consultorio;
use App\Models\SucursalInventario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ConsultoriosController extends Controller
{
    public function index(AccesoAlmacenes $acceso): JsonResponse
    {
        $sucursales = $acceso->sucursales(SucursalInventario::query())->select('sucursales_inventario.id');
        $consultorios = Consultorio::with('sucursal:id,nombre')->whereIn('sucursal_id', $sucursales)->orderBy('nombre')->orderBy('id')->get();

        return response()->json(['data' => $consultorios->map(fn (Consultorio $consultorio): array => $this->presentar($consultorio))]);
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:150'],
            'sucursalId' => ['required', 'integer', Rule::exists('sucursales_inventario', 'id')->where('activo', true)],
            'ubicacion' => ['nullable', 'string', 'max:250'],
        ]);
        $consultorio = Consultorio::create([
            'nombre' => $datos['nombre'], 'codigo' => 'CON-'.Str::upper(Str::random(20)), 'sucursal_id' => $datos['sucursalId'],
            'ubicacion' => $datos['ubicacion'] ?? null, 'activo' => true,
        ]);

        return response()->json(['data' => $this->presentar($consultorio->load('sucursal:id,nombre'))], 201);
    }

    /** @return array{id: int, nombre: string, codigo: string, sucursalId: int, sucursal: string, ubicacion: string, estado: string} */
    private function presentar(Consultorio $consultorio): array
    {
        return ['id' => $consultorio->id, 'nombre' => $consultorio->nombre, 'codigo' => $consultorio->codigo,
            'sucursalId' => $consultorio->sucursal_id, 'sucursal' => $consultorio->sucursal->nombre,
            'ubicacion' => $consultorio->ubicacion ?? '', 'estado' => $consultorio->activo ? 'Activo' : 'Inactivo'];
    }
}
