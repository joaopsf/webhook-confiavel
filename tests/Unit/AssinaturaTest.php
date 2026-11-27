<?php

use App\Webhooks\Assinatura;
use App\Webhooks\VerificacaoAssinatura;

const AGORA = 1_764_000_000;
const CORPO = '{"id":"evt_1","tipo":"pedido.pago"}';

function verificar(?string $cabecalho, string $corpo = CORPO, int $agora = AGORA): VerificacaoAssinatura
{
    return Assinatura::verificar('segredo', $cabecalho, $corpo, $agora, 300);
}

it('aceita a assinatura gerada com o mesmo segredo e corpo', function () {
    expect(verificar(Assinatura::gerar('segredo', AGORA, CORPO)))->toBe(VerificacaoAssinatura::Valida);
});

it('recusa quando o corpo foi alterado depois de assinado', function () {
    $assinatura = Assinatura::gerar('segredo', AGORA, CORPO);

    expect(verificar($assinatura, str_replace('evt_1', 'evt_2', CORPO)))->toBe(VerificacaoAssinatura::Invalida);
});

it('recusa assinatura feita com outro segredo', function () {
    expect(verificar(Assinatura::gerar('outro', AGORA, CORPO)))->toBe(VerificacaoAssinatura::Invalida);
});

it('recusa quando trocam só o timestamp pra fugir do replay', function () {
    // Pega uma assinatura velha e põe um t= atual: o HMAC cobre o t, então não confere.
    $velha = Assinatura::gerar('segredo', AGORA - 3600, CORPO);
    $adulterada = preg_replace('/t=\d+/', 't='.AGORA, $velha);

    expect(verificar($adulterada))->toBe(VerificacaoAssinatura::Invalida);
});

it('recusa replay: assinatura certa, mas velha demais', function () {
    expect(verificar(Assinatura::gerar('segredo', AGORA - 301, CORPO)))->toBe(VerificacaoAssinatura::ForaDoPrazo);
});

it('aceita no limite da tolerância', function () {
    expect(verificar(Assinatura::gerar('segredo', AGORA - 300, CORPO)))->toBe(VerificacaoAssinatura::Valida);
});

it('recusa timestamp no futuro além da tolerância', function () {
    expect(verificar(Assinatura::gerar('segredo', AGORA + 301, CORPO)))->toBe(VerificacaoAssinatura::ForaDoPrazo);
});

it('diferencia cabeçalho ausente de malformado', function (?string $cabecalho, VerificacaoAssinatura $esperado) {
    expect(verificar($cabecalho))->toBe($esperado);
})->with([
    'sem cabeçalho' => [null, VerificacaoAssinatura::Ausente],
    'vazio' => ['', VerificacaoAssinatura::Ausente],
    'sem t' => ['v1=abc', VerificacaoAssinatura::Malformada],
    'sem v1' => ['t='.AGORA, VerificacaoAssinatura::Malformada],
    't que não é número' => ['t=ontem,v1=abc', VerificacaoAssinatura::Malformada],
]);

it('aceita mais de um v1, pra trocar o segredo sem derrubar a fonte', function () {
    $nova = Assinatura::gerar('segredo', AGORA, CORPO);
    $antiga = Assinatura::gerar('segredo-antigo', AGORA, CORPO);
    $cabecalho = $antiga.','.substr($nova, strpos($nova, 'v1='));

    expect(verificar($cabecalho))->toBe(VerificacaoAssinatura::Valida);
});
