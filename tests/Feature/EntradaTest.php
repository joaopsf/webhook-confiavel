<?php

use App\Jobs\EntregarEvento;
use App\Models\Entrega;
use App\Models\Evento;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
});

it('aceita evento assinado: guarda o corpo cru, cria a entrega e responde 202', function () {
    $destino = criarDestino();
    // Espaços e ordem de chaves de propósito: tem que ser guardado byte a byte, sem re-encode.
    $corpo = '{ "tipo": "pedido.pago",  "id": "evt_abc", "valor": 10.50 }';

    postarEvento($corpo)
        ->assertStatus(202)
        ->assertJson(['recebido' => true, 'id' => 'evt_abc', 'entregas' => 1]);

    $evento = Evento::query()->sole();
    expect($evento->payload)->toBe($corpo)
        ->and($evento->tipo)->toBe('pedido.pago')
        ->and($evento->cabecalhos)->toHaveKey('x-assinatura');

    $entrega = Entrega::query()->sole();
    expect($entrega->destino_id)->toBe($destino->id)
        ->and($entrega->tentativas)->toBe(0);

    // O repasse não acontece na requisição: vai pra fila.
    Queue::assertPushed(EntregarEvento::class, fn (EntregarEvento $job) => $job->entregaId === $entrega->id && $job->numero === 1);
});

it('mesmo evento duas vezes: a segunda responde 200 duplicado e não cria nada', function () {
    criarDestino();
    $corpo = corpoEvento('evt_repetido');

    postarEvento($corpo)->assertStatus(202);
    $this->travel(30)->seconds();
    // A fonte reenvia com assinatura nova (outro timestamp), como faria de verdade.
    postarEvento($corpo, assinar($corpo))
        ->assertStatus(200)
        ->assertJson(['duplicado' => true, 'id' => 'evt_repetido']);

    expect(Evento::query()->count())->toBe(1)
        ->and(Entrega::query()->count())->toBe(1);
    Queue::assertPushed(EntregarEvento::class, 1);
});

it('a idempotência é pelo id, mesmo que o corpo venha diferente', function () {
    criarDestino();

    postarEvento(corpoEvento('evt_x', ['valor' => 1]))->assertStatus(202);
    postarEvento(corpoEvento('evt_x', ['valor' => 999]))->assertStatus(200)->assertJson(['duplicado' => true]);

    expect(json_decode(Evento::query()->sole()->payload, true)['valor'])->toBe(1);
});

it('o mesmo id em fontes diferentes são eventos diferentes', function () {
    config(['webhooks.fontes.outra' => SEGREDO_TESTE]);
    criarDestino();

    postarEvento(corpoEvento('evt_1'))->assertStatus(202);
    postarEvento(corpoEvento('evt_1'), fonte: 'outra')->assertStatus(202);

    expect(Evento::query()->count())->toBe(2);
});

it('recusa assinatura inválida sem gravar nada', function () {
    criarDestino();
    $corpo = corpoEvento();

    postarEvento($corpo, assinar($corpo, segredo: 'segredo-errado'))
        ->assertStatus(401)
        ->assertJson(['motivo' => 'invalida']);

    expect(Evento::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('recusa sem cabeçalho de assinatura', function () {
    postarEvento(corpoEvento(), '')->assertStatus(401)->assertJson(['motivo' => 'ausente']);
});

it('recusa replay: assinatura certa de 10 minutos atrás', function () {
    $corpo = corpoEvento();

    postarEvento($corpo, assinar($corpo, now()->subMinutes(10)->getTimestamp()))
        ->assertStatus(401)
        ->assertJson(['motivo' => 'fora_do_prazo']);

    expect(Evento::query()->count())->toBe(0);
});

it('fonte desconhecida dá 404', function () {
    postarEvento(corpoEvento(), fonte: 'ninguem')->assertStatus(404);
});

it('sem segredo configurado recusa tudo com 503, em vez de aceitar sem conferir', function () {
    config(['webhooks.fontes.demo' => '']);
    $corpo = corpoEvento();

    postarEvento($corpo, assinar($corpo, segredo: ''))->assertStatus(503);
    expect(Evento::query()->count())->toBe(0);
});

it('corpo assinado mas sem id dá 422', function (string $corpo) {
    postarEvento($corpo)->assertStatus(422);
})->with([
    'não é JSON' => ['isso não é json'],
    'sem id' => ['{"tipo":"x"}'],
    'id numérico' => ['{"id":123}'],
]);

it('corpo grande demais dá 413 antes de conferir a assinatura', function () {
    config(['webhooks.tamanho_maximo_bytes' => 100]);
    $corpo = corpoEvento('evt_grande', ['lixo' => str_repeat('a', 200)]);

    postarEvento($corpo)->assertStatus(413);
});

it('destino inativo não recebe entrega', function () {
    criarDestino(ativo: false);

    postarEvento(corpoEvento())->assertStatus(202)->assertJson(['entregas' => 0]);
    Queue::assertNothingPushed();
});
