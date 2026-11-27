<?php

namespace App\Webhooks;

/**
 * Assinatura no formato "t=<unix>,v1=<hex>" (o mesmo desenho do Stripe).
 *
 * O HMAC cobre "<timestamp>.<corpo cru>". Pôr o timestamp dentro do que é assinado
 * impede que alguém pegue uma requisição antiga, troque só o t= e reenvie.
 * Aceita mais de um v1 no cabeçalho pra permitir troca de segredo sem janela de erro.
 */
final class Assinatura
{
    public const CABECALHO = 'X-Assinatura';

    public static function gerar(string $segredo, int $timestamp, string $corpo): string
    {
        return 't='.$timestamp.',v1='.self::hmac($segredo, $timestamp, $corpo);
    }

    public static function verificar(string $segredo, ?string $cabecalho, string $corpo, int $agora, int $tolerancia): VerificacaoAssinatura
    {
        if ($cabecalho === null || $cabecalho === '') {
            return VerificacaoAssinatura::Ausente;
        }

        $timestamp = null;
        $assinaturas = [];
        foreach (explode(',', $cabecalho) as $parte) {
            [$chave, $valor] = array_pad(explode('=', trim($parte), 2), 2, '');
            if ($chave === 't' && ctype_digit($valor)) {
                $timestamp = (int) $valor;
            } elseif ($chave === 'v1' && $valor !== '') {
                $assinaturas[] = $valor;
            }
        }

        if ($timestamp === null || $assinaturas === []) {
            return VerificacaoAssinatura::Malformada;
        }

        // Confere a assinatura antes do horário: quem não tem o segredo não descobre nada pelo erro.
        $esperada = self::hmac($segredo, $timestamp, $corpo);
        $confere = false;
        foreach ($assinaturas as $assinatura) {
            // hash_equals compara em tempo constante; == vazaria o tamanho do prefixo certo.
            if (hash_equals($esperada, $assinatura)) {
                $confere = true;
            }
        }

        if (! $confere) {
            return VerificacaoAssinatura::Invalida;
        }

        // Vale pros dois lados: relógio da fonte adiantado também é suspeito.
        if (abs($agora - $timestamp) > $tolerancia) {
            return VerificacaoAssinatura::ForaDoPrazo;
        }

        return VerificacaoAssinatura::Valida;
    }

    private static function hmac(string $segredo, int $timestamp, string $corpo): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$corpo, $segredo);
    }
}
