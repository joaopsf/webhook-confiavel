<?php

use App\Jobs\EntregarEvento;
use App\Models\Entrega;
use App\Webhooks\StatusEntrega;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const URL_MORTAS = 'https://destino.exemplo/mortas';

function entregaMorta(): Entrega
{
    criarDestino(URL_MORTAS);
    Queue::fake();
    postarEvento(corpoEvento('evt_morto'))->assertStatus(202);

    $entrega = Entrega::query()->sole();
    $entrega->update(['status' => StatusEntrega::Morta, 'tentativas' => 6, 'tentativas_na_rodada' => 6, 'motivo' => 'Desistiu']);

    return $entrega;
}

it('reenviar tira da fila de mortas e começa uma rodada nova', function () {
    $entrega = entregaMorta();

    $this->postJson("/painel/entregas/{$entrega->id}/reenviar")->assertStatus(202);

    $entrega->refresh();
    expect($entrega->status)->toBe(StatusEntrega::Aguardando)
        ->and($entrega->tentativas_na_rodada)->toBe(0)
        ->and($entrega->motivo)->toBeNull();
    // O número continua de onde parou, então o histórico não tem dois "#1".
    Queue::assertPushed(EntregarEvento::class, fn (EntregarEvento $job) => $job->numero === 7);
});

it('dois cliques em reenviar criam uma rodada só', function () {
    $entrega = entregaMorta();
    Queue::fake();

    $this->postJson("/painel/entregas/{$entrega->id}/reenviar")->assertStatus(202);
    $this->postJson("/painel/entregas/{$entrega->id}/reenviar")->assertStatus(409);

    Queue::assertPushed(EntregarEvento::class, 1);
});

it('não reenvia o que não está morto', function () {
    $entrega = entregaMorta();
    $entrega->update(['status' => StatusEntrega::Entregue]);
    Queue::fake();

    $this->postJson("/painel/entregas/{$entrega->id}/reenviar")->assertStatus(409);
    Queue::assertNothingPushed();
});

it('ciclo completo: destino cai, entrega morre, destino volta, reenvio entrega', function () {
    config(['queue.default' => 'sync', 'webhooks.repasse.tentativas_maximas' => 3]);
    backoffSemSorte();
    criarDestino(URL_MORTAS);
    Http::fakeSequence(URL_MORTAS)
        ->push('fora', 503)
        ->push('fora', 503)
        ->push('fora', 503)
        ->push('{"ok":true}', 200);

    // Com fila sync os reenvios rodam em sequência, sem esperar o delay.
    postarEvento(corpoEvento('evt_ciclo'))->assertStatus(202);

    $entrega = Entrega::query()->sole();
    expect($entrega->status)->toBe(StatusEntrega::Morta)
        ->and($entrega->tentativas)->toBe(3);

    $this->postJson("/painel/entregas/{$entrega->id}/reenviar")->assertStatus(202);

    $entrega->refresh();
    expect($entrega->status)->toBe(StatusEntrega::Entregue)
        ->and($entrega->historico()->pluck('status_http', 'numero')->all())->toBe([1 => 503, 2 => 503, 3 => 503, 4 => 200]);
});
