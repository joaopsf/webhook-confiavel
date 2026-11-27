<?php

namespace App\Jobs;

use App\Models\Entrega;
use App\Models\Tentativa;
use App\Webhooks\Backoff;
use App\Webhooks\Resultado;
use App\Webhooks\StatusEntrega;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Faz UMA tentativa de entregar um evento a um destino.
 *
 * O reenvio é nosso, não do Laravel ($tries = 1): cada tentativa vira um job novo com
 * delay. Assim o histórico fica no banco (status, tempo, trecho da resposta), o jitter é
 * sorteado na hora e 4xx pode parar na primeira, coisa que o retry da fila não distingue.
 *
 * O número da tentativa vai no job. Se dois jobs com o mesmo número existirem (reenvio
 * clicado duas vezes, job reposto pelo destravar), só o primeiro passa pelo "pegar a vez".
 */
class EntregarEvento implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(
        public readonly int $entregaId,
        public readonly int $numero,
    ) {}

    public function handle(Backoff $backoff): void
    {
        if (! $this->pegarAVez()) {
            return;
        }

        $entrega = Entrega::query()->with(['evento', 'destino'])->find($this->entregaId);
        if ($entrega === null) {
            return;
        }

        $envio = $this->enviar($entrega);
        $resultado = $envio['status'] === null ? Resultado::Temporaria : Resultado::doStatus($envio['status']);
        $maximo = config()->integer('webhooks.repasse.tentativas_maximas');
        $espera = null;

        if ($resultado === Resultado::Sucesso) {
            $entrega->fill([
                'status' => StatusEntrega::Entregue,
                'entregue_em' => now(),
                'motivo' => null,
            ]);
        } elseif ($resultado === Resultado::Definitiva) {
            $entrega->fill([
                'status' => StatusEntrega::Morta,
                'motivo' => "O destino recusou com {$envio['status']}. Repetir o mesmo pedido não muda a resposta.",
            ]);
        } elseif ($entrega->tentativas_na_rodada >= $maximo) {
            $entrega->fill([
                'status' => StatusEntrega::Morta,
                'motivo' => "Desistiu depois de {$entrega->tentativas_na_rodada} tentativas. Último erro: ".$this->descrever($envio).'.',
            ]);
        } else {
            $espera = $backoff->espera($entrega->tentativas_na_rodada);
            if ($envio['retry_after'] !== null) {
                // 429 com Retry-After: respeita o que o destino pediu, até 1 hora.
                $espera = max($espera, min($envio['retry_after'], 3600));
            }
            $entrega->fill([
                'proxima_tentativa_em' => now()->addSeconds($espera),
                'motivo' => $this->descrever($envio),
            ]);
        }

        DB::transaction(function () use ($entrega, $envio, $resultado, $espera): void {
            Tentativa::create([
                'entrega_id' => $entrega->id,
                'numero' => $this->numero,
                'resultado' => $resultado,
                'status_http' => $envio['status'],
                'duracao_ms' => $envio['duracao_ms'],
                'erro' => $envio['erro'],
                'trecho_resposta' => $envio['trecho'],
                'espera_segundos' => $espera,
                'feita_em' => now(),
            ]);
            $entrega->save();

            if ($espera !== null) {
                self::dispatch($entrega->id, $this->numero + 1)->delay($espera)->afterCommit();
            }
        });
    }

    /**
     * Marca a tentativa como "em andamento" num UPDATE com condição. Se outro job já
     * pegou este número, ou a entrega não está mais aguardando, o UPDATE não acha a linha.
     */
    private function pegarAVez(): bool
    {
        return Entrega::query()
            ->whereKey($this->entregaId)
            ->where('status', StatusEntrega::Aguardando)
            ->where('tentativas', $this->numero - 1)
            ->update([
                'tentativas' => $this->numero,
                'tentativas_na_rodada' => DB::raw('tentativas_na_rodada + 1'),
                'proxima_tentativa_em' => null,
                'updated_at' => now(),
            ]) === 1;
    }

    /**
     * @return array{status: int|null, duracao_ms: int, erro: string|null, trecho: string|null, retry_after: int|null}
     */
    private function enviar(Entrega $entrega): array
    {
        $timeout = config()->integer('webhooks.repasse.timeout_segundos');
        $inicio = hrtime(true);
        $status = null;
        $erro = null;
        $trecho = null;
        $retryAfter = null;

        try {
            $resposta = Http::timeout($timeout)
                ->connectTimeout($timeout)
                // Seguir redirecionamento mandaria o evento pra uma URL que ninguém cadastrou.
                ->withoutRedirecting()
                ->withHeaders([
                    'User-Agent' => 'webhook-confiavel/1.0',
                    'X-Evento-Id' => $entrega->evento->id_externo,
                    'X-Fonte' => $entrega->evento->fonte,
                    'X-Tentativa' => (string) $this->numero,
                ])
                ->withBody($entrega->evento->payload, 'application/json')
                ->post($entrega->destino->url);

            $status = $resposta->status();
            $trecho = mb_substr($resposta->body(), 0, config()->integer('webhooks.repasse.trecho_resposta'));
            $cabecalho = $resposta->header('Retry-After');
            if ($status === 429 && ctype_digit($cabecalho)) {
                $retryAfter = (int) $cabecalho;
            }
        } catch (ConnectionException $e) {
            $erro = str_contains(strtolower($e->getMessage()), 'timed out')
                ? "Sem resposta em {$timeout}s (timeout)"
                : 'Não conectou no destino';
        }

        return [
            'status' => $status,
            'duracao_ms' => (int) round((hrtime(true) - $inicio) / 1_000_000),
            'erro' => $erro,
            'trecho' => $trecho === '' ? null : $trecho,
            'retry_after' => $retryAfter,
        ];
    }

    /** @param  array{status: int|null, erro: string|null}  $envio */
    private function descrever(array $envio): string
    {
        return $envio['erro'] ?? "HTTP {$envio['status']}";
    }
}
