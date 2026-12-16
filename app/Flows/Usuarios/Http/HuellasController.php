<?php

namespace App\Flows\Usuarios\Http;

use App\Flows\Usuarios\Models\UsuarioSistema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class HuellasController
{
    public function retoRegistro(Request $request, Biometria $biometria): JsonResponse
    {
        $datos = $request->validate(['indice' => 'required|integer|between:1,2', 'registro' => 'required|uuid',
            'destino' => 'nullable|uuid|exists:usuarios_sistema,id']);

        return response()->json($biometria->reto('registrar', $request->header('X-HME-Origin', ''),
            (string) $request->user('contable')->id, $datos['indice'], $datos['destino'] ?? null, $datos['registro']))->header('Cache-Control', 'no-store');
    }

    public function retoLogin(Request $request, Biometria $biometria): JsonResponse
    {
        return response()->json($biometria->reto('login-contable', $request->header('X-HME-Origin', '')))->header('Cache-Control', 'no-store');
    }

    public function login(Request $request, Biometria $biometria): JsonResponse
    {
        $datos = $request->validate(['datos' => 'required|string|max:8192', 'firma' => 'required|string|size:64']);
        $captura = $biometria->verificar($datos, 'login-contable');

        return Cache::lock('biometria-login:'.$captura['id'], 10)->block(3, function () use ($captura, $request, $biometria): JsonResponse {
            $biometria->consumir($captura);
            $id = DB::table('usuario_huellas')->where('estacion', $captura['estacion'])
                ->where('identidad', $captura['identidad'])->where('dedo', $captura['dedo'])->value('usuario_id');
            $usuario = $id ? UsuarioSistema::find($id) : null;
            abort_unless($usuario && $usuario->estado === 'ACTIVO' && $usuario->tipo_usuario === 'EMPRESA' && $usuario->tieneAccesoContable(), 401, 'Huella no registrada o acceso no habilitado.');
            Auth::guard('contable')->login($usuario);
            $request->session()->regenerate();

            return app(SesionController::class)->show($request);
        });
    }

    public function guardar(array $capturas, string $usuario, string $actor, ?string $destino): array
    {
        $biometria = app(Biometria::class);
        $verificadas = [];
        foreach ($capturas as $indice => $captura) {
            $datos = $biometria->verificar($captura, 'registrar');
            abort_unless($datos['actor'] === $actor && $datos['destino'] === $destino && $datos['indice'] === $indice + 1, 422, 'Las huellas no corresponden a este registro.');
            $verificadas[] = $datos;
        }
        abort_unless(count($verificadas) === 2 && $verificadas[0]['registro'] === $verificadas[1]['registro']
            && $verificadas[0]['identidad'] !== $verificadas[1]['identidad'] && $verificadas[0]['dedo'] !== $verificadas[1]['dedo'], 422, 'Registra dos dedos diferentes para el mismo usuario.');
        foreach ($verificadas as $datos) {
            abort_if(DB::table('usuario_huellas')->where('estacion', $datos['estacion'])->where('identidad', $datos['identidad'])
                ->where('usuario_id', '!=', $usuario)->exists(), 422, 'Una de las huellas ya pertenece a otro usuario.');
        }
        DB::table('usuario_huellas')->where('usuario_id', $usuario)->delete();
        foreach ($verificadas as $indice => $datos) {
            DB::table('usuario_huellas')->insert(['usuario_id' => $usuario, 'indice' => $indice + 1, 'estacion' => $datos['estacion'],
                'identidad' => $datos['identidad'], 'dedo' => $datos['dedo'], 'created_at' => now(), 'updated_at' => now()]);
        }

        return $verificadas;
    }
}
