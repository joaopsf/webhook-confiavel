<?php

namespace App\Webhooks;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * O destino embutido em /destino-teste. Ele finge ser o sistema de outra pessoa:
 * demora, falha de vez em quando ou cai de vez, conforme o painel mandar.
 *
 * A configuração fica no cache (driver database), então vale pro servidor web
 * e pro worker da fila ao mesmo tempo.
 */
final class DestinoTeste
{
    private const CHAVE = 'destino-teste';

    /** @var Closure(int, int): int */
    private Closure $sorteio;

    /** @param  (Closure(int, int): int)|null  $sorteio */
    public function __construct(?Closure $sorteio = null)
    {
        $this->sorteio = $sorteio ?? static fn (int $min, int $max): int => random_int($min, $max);
    }

    /**
     * @return array{taxa_falha: int, latencia_ms: int, falha: int, fora_do_ar: bool}
     */
    public static function config(): array
    {
        $salva = Cache::get(self::CHAVE);
        $salva = is_array($salva) ? $salva : [];

        // O cache pode ter qualquer coisa (versão antiga, limpeza pela metade): confere tipo a tipo.
        return [
            'taxa_falha' => is_int($salva['taxa_falha'] ?? null) ? $salva['taxa_falha'] : 30,
            'latencia_ms' => is_int($salva['latencia_ms'] ?? null) ? $salva['latencia_ms'] : 300,
            'falha' => is_int($salva['falha'] ?? null) ? $salva['falha'] : 503,
            'fora_do_ar' => is_bool($salva['fora_do_ar'] ?? null) ? $salva['fora_do_ar'] : false,
        ];
    }

    /**
     * @param  array{taxa_falha?: int, latencia_ms?: int, falha?: int, fora_do_ar?: bool}  $mudancas
     * @return array{taxa_falha: int, latencia_ms: int, falha: int, fora_do_ar: bool}
     */
    public static function salvar(array $mudancas): array
    {
        $nova = array_merge(self::config(), $mudancas);
        Cache::forever(self::CHAVE, $nova);

        return $nova;
    }

    /**
     * Decide a resposta de uma chamada.
     *
     * @param  array{taxa_falha: int, latencia_ms: int, falha: int, fora_do_ar: bool}  $config
     * @return array{status: int, corpo: array<string, string>}
     */
    public function responder(array $config, ?string $eventoId): array
    {
        if ($config['fora_do_ar']) {
            return ['status' => 503, 'corpo' => ['erro' => 'Destino fora do ar (derrubado pelo painel).']];
        }

        if (($this->sorteio)(1, 100) <= $config['taxa_falha']) {
            return $config['falha'] >= 500
                ? ['status' => $config['falha'], 'corpo' => ['erro' => 'Falha passageira sorteada pelo painel.']]
                : ['status' => $config['falha'], 'corpo' => ['erro' => 'Pedido recusado (sorteado pelo painel).']];
        }

        return ['status' => 200, 'corpo' => ['recebido' => $eventoId ?? 'sem id']];
    }
}
