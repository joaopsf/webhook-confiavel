<?php

namespace App\Webhooks;

use Closure;

/**
 * Espera crescente com jitter: base * 2^(n-1), com teto, sorteada entre 50% e 100% do valor.
 *
 * Sem o sorteio, mil entregas que falharam juntas (o destino caiu) voltariam todas no mesmo
 * segundo e derrubariam o destino de novo quando ele voltasse.
 * O sorteio é injetado pra que o teste não dependa de sorte.
 */
final class Backoff
{
    /** @var Closure(): float */
    private Closure $sorteio;

    /**
     * @param  (Closure(): float)|null  $sorteio  devolve um número entre 0 e 1
     */
    public function __construct(
        private readonly int $base,
        private readonly int $teto,
        ?Closure $sorteio = null,
    ) {
        $this->sorteio = $sorteio ?? static fn (): float => mt_rand() / mt_getrandmax();
    }

    public static function daConfig(): self
    {
        return new self(
            base: config()->integer('webhooks.repasse.backoff_base_segundos'),
            teto: config()->integer('webhooks.repasse.backoff_teto_segundos'),
        );
    }

    /** Espera máxima (sem jitter) depois da tentativa número $tentativa, a partir de 1. */
    public function teto(int $tentativa): int
    {
        $expoente = min(max($tentativa, 1) - 1, 30);

        return min($this->teto, $this->base * (2 ** $expoente));
    }

    /** Segundos até a próxima tentativa, já com o sorteio. Nunca menos de 1. */
    public function espera(int $tentativa): int
    {
        $teto = $this->teto($tentativa);
        $fator = 0.5 + 0.5 * min(max(($this->sorteio)(), 0.0), 1.0);

        return max(1, (int) round($teto * $fator));
    }
}
