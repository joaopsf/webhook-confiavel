<?php

use App\Webhooks\Backoff;

it('dobra a espera a cada tentativa até o teto', function () {
    $backoff = new Backoff(base: 2, teto: 60, sorteio: fn (): float => 1.0);

    $esperas = array_map(fn (int $n): int => $backoff->espera($n), range(1, 7));

    expect($esperas)->toBe([2, 4, 8, 16, 32, 60, 60]);
});

it('com o menor sorteio espera metade do valor, nunca menos de 1s', function () {
    $backoff = new Backoff(base: 2, teto: 60, sorteio: fn (): float => 0.0);

    expect($backoff->espera(1))->toBe(1)
        ->and($backoff->espera(3))->toBe(4)
        ->and($backoff->espera(10))->toBe(30);
});

it('o jitter espalha as esperas entre 50% e 100% do teto', function () {
    $backoff = new Backoff(base: 2, teto: 60);

    $esperas = array_map(fn (): int => $backoff->espera(5), range(1, 300));

    // Teto da 5ª tentativa: 2 * 2^4 = 32s.
    expect(min($esperas))->toBeGreaterThanOrEqual(16)
        ->and(max($esperas))->toBeLessThanOrEqual(32)
        // Se não houvesse sorteio, todas as entregas que falharam juntas voltariam juntas.
        ->and(count(array_unique($esperas)))->toBeGreaterThan(5);
});

it('não estoura com número de tentativa grande', function () {
    $backoff = new Backoff(base: 2, teto: 60, sorteio: fn (): float => 1.0);

    expect($backoff->teto(500))->toBe(60)
        ->and($backoff->teto(0))->toBe(2);
});
