<?php

use App\Jobs\EntregarEvento;
use App\Models\Entrega;
use App\Models\Evento;
use App\Webhooks\StatusEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('destravar repõe na fila a entrega que ficou parada sem job', function () {
    Queue::fake();
    criarDestino();
    postarEvento(corpoEvento('evt_travado'))->assertStatus(202);
    Queue::fake(); // zera o que a entrada pôs na fila

    // O worker pegou a tentativa 1 e morreu antes de registrar.
    $entrega = Entrega::query()->sole();
    $entrega->update(['tentativas' => 1, 'proxima_tentativa_em' => null]);
    $this->travel(15)->minutes();

    $this->artisan('webhooks:destravar')->assertSuccessful();

    Queue::assertPushed(EntregarEvento::class, fn (EntregarEvento $job) => $job->numero === 2);
});

it('destravar não mexe em entrega que só está esperando o backoff', function () {
    Queue::fake();
    criarDestino();
    postarEvento(corpoEvento('evt_esperando'))->assertStatus(202);
    Queue::fake();
    Entrega::query()->sole()->update(['tentativas' => 1, 'proxima_tentativa_em' => now()->addSeconds(30)]);

    $this->artisan('webhooks:destravar')->assertSuccessful();

    Queue::assertNothingPushed();
});

it('fila:rodar esvazia a fila database e sai quando não há mais nada pra fazer', function () {
    config(['queue.default' => 'database']);
    Http::fake(['*' => Http::response('ok', 200)]);
    criarDestino();

    postarEvento(corpoEvento('evt_fila'))->assertStatus(202);
    expect(DB::table('jobs')->count())->toBe(1);

    $inicio = microtime(true);
    $this->artisan('fila:rodar', ['--segundos' => 20])->assertSuccessful();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(Entrega::query()->sole()->status)->toBe(StatusEntrega::Entregue)
        // Fila vazia e nada agendado: não fica os 20s parado.
        ->and(microtime(true) - $inicio)->toBeLessThan(10);
});

it('eventos velhos são apagados junto com entregas e tentativas', function () {
    Queue::fake();
    criarDestino();
    postarEvento(corpoEvento('evt_velho'))->assertStatus(202);
    $this->travel(49)->hours();
    postarEvento(corpoEvento('evt_novo'))->assertStatus(202);

    $this->artisan('model:prune', ['--model' => [Evento::class]])->assertSuccessful();

    expect(Evento::query()->pluck('id_externo')->all())->toBe(['evt_novo'])
        ->and(Entrega::query()->count())->toBe(1);
});
