<?php

namespace App\Webhooks;

enum VerificacaoAssinatura: string
{
    case Valida = 'valida';
    case Ausente = 'ausente';
    case Malformada = 'malformada';
    case Invalida = 'invalida';
    case ForaDoPrazo = 'fora_do_prazo';

    public function mensagem(): string
    {
        return match ($this) {
            self::Valida => 'Assinatura válida.',
            self::Ausente => 'Falta o cabeçalho X-Assinatura.',
            self::Malformada => 'X-Assinatura precisa ter t=<timestamp>,v1=<hmac>.',
            self::Invalida => 'Assinatura não confere com o corpo.',
            self::ForaDoPrazo => 'Timestamp fora da tolerância. Pode ser replay de uma requisição antiga.',
        };
    }
}
