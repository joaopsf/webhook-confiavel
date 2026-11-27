<?php

use App\Jobs\EntregarEvento;
use App\Models\Entrega;
use App\Models\Evento;
use App\Webhooks\Backoff;
use App\Webhooks\Resultado;
use App\Webhooks\StatusEntrega;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const URL_DESTINO = 'https://destino.exemplo/webhook';

beforeEach(function () {
    Queue::fake();
    backoffSemSorte();
});

function novaEntrega(string $corpo = '{"id":"evt_1"}'): Entrega
{
    $destino = criarDestino(URL_DESTINO);
    $evento = Evento::query()->create([
        'fonte' => 'demo', 'id_externo' => 'evt_1', 'payload' => $corpo, 'cabecalhos' => [], 'recebido_em' => now(),
    ]);

    return Entrega::query()->create(['evento_id' => $evento->id, 'destino_id' => $destino->id]);
}

function rodar(Entrega $entrega, int $numero): Entrega
{
    (new EntregarEvento($entrega->id, $numero))->handle(app(Backoff::class));

    return $entrega->fresh() ?? throw new RuntimeException('entrega sumiu');
}

it('entrega com 2xx: marca entregue e registra status, tempo e trecho da resposta', function () {
    Http::fake([URL_DESTINO => Http::response(['ok' => true, 'eco' => str_repeat('x', 1000)], 200)]);
    $entrega = novaEntrega('{"id":"evt_1","valor":10}');

    $entrega = rodar($entrega, 1);

    expect($entrega->status)->toBe(StatusEntrega::Entregue)
        ->and($entrega->entregue_em)->not->toBeNull();

    $tentativa = $entrega->historico()->sole();
    expect($tentativa->resultado)->toBe(Resultado::Sucesso)
        ->and($tentativa->status_http)->toBe(200)
        ->and($tentativa->duracao_ms)->toBeGreaterThanOrEqual(0)
        // Guarda só um trecho: a resposta do destino pode ser enorme.
        ->and(mb_strlen((string) $tentativa->trecho_resposta))->toBe(300);

    // Repassa o corpo cru e se identifica nos cabeçalhos.
    Http::assertSent(fn (Request $r) => $r->body() === '{"id":"evt_1","valor":10}'
        && $r->header('X-Evento-Id')[0] === 'evt_1'
        && $r->header('X-Tentativa')[0] === '1');
    Queue::assertNothingPushed();
});

it('5xx agenda nova tentativa com a espera do backoff', function () {
    Http::fake([URL_DESTINO => Http::response('fora', 503)]);
    $this->freezeSecond();

    $entrega = rodar(novaEntrega(), 1);

    expect($entrega->status)->toBe(StatusEntrega::Aguardando)
        ->and($entrega->tentativas)->toBe(1)
        ->and($entrega->proxima_tentativa_em?->equalTo(now()->addSeconds(2)))->toBeTrue()
        ->and($entrega->historico()->sole()->espera_segundos)->toBe(2);

    Queue::assertPushed(EntregarEvento::class, fn (EntregarEvento $job) => $job->numero === 2 && $job->delay === 2);
});

it('a espera cresce a cada falha seguida: 2s, 4s, 8s', function () {
    Http::fake([URL_DESTINO => Http::response('fora', 500)]);
    $entrega = novaEntrega();

    foreach ([1, 2, 3] as $numero) {
        $entrega = rodar($entrega, $numero);
    }

    expect($entrega->historico()->pluck('espera_segundos')->all())->toBe([2, 4, 8]);
});

it('4xx é definitivo: vai pra fila de mortas na primeira tentativa', function () {
    Http::fake([URL_DESTINO => Http::response(['erro' => 'campo valor inválido'], 422)]);

    $entrega = rodar(novaEntrega(), 1);

    expect($entrega->status)->toBe(StatusEntrega::Morta)
        ->and($entrega->motivo)->toContain('422')
        ->and($entrega->historico()->sole()->resultado)->toBe(Resultado::Definitiva);
    Queue::assertNothingPushed();
});

it('timeout conta como falha passageira e tenta de novo', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 3001 milliseconds'));

    $entrega = rodar(novaEntrega(), 1);

    $tentativa = $entrega->historico()->sole();
    expect($entrega->status)->toBe(StatusEntrega::Aguardando)
        ->and($tentativa->status_http)->toBeNull()
        ->and($tentativa->erro)->toContain('timeout')
        ->and($tentativa->resultado)->toBe(Resultado::Temporaria);
    Queue::assertPushed(EntregarEvento::class, 1);
});

it('429 respeita o Retry-After do destino', function () {
    Http::fake([URL_DESTINO => Http::response('calma', 429, ['Retry-After' => '45'])]);

    rodar(novaEntrega(), 1);

    Queue::assertPushed(EntregarEvento::class, fn (EntregarEvento $job) => $job->delay === 45);
});

it('depois do limite de tentativas vai pra fila de mortas', function () {
    config(['webhooks.repasse.tentativas_maximas' => 3]);
    Http::fake([URL_DESTINO => Http::response('fora', 503)]);
    $entrega = novaEntrega();

    foreach ([1, 2, 3] as $numero) {
        $entrega = rodar($entrega, $numero);
    }

    expect($entrega->status)->toBe(StatusEntrega::Morta)
        ->and($entrega->motivo)->toContain('3 tentativas')
        ->and($entrega->historico()->count())->toBe(3)
        // A última não agenda espera: não vai ter próxima.
        ->and($entrega->historico()->pluck('espera_segundos')->all())->toBe([2, 4, null]);
    Queue::assertPushed(EntregarEvento::class, 2);
});

it('job repetido com o mesmo número não entrega duas vezes', function () {
    Http::fake([URL_DESTINO => Http::response('ok', 200)]);
    $entrega = novaEntrega();

    rodar($entrega, 1);
    rodar($entrega, 1);

    Http::assertSentCount(1);
    expect($entrega->historico()->count())->toBe(1);
});

it('job atrasado de uma entrega já entregue não faz nada', function () {
    Http::fake([URL_DESTINO => Http::response('ok', 200)]);
    $entrega = novaEntrega();
    $entrega->update(['status' => StatusEntrega::Entregue, 'tentativas' => 1]);

    rodar($entrega, 2);

    Http::assertNothingSent();
});

it('não segue redirecionamento', function () {
    Http::fake([URL_DESTINO => Http::response('', 302, ['Location' => 'http://169.254.169.254/'])]);

    $entrega = rodar(novaEntrega(), 1);

    Http::assertSentCount(1);
    expect($entrega->status)->toBe(StatusEntrega::Morta);
});
