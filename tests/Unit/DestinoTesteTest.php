<?php

use App\Webhooks\DestinoTeste;

function configDestino(array $mudancas = []): array
{
    return array_merge(['taxa_falha' => 0, 'latencia_ms' => 0, 'falha' => 503, 'fora_do_ar' => false], $mudancas);
}

it('derrubado responde 503 sempre, mesmo com taxa de falha zero', function () {
    $destino = new DestinoTeste(fn (): int => 100);

    expect($destino->responder(configDestino(['fora_do_ar' => true]), 'evt_1')['status'])->toBe(503);
});

it('falha quando o sorteio cai dentro da taxa', function () {
    $config = configDestino(['taxa_falha' => 30, 'falha' => 422]);

    expect((new DestinoTeste(fn (): int => 30))->responder($config, 'evt_1')['status'])->toBe(422)
        ->and((new DestinoTeste(fn (): int => 31))->responder($config, 'evt_1')['status'])->toBe(200);
});

it('com taxa zero sempre entrega e devolve o id recebido', function () {
    $resposta = (new DestinoTeste(fn (): int => 1))->responder(configDestino(), 'evt_9');

    expect($resposta)->toBe(['status' => 200, 'corpo' => ['recebido' => 'evt_9']]);
});
