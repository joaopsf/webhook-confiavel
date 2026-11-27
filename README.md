# Webhook confiável

Recebe webhooks, guarda tudo, reenvia com espera crescente quando o destino falha e mostra cada entrega num painel. Feito em **Laravel 12**, com fila `database`, SQLite e testes em **Pest**.

O painel tem um destino de teste embutido em que dá pra ligar falha, latência e queda, pra ver os reenvios acontecendo.

## O problema

Quase todo sistema hoje recebe webhook de alguém (gateway de pagamento, ERP, loja) e repassa pra outro lugar. Os erros costumam ser sempre os mesmos:

- aceita qualquer requisição que chega na URL, sem conferir quem mandou;
- processa o mesmo evento duas vezes quando a fonte reenvia (e ela reenvia, porque webhook é "pelo menos uma vez");
- faz o trabalho pesado dentro da requisição, demora, a fonte acha que falhou e manda de novo;
- quando o destino cai, ou perde o evento ou tenta de novo sem parar e derruba o destino quando ele volta;
- ninguém sabe o que aconteceu com um evento específico.

## O que dá pra fazer

- Disparar um evento de teste pelo painel. O navegador manda o corpo assinado pra `POST /api/entrada/demo`, o mesmo caminho de um webhook de verdade.
- Disparar o mesmo evento de novo e ver a resposta `200 duplicado` sem nada novo criado.
- Ajustar o destino de teste: taxa de falha, latência (acima de 3s vira timeout), código da falha (503/500 tenta de novo, 422/400 desiste) e derrubar de vez.
- Acompanhar cada entrega com a linha do tempo das tentativas: status HTTP, tempo, trecho da resposta e a espera até a próxima.
- Reenviar o que caiu na fila de mortas.
- Copiar o exemplo de `curl` com a assinatura, pra mandar de fora.

## Decisões técnicas

**Assinatura HMAC com timestamp dentro do que é assinado** ([`Webhooks/Assinatura.php`](app/Webhooks/Assinatura.php)).
Cabeçalho `X-Assinatura: t=<unix>,v1=<hmac>`, no desenho do Stripe. O HMAC-SHA256 cobre `<t>.<corpo cru>`, então pegar uma requisição velha e trocar só o `t=` não passa. Horário com mais de 5 minutos de diferença (pros dois lados) é recusado como replay. A comparação é com `hash_equals`, em tempo constante. Aceita mais de um `v1` no mesmo cabeçalho, pra trocar o segredo sem janela de erro. Segredo vazio faz a entrada responder 503: com segredo vazio qualquer um calcula o HMAC.

**A assinatura é conferida sobre o corpo cru.**
O evento é guardado byte a byte (`getContent()`), sem passar por `json_decode`/`json_encode`. Reformatar o JSON mudaria espaços e ordem de chaves e a assinatura não bateria mais, nem na auditoria nem no repasse. O JSON só é aberto depois que a assinatura passou.

**Idempotência no banco, não no código** ([`EntradaController`](app/Http/Controllers/EntradaController.php)).
Índice único em `(fonte, id_externo)`. O evento e as entregas são criados na mesma transação; se o índice recusar, o pedido é duplicado e a resposta é `200` com `duplicado: true` (não erro, senão a fonte continua reenviando). Um "procura antes, insere depois" deixaria dois pedidos simultâneos passarem juntos.

**Responde 202 rápido; o repasse é na fila.**
A entrada só confere, grava e enfileira. O job é despachado com `afterCommit()`, então o worker nunca pega uma entrega que um rollback ainda vai apagar.

**Reenvio controlado pelo app, não pelo retry da fila** ([`Jobs/EntregarEvento.php`](app/Jobs/EntregarEvento.php)).
Cada job faz uma tentativa (`$tries = 1`). Se falhou de um jeito que vale tentar de novo, ele grava a tentativa e despacha o próximo com `delay`. Assim:
- cada tentativa vira uma linha com status, tempo, erro, trecho da resposta e a espera escolhida;
- o jitter é sorteado na hora da falha;
- 4xx para na primeira, coisa que o retry da fila não distingue.

**Backoff exponencial com jitter** ([`Webhooks/Backoff.php`](app/Webhooks/Backoff.php)).
2s, 4s, 8s, 16s, 32s, até 60s, sorteado entre 50% e 100% do valor. Sem o sorteio, mil entregas que falharam juntas (o destino caiu) voltariam no mesmo segundo e derrubariam o destino de novo. O sorteio é injetado, então o teste sabe a espera exata.

