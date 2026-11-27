<?php

namespace App\Http\Controllers;

use App\Jobs\EntregarEvento;
use App\Models\Destino;
use App\Models\Evento;
use App\Webhooks\Assinatura;
use App\Webhooks\StatusEntrega;
use App\Webhooks\VerificacaoAssinatura;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/entrada/{fonte}
 *
 * Faz o mínimo antes de responder: confere, grava e põe na fila. Quem manda webhook
 * costuma esperar poucos segundos; se o repasse rodasse aqui, um destino lento faria
 * a fonte achar que falhou e reenviar.
 */
class EntradaController extends Controller
{
    /** Cabeçalhos que vale guardar junto do evento. Cookie e Authorization ficam de fora. */
    private const CABECALHOS_GUARDADOS = ['content-type', 'user-agent', 'x-assinatura', 'x-forwarded-for'];

    public function __invoke(Request $request, string $fonte): JsonResponse
    {
        /** @var array<string, string> $fontes */
        $fontes = config()->array('webhooks.fontes');
        if (! array_key_exists($fonte, $fontes)) {
            return $this->erro(404, 'Fonte desconhecida.');
        }

        $segredo = $fontes[$fonte];
        if ($segredo === '') {
            // Segredo vazio aceitaria qualquer HMAC calculado com string vazia. Melhor parar.
            return $this->erro(503, 'Segredo da fonte não configurado.');
        }

        $tamanho = (int) $request->header('Content-Length', '0');
        if ($tamanho > config()->integer('webhooks.tamanho_maximo_bytes')) {
            return $this->erro(413, 'Corpo grande demais.');
        }

        $corpo = $request->getContent();
        if (strlen($corpo) > config()->integer('webhooks.tamanho_maximo_bytes')) {
            return $this->erro(413, 'Corpo grande demais.');
        }

        $verificacao = Assinatura::verificar(
            segredo: $segredo,
            cabecalho: $request->header(Assinatura::CABECALHO),
            corpo: $corpo,
            agora: now()->getTimestamp(),
            tolerancia: config()->integer('webhooks.tolerancia_segundos'),
        );
        if ($verificacao !== VerificacaoAssinatura::Valida) {
            return $this->erro(401, $verificacao->mensagem(), ['motivo' => $verificacao->value]);
        }

        // Só depois da assinatura: JSON de quem não provou ser a fonte nem é aberto.
        $dados = json_decode($corpo, true);
        $idExterno = is_array($dados) ? ($dados['id'] ?? null) : null;
        if (! is_string($idExterno) || $idExterno === '' || strlen($idExterno) > 100) {
            return $this->erro(422, 'O corpo precisa ser JSON com um "id" de texto (até 100 caracteres).');
        }
        $tipo = is_string($dados['tipo'] ?? null) ? mb_substr($dados['tipo'], 0, 100) : null;

        try {
            $evento = DB::transaction(function () use ($fonte, $idExterno, $tipo, $corpo, $request): Evento {
                $evento = Evento::create([
                    'fonte' => $fonte,
                    'id_externo' => $idExterno,
                    'tipo' => $tipo,
                    'payload' => $corpo,
                    'cabecalhos' => $this->cabecalhos($request),
                    'recebido_em' => now(),
                ]);

                foreach (Destino::query()->daFonte($fonte)->get() as $destino) {
                    $entrega = $evento->entregas()->create([
                        'destino_id' => $destino->id,
                        'status' => StatusEntrega::Aguardando,
                        'proxima_tentativa_em' => now(),
                    ]);
                    // afterCommit: o worker não pode pegar uma entrega que o rollback ainda vai apagar.
                    EntregarEvento::dispatch($entrega->id, 1)->afterCommit();
                }

                return $evento;
            });
        } catch (UniqueConstraintViolationException) {
            // Mesmo evento de novo: a fonte não recebeu nosso 202 e reenviou, ou mandou duas vezes.
            // Responde 200 (e não erro) pra ela parar de tentar; nada novo é criado.
            $existente = Evento::query()->where('fonte', $fonte)->where('id_externo', $idExterno)->firstOrFail();

            return response()->json([
                'duplicado' => true,
                'id' => $existente->id_externo,
                'recebido_em' => $existente->recebido_em->toIso8601String(),
            ], 200);
        }

        return response()->json([
            'recebido' => true,
            'id' => $evento->id_externo,
            'entregas' => $evento->entregas()->count(),
        ], 202);
    }

    /** @return array<string, string> */
    private function cabecalhos(Request $request): array
    {
        $guardados = [];
        foreach (self::CABECALHOS_GUARDADOS as $nome) {
            $valor = $request->header($nome);
            if (is_string($valor) && $valor !== '') {
                $guardados[$nome] = mb_substr($valor, 0, 300);
            }
        }

        return $guardados;
    }

    /** @param  array<string, string>  $extra */
    private function erro(int $status, string $mensagem, array $extra = []): JsonResponse
    {
        return response()->json(['erro' => $mensagem] + $extra, $status);
    }
}
