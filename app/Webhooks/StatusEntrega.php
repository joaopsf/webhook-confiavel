<?php

namespace App\Webhooks;

enum StatusEntrega: string
{
    case Aguardando = 'aguardando';
    case Entregue = 'entregue';
    // Fila de mortas (dead-letter): parou de tentar e espera alguém mandar reenviar.
    case Morta = 'morta';
}
