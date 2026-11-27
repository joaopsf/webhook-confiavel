<?php

return [

    /*
    | Fontes que podem mandar eventos e o segredo de cada uma.
    | A URL de entrada é /api/entrada/{fonte}. Fonte fora desta lista recebe 404.
    | Segredo vazio faz a entrada recusar tudo com 503: melhor parar do que aceitar sem conferir.
    */
    'fontes' => [
        'demo' => env('WEBHOOK_SEGREDO', ''),
    ],

    // Quanto o relógio da fonte pode estar longe do nosso. Fora disso é replay ou relógio quebrado.
    'tolerancia_segundos' => (int) env('WEBHOOK_TOLERANCIA', 300),

    // Corpo maior que isso nem é lido.
    'tamanho_maximo_bytes' => 256 * 1024,

    'repasse' => [
        'tentativas_maximas' => (int) env('WEBHOOK_TENTATIVAS', 6),
        'backoff_base_segundos' => 2,
        'backoff_teto_segundos' => 60,
        'timeout_segundos' => 3,
        'trecho_resposta' => 300,
    ],

    // Eventos mais velhos que isso são apagados pelo agendador (junto com entregas e tentativas).
    'guardar_por_horas' => (int) env('WEBHOOK_GUARDAR_HORAS', 48),

];
