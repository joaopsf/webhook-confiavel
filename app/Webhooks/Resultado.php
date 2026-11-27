<?php

namespace App\Webhooks;

enum Resultado: string
{
    case Sucesso = 'sucesso';
    // Pode dar certo se tentar de novo: 5xx, timeout, conexão recusada, 429.
    case Temporaria = 'temporaria';
    // Tentar de novo não muda nada: o destino recusou o pedido em si.
    case Definitiva = 'definitiva';

    /**
     * Decide pelo status HTTP. null quer dizer que nem houve resposta (timeout ou conexão).
     *
     * 408 e 429 são 4xx mas não são culpa do pedido: o destino está ocupado ou demorou.
     * 3xx é definitivo porque o repasse não segue redirecionamento (seguir abriria brecha
     * pra mandar o evento pra um lugar que ninguém cadastrou).
     */
    public static function doStatus(?int $status): self
    {
        return match (true) {
            $status === null => self::Temporaria,
            $status >= 200 && $status < 300 => self::Sucesso,
            $status === 408, $status === 429 => self::Temporaria,
            $status >= 500 => self::Temporaria,
            default => self::Definitiva,
        };
    }
}