**O que conta como falha passageira** ([`Webhooks/Resultado.php`](app/Webhooks/Resultado.php)).
5xx, timeout, conexão recusada, 408 e 429 tentam de novo (429 respeita o `Retry-After`). Outros 4xx vão direto pra fila de mortas: repetir um pedido recusado não muda a resposta. Redirecionamento não é seguido: seguir mandaria o evento pra uma URL que ninguém cadastrou.

**Uma tentativa nunca roda duas vezes.**
O número da tentativa vai dentro do job, e antes de enviar o job faz um `UPDATE ... WHERE tentativas = n - 1 AND status = 'aguardando'`. Se dois jobs com o mesmo número existirem (dois cliques em "reenviar", job reposto pelo destravar), só um acha a linha. O "reenviar" usa o mesmo truque: só tira da fila de mortas o que ainda está lá.

**Fila de mortas com reenvio.**
Depois de 6 tentativas (ou de um 4xx) a entrega fica `morta`, com o motivo. "Reenviar" começa uma rodada nova com o limite zerado, mas o histórico continua numerado (#7, #8…), pra não aparecerem dois "#1".

**Rede de segurança pra worker que morre.**
Se o processo cair no meio de uma tentativa, a entrega fica "aguardando" sem job. O `webhooks:destravar`, a cada 5 minutos, devolve essas entregas pra fila.

**Painel público sem abrir brecha.**
Destino só se cadastra pelo servidor (seeder ou tinker). Deixar qualquer visitante cadastrar URL faria o servidor chamar endereços internos (SSRF). Os botões têm limite de requisições, e eventos com mais de 48h são apagados pelo agendador (`Prunable`), com entregas e tentativas indo junto pela chave estrangeira.

**Painel em Blade com JS puro, sem build.**
Um `painel.js` de ~300 linhas e um CSS. O painel consulta `/painel/estado` a cada 1,5s, só redesenha a lista quando algo mudou (sem piscar nem perder o foco), para quando a aba fica escondida e faz backoff se o servidor sumir. O segredo nunca vai pro navegador: o servidor assina o corpo e o navegador só manda.

## Estrutura

```
app/
  Webhooks/
    Assinatura.php           gerar e conferir o HMAC (puro)
    Backoff.php              espera com teto e jitter (puro)
    Resultado.php            status HTTP → sucesso, temporária ou definitiva
    DestinoTeste.php         o comportamento do destino embutido
  Http/Controllers/
    EntradaController.php    POST /api/entrada/{fonte}
    DestinoTesteController   POST /destino-teste
    PainelController.php     painel, estado, assinar, reenviar
  Jobs/EntregarEvento.php    uma tentativa de entrega
  Console/Commands/
    RodarFila.php            fila:rodar (pro cron do cPanel)
    DestravarEntregas.php    webhooks:destravar
config/webhooks.php          fontes, segredo, tolerância, limites
routes/console.php           agendamentos
resources/views/painel.blade.php
public/js/painel.js, public/css/painel.css
```

## Como rodar

PHP 8.3 com `pdo_sqlite`.

```bash
composer setup                # instala, cria o .env e o SQLite, migra e cadastra o destino de teste
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # cole o resultado em WEBHOOK_SEGREDO no .env
composer dev                  # servidor + worker da fila (usa npx concurrently)
```

Sem Node, rode em dois terminais: `php artisan serve` e `php artisan queue:work --sleep=1`.

O `APP_URL` precisa bater com o endereço do servidor, porque o destino de teste é cadastrado a partir dele. O `php artisan serve` atende uma requisição por vez: com latência alta no destino de teste, o painel espera junto. No Linux e no macOS dá pra usar `PHP_CLI_SERVER_WORKERS=4`.

```bash
composer lint        # Pint
composer typecheck   # PHPStan nível max, com Larastan
composer test        # Pest
```

## Testes

Pest, com banco SQLite em memória, `Http::fake` e `Queue::fake`:

- **assinatura**: válida, corpo alterado, outro segredo, `t=` trocado numa assinatura velha, replay de 10 minutos, limite exato da tolerância, timestamp no futuro, cabeçalho ausente ou malformado, dois `v1` (troca de segredo).
- **entrada**: 202 com corpo guardado byte a byte e job na fila; mesmo evento 2x vira um só; idempotência pelo id mesmo com corpo diferente; mesmo id em fontes diferentes; 401, 404, 413, 422 e 503 sem gravar nada.
- **backoff**: 2, 4, 8, 16, 32, 60, 60; piso de 1s; jitter espalhado entre 50% e 100%.
- **repasse**: 2xx entrega e guarda status, tempo e só 300 caracteres da resposta; 5xx agenda com o delay certo; espera crescente; 4xx morre na primeira; timeout tenta de novo; 429 com `Retry-After`; limite de tentativas; job duplicado não envia duas vezes; redirecionamento não é seguido.
- **fila de mortas**: reenviar começa rodada nova e continua a numeração; dois cliques criam uma rodada só; ciclo completo (cai, morre, volta, reenvia, entrega).
- **agendador**: destravar repõe entrega parada e ignora a que está no backoff; `fila:rodar` esvazia a fila `database` de verdade e sai sem esperar à toa; eventos velhos são apagados com entregas.
- **painel**: o evento que o painel assina passa na entrada; estado com linha do tempo; destino de teste obedece ao painel; validação das faixas.

O CI (GitHub Actions) roda Pint, PHPStan e Pest a cada push. Não faz deploy.

## Como publicar

Pensado pra um subdomínio no cPanel com PHP 8.3, sem worker rodando o tempo todo.

1. Crie o subdomínio apontando a raiz pra pasta `public/` do projeto.
2. Suba o código (git ou gerenciador de arquivos) e, no terminal do cPanel:
   ```bash
   composer install --no-dev --optimize-autoloader
   cp .env.example .env
   php artisan key:generate
   ```
3. No `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://<seu-subdominio>` e um `WEBHOOK_SEGREDO` novo (o comando pra gerar está no próprio `.env.example`).
4. Banco SQLite em `database/`:
   ```bash
   touch database/database.sqlite
   php artisan migrate --seed --force
   php artisan config:cache && php artisan route:cache && php artisan view:cache
   ```
   A pasta `database/` e o arquivo precisam de permissão de escrita pro usuário do PHP (o SQLite cria arquivos de trava ao lado). Ela fica fora da `public/`, então o banco não é baixável pela web.
5. Em **Cron Jobs**, um único cron a cada minuto:
   ```
   * * * * * cd /home/<usuario>/<pasta-do-app> && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
   ```
   O caminho do PHP 8.3 varia por hospedagem (às vezes `/opt/cpanel/ea-php83/root/usr/bin/php`).

O agendador ([`routes/console.php`](routes/console.php)) cuida do resto:

| O quê | Quando | Pra quê |
| --- | --- | --- |
| `fila:rodar` | todo minuto, sem sobrepor | roda `queue:work --stop-when-empty` |
| `webhooks:destravar` | a cada 5 min | devolve pra fila entrega que ficou sem job |
| `model:prune` | de hora em hora | apaga eventos com mais de 48h |

**Por que `fila:rodar` e não só `queue:work --stop-when-empty` no agendador.**
O `--stop-when-empty` sai assim que não há job *disponível*, e um reenvio marcado pra daqui a 4s ainda não está disponível. Agendado direto, todo reenvio com espera menor que 1 minuto sairia só no minuto seguinte e o backoff de 2s, 4s, 8s viraria 60s, 60s, 60s. O `fila:rodar` chama o `queue:work --stop-when-empty` e, quando ele sai, olha se tem job vencendo antes do fim do minuto. Se tem, espera e chama de novo; se não tem, sai na hora. Com a fila vazia, o processo dura menos de um segundo.

## O que muda num produto real

- Cadastro de destinos e fontes com login, segredo por destino e assinatura também no repasse (hoje o destino não tem como conferir que fomos nós).
- Ordem por chave (eventos do mesmo pedido entregues em sequência), quando o destino precisar.
- Redis ou SQS no lugar da fila `database`, e um worker contínuo (Supervisor) em vez do cron, quando o volume passar de algumas centenas de eventos por minuto.
- Alerta quando a fila de mortas cresce, e reenvio em lote.
- O repasse é "pelo menos uma vez": se o worker morrer depois de enviar e antes de gravar, o destino recebe de novo. Por isso o repasse manda `X-Evento-Id`, pro destino também ser idempotente.

## Autor

João Paulo da Silva Ferreira · [joaopaulo.omniahub.com.br](https://joaopaulo.omniahub.com.br) · [LinkedIn](https://www.linkedin.com/in/jo%C3%A3o-paulo-da-silva-ferreira-682aa423/)

Licença MIT.
