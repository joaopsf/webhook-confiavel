<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="description" content="Recebe webhooks, guarda tudo, reenvia com espera crescente quando o destino falha e mostra cada entrega num painel.">
    <title>Webhook confiável</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/painel.css') }}?v={{ filemtime(public_path('css/painel.css')) }}">
</head>
<body>
<svg width="0" height="0" class="sprite" aria-hidden="true">
    <symbol id="i-enviar" viewBox="0 0 24 24"><path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4 20-7z"/></symbol>
    <symbol id="i-repetir" viewBox="0 0 24 24"><path d="M17 2l4 4-4 4"/><path d="M3 11V9a3 3 0 0 1 3-3h15"/><path d="M7 22l-4-4 4-4"/><path d="M21 13v2a3 3 0 0 1-3 3H3"/></symbol>
    <symbol id="i-desligar" viewBox="0 0 24 24"><path d="M12 2v10"/><path d="M18.4 6.6a9 9 0 1 1-12.8 0"/></symbol>
    <symbol id="i-reenviar" viewBox="0 0 24 24"><path d="M3 12a9 9 0 0 1 15.5-6.3L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15.5 6.3L3 16"/><path d="M3 21v-5h5"/></symbol>
    <symbol id="i-copiar" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></symbol>
    <symbol id="i-ajuda" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></symbol>
</svg>

<header class="topo">
    <div class="largura topo-linha">
        <a class="logo" href="{{ route('painel') }}">
            <img src="{{ asset('favicon.svg') }}" alt="" width="30" height="30">
            <span>Webhook confiável</span>
        </a>
        <span class="topo-desc">recebe, guarda e reenvia até entregar</span>
        <button type="button" class="como-testar" id="abrir-guia" hidden>
            <svg class="icone" aria-hidden="true"><use href="#i-ajuda"/></svg>
            Como testar
        </button>
        <a class="autor" href="https://joaopaulo.omniahub.com.br" target="_blank" rel="noopener">por João Paulo</a>
    </div>
</header>

