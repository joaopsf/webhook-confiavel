<?php

use App\Models\Destino;
use App\Webhooks\Assinatura;
use App\Webhooks\Backoff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

const SEGREDO_TESTE = 'segredo-so-dos-testes';

function assinar(string $corpo, ?int $timestamp = null, string $segredo = SEGREDO_TESTE): string
{
    return Assinatura::gerar($segredo, $timestamp ?? now()->getTimestamp(), $corpo);
}

/** Manda um corpo cru pra entrada, como uma fonte faria. Assinatura null = assina certo. */
function postarEvento(string $corpo, ?string $assinatura = null, string $fonte = 'demo'): TestResponse
{
    $servidor = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($assinatura !== '') {
        $servidor['HTTP_X_ASSINATURA'] = $assinatura ?? assinar($corpo);
    }

    return test()->call('POST', "/api/entrada/{$fonte}", [], [], [], $servidor, $corpo);
}

/** @param  array<string, mixed>  $extra */
function corpoEvento(string $id = 'evt_1', array $extra = []): string
{
    return json_encode(['id' => $id, 'tipo' => 'pedido.pago'] + $extra, JSON_THROW_ON_ERROR);
}

function criarDestino(string $url = 'https://destino.exemplo/webhook', bool $ativo = true): Destino
{
    return Destino::query()->create(['nome' => 'Destino', 'url' => $url, 'fonte' => '*', 'ativo' => $ativo]);
}

/** Backoff sem sorteio (fator 1), pra que o teste saiba a espera exata. */
function backoffSemSorte(): void
{
    app()->instance(Backoff::class, new Backoff(base: 2, teto: 60, sorteio: fn (): float => 1.0));
}
