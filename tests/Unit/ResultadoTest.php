<?php

use App\Webhooks\Resultado;

it('classifica a resposta do destino', function (?int $status, Resultado $esperado) {
    expect(Resultado::doStatus($status))->toBe($esperado);
})->with([
    '200' => [200, Resultado::Sucesso],
    '204' => [204, Resultado::Sucesso],
    'sem resposta (timeout)' => [null, Resultado::Temporaria],
    '500' => [500, Resultado::Temporaria],
    '503' => [503, Resultado::Temporaria],
    '408 é demora, não erro do pedido' => [408, Resultado::Temporaria],
    '429 é pedido pra ir mais devagar' => [429, Resultado::Temporaria],
    '400' => [400, Resultado::Definitiva],
    '401' => [401, Resultado::Definitiva],
    '404' => [404, Resultado::Definitiva],
    '422' => [422, Resultado::Definitiva],
    '301 não é seguido' => [301, Resultado::Definitiva],
]);