<main class="largura">
    <section class="guia" id="guia" aria-labelledby="guia-titulo" hidden>
        <div class="guia-cabeca">
            <h2 id="guia-titulo">Teste em 1 minuto</h2>
            <button type="button" class="guia-fechar" data-fechar-guia aria-label="Fechar o guia">×</button>
        </div>
        <p class="guia-oque">
            Um receptor de webhooks: confere a assinatura, guarda o evento, responde rápido e repassa pros destinos
            numa fila, tentando de novo com espera crescente quando o destino falha.
        </p>
        <ol>
            <li>Clique em <b>Disparar evento de teste</b>. A entrada responde <b>202</b> e a entrega aparece na lista ao lado.</li>
            <li>O destino de teste falha em 30% das vezes. Quando falha, a linha do tempo mostra o <b>503</b> e a espera até a próxima tentativa (2s, 4s, 8s…).</li>
            <li>Clique em <b>Disparar o mesmo de novo</b>: a resposta é <b>200 duplicado</b> e nenhuma entrega nova aparece.</li>
            <li>Clique em <b>Derrubar destino</b> e dispare. Depois de {{ $tentativasMaximas }} tentativas a entrega vai pra <b>fila de mortas</b>. Levante o destino e clique em <b>Reenviar</b>.</li>
        </ol>
        <p class="guia-repare">
            <b>Repare:</b> troque o tipo de falha pra <b>422</b>. A entrega para na primeira tentativa, porque repetir um pedido recusado não muda a resposta.
        </p>
        <button type="button" class="botao primario" data-fechar-guia>Entendi</button>
    </section>

    @unless ($segredoConfigurado)
        <p class="aviso" role="alert">
            Falta o segredo da fonte. Coloque <code>WEBHOOK_SEGREDO</code> no <code>.env</code> (veja o README). Sem ele a entrada recusa tudo.
        </p>
    @endunless

    <div class="grade">
        <div class="coluna-lateral">
            <section class="cartao" aria-labelledby="t-disparar">
                <h2 id="t-disparar">Disparar</h2>
                <p class="dica">O navegador manda o evento assinado pra <code>{{ $urlEntrada }}</code>, como uma fonte de verdade faria.</p>
                <div class="acoes">
                    <button type="button" class="botao primario" id="disparar">
                        <svg class="icone" aria-hidden="true"><use href="#i-enviar"/></svg>
                        Disparar evento de teste
                    </button>
                    <button type="button" class="botao" id="repetir" disabled>
                        <svg class="icone" aria-hidden="true"><use href="#i-repetir"/></svg>
                        Disparar o mesmo de novo
                    </button>
                </div>
                <output class="retorno" id="retorno" aria-live="polite">Nenhum evento disparado ainda.</output>
            </section>

            <section class="cartao" aria-labelledby="t-destino">
                <div class="cartao-cabeca">
                    <h2 id="t-destino">Destino de teste</h2>
                    <span class="selo-destino" id="selo-destino" data-fora="{{ $destinoTeste['fora_do_ar'] ? '1' : '0' }}">
                        {{ $destinoTeste['fora_do_ar'] ? 'fora do ar' : 'no ar' }}
                    </span>
                </div>
                <p class="dica">Finge ser o sistema de outra empresa, em <code>/destino-teste</code>. O timeout do repasse é de 3s.</p>

                <button type="button" class="botao perigo largo" id="derrubar" aria-pressed="{{ $destinoTeste['fora_do_ar'] ? 'true' : 'false' }}">
                    <svg class="icone" aria-hidden="true"><use href="#i-desligar"/></svg>
                    <span>{{ $destinoTeste['fora_do_ar'] ? 'Levantar destino' : 'Derrubar destino' }}</span>
                </button>

                <div class="campo">
                    <label for="taxa">Taxa de falha <output for="taxa" id="taxa-valor">{{ $destinoTeste['taxa_falha'] }}%</output></label>
                    <input type="range" id="taxa" min="0" max="100" step="10" value="{{ $destinoTeste['taxa_falha'] }}">
                </div>
                <div class="campo">
                    <label for="latencia">Latência <output for="latencia" id="latencia-valor">{{ $destinoTeste['latencia_ms'] }} ms</output></label>
                    <input type="range" id="latencia" min="0" max="5000" step="100" value="{{ $destinoTeste['latencia_ms'] }}" aria-describedby="latencia-dica">
                    <small id="latencia-dica">Acima de 3000 ms vira timeout.</small>
                </div>
                <fieldset class="campo">
                    <legend>Quando falha, responde</legend>
                    <div class="opcoes">
                        @foreach ([503 => '503 (tenta de novo)', 500 => '500 (tenta de novo)', 422 => '422 (desiste)', 400 => '400 (desiste)'] as $codigo => $texto)
                            <label class="opcao">
                                <input type="radio" name="falha" value="{{ $codigo }}" @checked($destinoTeste['falha'] === $codigo)>
                                <span>{{ $texto }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            </section>

            <section class="cartao" aria-labelledby="t-destinos">
                <h2 id="t-destinos">Destinos cadastrados</h2>
                <ul class="destinos">
                    @forelse ($destinos as $destino)
                        <li>
                            <b>{{ $destino->nome }}</b>
                            <code>{{ $destino->url }}</code>
                            <span class="dica">fonte {{ $destino->fonte === '*' ? 'todas' : $destino->fonte }} · {{ $destino->ativo ? 'ativo' : 'inativo' }}</span>
                        </li>
                    @empty
                        <li class="dica">Nenhum destino. Rode <code>php artisan db:seed</code>.</li>
                    @endforelse
                </ul>
                <p class="dica">Cadastro só pelo servidor, de propósito: num painel público, deixar qualquer um cadastrar URL faria o servidor chamar endereços internos (SSRF).</p>
            </section>
        </div>

        <div class="coluna-principal">
            <section class="cartao" aria-labelledby="t-entregas">
                <div class="cartao-cabeca">
                    <h2 id="t-entregas">Entregas</h2>
                    <span class="ao-vivo" id="ao-vivo" data-estado="ok"><span class="ponto" aria-hidden="true"></span><span id="ao-vivo-texto">ao vivo</span></span>
                </div>
                <dl class="contadores">
                    <div><dt>eventos</dt><dd id="c-eventos">0</dd></div>
                    <div data-status="aguardando"><dt>tentando</dt><dd id="c-aguardando">0</dd></div>
                    <div data-status="entregue"><dt>entregues</dt><dd id="c-entregue">0</dd></div>
                    <div data-status="morta"><dt>mortas</dt><dd id="c-morta">0</dd></div>
                </dl>
                <ol class="entregas" id="entregas" aria-label="Entregas mais recentes">
                    <li class="vazio">Nenhuma entrega ainda. Dispare um evento.</li>
                </ol>
            </section>

            <section class="cartao" aria-labelledby="t-curl">
                <h2 id="t-curl">Mandar de fora, com curl</h2>
                <p class="dica">
                    A assinatura vai no cabeçalho <code>X-Assinatura: t=&lt;unix&gt;,v1=&lt;hmac&gt;</code>. O HMAC-SHA256 cobre
                    <code>&lt;t&gt;.&lt;corpo cru&gt;</code>, então trocar o horário invalida a assinatura. Horário com mais de {{ $tolerancia / 60 }} minutos de diferença é recusado (replay).
                </p>
                <div class="codigo">
                    <pre id="curl-receita"><code>t=$(date +%s)
corpo='{"id":"evt_meu_123","tipo":"pedido.pago"}'
v1=$(printf '%s.%s' "$t" "$corpo" | openssl dgst -sha256 -hmac "$WEBHOOK_SEGREDO" | sed 's/^.* //')

curl -i -X POST {{ $urlEntrada }} \
  -H 'Content-Type: application/json' \
  -H "X-Assinatura: t=$t,v1=$v1" \
  --data-raw "$corpo"</code></pre>
                    <button type="button" class="botao pequeno copiar" data-copiar="curl-receita">
                        <svg class="icone" aria-hidden="true"><use href="#i-copiar"/></svg><span>Copiar</span>
                    </button>
                </div>
                <div id="curl-ultimo-bloco" hidden>
                    <p class="dica">O último evento disparado pelo painel, já assinado. Vale por {{ $tolerancia / 60 }} minutos e, como o id já existe, responde 200 duplicado.</p>
                    <div class="codigo">
                        <pre id="curl-ultimo"><code></code></pre>
                        <button type="button" class="botao pequeno copiar" data-copiar="curl-ultimo">
                            <svg class="icone" aria-hidden="true"><use href="#i-copiar"/></svg><span>Copiar</span>
                        </button>
                    </div>
                </div>
            </section>
        </div>
    </div>
</main>

<footer class="largura rodape">
    Laravel 12 · fila <code>database</code> · SQLite ·
    <a href="https://github.com/joaopsf/webhook-confiavel" target="_blank" rel="noopener">código no GitHub</a>
</footer>

<script>
    window.PAINEL = { tentativasMaximas: {{ $tentativasMaximas }} };
</script>
<script src="{{ asset('js/painel.js') }}?v={{ filemtime(public_path('js/painel.js')) }}" defer></script>
</body>
</html>
