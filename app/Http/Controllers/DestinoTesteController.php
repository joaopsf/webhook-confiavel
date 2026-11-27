<?php

namespace App\Http\Controllers;

use App\Webhooks\DestinoTeste;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /destino-teste: o "sistema de outra pessoa" que recebe o repasse. */
class DestinoTesteController extends Controller
{
    public function __invoke(Request $request, DestinoTeste $destino): JsonResponse
    {
        $config = DestinoTeste::config();

        if ($config['latencia_ms'] > 0) {
            usleep($config['latencia_ms'] * 1000);
        }

        $eventoId = $request->header('X-Evento-Id');
        $resposta = $destino->responder($config, is_string($eventoId) ? $eventoId : null);

        return response()->json($resposta['corpo'], $resposta['status']);
    }
}
