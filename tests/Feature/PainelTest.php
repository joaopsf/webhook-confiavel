<?php

use App\Jobs\EntregarEvento;
use App\Models\Entrega;
use App\Webhooks\DestinoTeste;
use Illuminate\Support\Facades\Queue;

it('o painel mostra o guia, o link do autor e o curl com a URL de entrada', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('Teste em 1 minuto')
        ->assertSee('https://joaopaulo.omniahub.com.br', false)
        ->assertSee(url('/api/entrada/demo'))
        ->assertSee('X-Assinatura');
});

it('o evento que o painel assina é aceito pela entrada, e reassinar o mesmo dá duplicado', function () {
    Queue::fake();
    criarDestino();

    $assinado = $this->postJson('/painel/assinar')->assertOk()->json();
    expect($assinado['curl'])->toContain('X-Assinatura: '.$assinado['assinatura']);

    postarEvento($assinado['corpo'], $assinado['assinatura'])->assertStatus(202);

    $this->travel(5)->seconds();
    $denovo = $this->postJson('/painel/assinar', ['corpo' => $assinado['corpo']])->json();
    expect($denovo['assinatura'])->not->toBe($assinado['assinatura']);

    postarEvento($denovo['corpo'], $denovo['assinatura'])->assertStatus(200)->assertJson(['duplicado' => true]);
    Queue::assertPushed(EntregarEvento::class, 1);
});

it('o estado traz as entregas com a linha do tempo e a contagem por status', function () {
    Queue::fake();
    criarDestino();
    postarEvento(corpoEvento('evt_painel'))->assertStatus(202);
    Entrega::query()->sole()->historico()->create([
        'numero' => 1, 'resultado' => 'temporaria', 'status_http' => 503, 'duracao_ms' => 12,
        'trecho_resposta' => 'fora', 'espera_segundos' => 2, 'feita_em' => now(),
    ]);

    $this->getJson('/painel/estado')
        ->assertOk()
        ->assertJsonPath('eventos', 1)
        ->assertJsonPath('contagem.aguardando', 1)
        ->assertJsonPath('entregas.0.evento', 'evt_painel')
        ->assertJsonPath('entregas.0.historico.0.status_http', 503)
        ->assertJsonPath('entregas.0.historico.0.espera', 2);
});

it('o painel muda o destino de teste e o destino obedece', function () {
    $this->postJson('/painel/destino-teste', ['fora_do_ar' => true, 'latencia_ms' => 0])
        ->assertOk()
        ->assertJson(['fora_do_ar' => true]);

    $this->postJson('/destino-teste', [], ['X-Evento-Id' => 'evt_1'])->assertStatus(503);

    $this->postJson('/painel/destino-teste', ['fora_do_ar' => false, 'taxa_falha' => 0]);
    $this->postJson('/destino-teste', [], ['X-Evento-Id' => 'evt_1'])->assertOk()->assertJson(['recebido' => 'evt_1']);

    expect(DestinoTeste::config()['taxa_falha'])->toBe(0);
});

it('recusa configuração fora da faixa', function (array $dados) {
    $this->postJson('/painel/destino-teste', $dados)->assertStatus(422);
})->with([
    'taxa acima de 100' => [['taxa_falha' => 150]],
    'latência negativa' => [['latencia_ms' => -1]],
    'código de falha inventado' => [['falha' => 418]],
]);
