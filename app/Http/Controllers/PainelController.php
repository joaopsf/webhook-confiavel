<?php

namespace App\Http\Controllers;

use App\Models\Destino;
use App\Models\Entrega;
use App\Models\Evento;
use App\Models\Tentativa;
use App\Webhooks\Assinatura;
use App\Webhooks\DestinoTeste;
use App\Webhooks\StatusEntrega;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PainelController extends Controller
{
    private const FONTE = 'demo';

    public function index(): View
    {
        return view('painel', [
            'urlEntrada' => url('/api/entrada/'.self::FONTE),
            'destinos' => Destino::query()->orderBy('id')->get(),
            'destinoTeste' => DestinoTeste::config(),
            'tentativasMaximas' => config()->integer('webhooks.repasse.tentativas_maximas'),
            'tolerancia' => config()->integer('webhooks.tolerancia_segundos'),
            'segredoConfigurado' => config()->string('webhooks.fontes.'.self::FONTE, '') !== '',
        ]);
    }

    /** O que o painel desenha a cada consulta (polling). Só as entregas mais recentes. */
    public function estado(): JsonResponse
    {
        $entregas = Entrega::query()
            ->with(['evento', 'destino', 'historico'])
            ->latest('id')
            ->limit(15)
            ->get()
            ->map(fn (Entrega $e): array => [
                'id' => $e->id,
                'evento' => $e->evento->id_externo,
                'tipo' => $e->evento->tipo,
                'recebido_em' => $e->evento->recebido_em->toIso8601String(),
                'destino' => $e->destino->nome,
                'status' => $e->status->value,
                'tentativas' => $e->tentativas,
                'proxima_tentativa_em' => $e->proxima_tentativa_em?->toIso8601String(),
                'motivo' => $e->motivo,
                'historico' => $e->historico->map(fn (Tentativa $t): array => [
                    'numero' => $t->numero,
                    'resultado' => $t->resultado->value,
                    'status_http' => $t->status_http,
                    'duracao_ms' => $t->duracao_ms,
                    'erro' => $t->erro,
                    'trecho' => $t->trecho_resposta,
                    'espera' => $t->espera_segundos,
                    'feita_em' => $t->feita_em->toIso8601String(),
                ])->all(),
            ]);

        $contagem = ['aguardando' => 0, 'entregue' => 0, 'morta' => 0];
        foreach (Entrega::query()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->get() as $linha) {
            /** @var object{status: string, total: int|string} $linha */
            $contagem[$linha->status] = (int) $linha->total;
        }

        return response()->json([
            'agora' => now()->toIso8601String(),
            'eventos' => Evento::query()->count(),
            'contagem' => $contagem,
            'destino_teste' => DestinoTeste::config(),
            'entregas' => $entregas,
        ]);
    }

    /**
     * Monta e assina um evento de teste. Quem manda pra /api/entrada é o navegador,
     * então o pedido passa pelo mesmo caminho de um webhook de verdade.
     * O segredo nunca sai do servidor; sai só a assinatura daquele corpo.
     *
     * Com "corpo", reassina o mesmo evento com um horário novo, como uma fonte faz
     * quando não recebeu a resposta e manda de novo.
     */
    public function assinar(Request $request): JsonResponse
    {
        $segredo = config()->string('webhooks.fontes.'.self::FONTE, '');
        if ($segredo === '') {
            return response()->json(['erro' => 'Configure WEBHOOK_SEGREDO no .env.'], 503);
        }

        $request->validate(['corpo' => ['nullable', 'string', 'max:4000', 'json']]);
        $corpo = $request->filled('corpo') ? $request->string('corpo')->toString() : json_encode([
            'id' => 'evt_'.Str::lower(Str::random(12)),
            'tipo' => 'pedido.pago',
            'criado_em' => now()->toIso8601String(),
            'dados' => ['pedido' => random_int(1000, 9999), 'valor' => '189.90', 'moeda' => 'BRL'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $assinatura = Assinatura::gerar($segredo, now()->getTimestamp(), $corpo);
        $url = url('/api/entrada/'.self::FONTE);

        return response()->json([
            'url' => $url,
            'corpo' => $corpo,
            'assinatura' => $assinatura,
            'curl' => "curl -i -X POST {$url} \\\n"
                ."  -H 'Content-Type: application/json' \\\n"
                ."  -H '".Assinatura::CABECALHO.": {$assinatura}' \\\n"
                ."  --data-raw '".str_replace("'", "'\\''", $corpo)."'",
        ]);
    }

    public function salvarDestinoTeste(Request $request): JsonResponse
    {
        $request->validate([
            'taxa_falha' => ['sometimes', 'integer', 'between:0,100'],
            'latencia_ms' => ['sometimes', 'integer', 'between:0,5000'],
            'falha' => ['sometimes', 'integer', 'in:500,503,400,422'],
            'fora_do_ar' => ['sometimes', 'boolean'],
        ]);

        $mudancas = [];
        if ($request->has('taxa_falha')) {
            $mudancas['taxa_falha'] = $request->integer('taxa_falha');
        }
        if ($request->has('latencia_ms')) {
            $mudancas['latencia_ms'] = $request->integer('latencia_ms');
        }
        if ($request->has('falha')) {
            $mudancas['falha'] = $request->integer('falha');
        }
        if ($request->has('fora_do_ar')) {
            $mudancas['fora_do_ar'] = $request->boolean('fora_do_ar');
        }

        return response()->json(DestinoTeste::salvar($mudancas));
    }

    public function reenviar(Entrega $entrega): JsonResponse
    {
        if (! $entrega->reenviar()) {
            return response()->json(['erro' => 'Essa entrega não está na fila de mortas.'], 409);
        }

        return response()->json(['status' => StatusEntrega::Aguardando->value], 202);
    }
}
