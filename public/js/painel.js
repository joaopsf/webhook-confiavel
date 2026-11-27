// Painel do Webhook confiável. JS puro, sem build: o painel só lê o estado e chama a API.
;(() => {
  'use strict'

  const CHAVE_GUIA = 'webhook-confiavel:guia-fechado'
  const INTERVALO_MS = 1500
  const csrf = document.querySelector('meta[name="csrf-token"]').content
  const $ = (id) => document.getElementById(id)

  // ---------- guia "Teste em 1 minuto" ----------
  const guia = $('guia')
  const abrirGuia = $('abrir-guia')

  function lerGuiaFechado() {
    try {
      return localStorage.getItem(CHAVE_GUIA) === '1'
    } catch {
      return false
    }
  }

  function mostrarGuia(aberto) {
    try {
      localStorage.setItem(CHAVE_GUIA, aberto ? '0' : '1')
    } catch {
      // aba anônima com storage bloqueado: só não lembra
    }
    guia.hidden = !aberto
    abrirGuia.hidden = aberto
    if (aberto) guia.querySelector('h2').focus({ preventScroll: false })
  }

  guia.querySelector('h2').tabIndex = -1
  guia.hidden = lerGuiaFechado()
  abrirGuia.hidden = !guia.hidden
  abrirGuia.addEventListener('click', () => mostrarGuia(true))
  guia.querySelectorAll('[data-fechar-guia]').forEach((b) => b.addEventListener('click', () => mostrarGuia(false)))

  // ---------- chamadas ----------
  async function postPainel(caminho, dados) {
    const resposta = await fetch(caminho, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
      body: JSON.stringify(dados ?? {}),
    })
    const corpo = await resposta.json().catch(() => ({}))
    if (!resposta.ok) throw new Error(corpo.erro || corpo.message || `HTTP ${resposta.status}`)
    return corpo
  }

  // ---------- disparar ----------
  const retorno = $('retorno')
  const botaoDisparar = $('disparar')
  const botaoRepetir = $('repetir')
  let ultimoCorpo = null

  function mostrarRetorno(tipo, html) {
    retorno.dataset.tipo = tipo
    retorno.innerHTML = html
  }

  async function disparar(mesmo) {
    botaoDisparar.disabled = true
    botaoRepetir.disabled = true
    try {
      const assinado = await postPainel('/painel/assinar', mesmo ? { corpo: ultimoCorpo } : {})
      ultimoCorpo = assinado.corpo
      const id = JSON.parse(assinado.corpo).id

      // Daqui pra frente é um webhook comum: corpo cru + cabeçalho assinado.
      const inicio = performance.now()
      const resposta = await fetch(assinado.url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Assinatura': assinado.assinatura },
        body: assinado.corpo,
      })
      const ms = Math.round(performance.now() - inicio)
      const corpo = await resposta.json().catch(() => ({}))

      if (resposta.status === 202) {
        mostrarRetorno(
          'ok',
          `<b>202 Accepted</b> em ${ms} ms. <code>${esc(id)}</code> guardado, ${corpo.entregas} entrega(s) na fila.`,
        )
      } else if (resposta.status === 200 && corpo.duplicado) {
        mostrarRetorno(
          'duplicado',
          `<b>200 duplicado</b> em ${ms} ms. <code>${esc(id)}</code> já tinha chegado às ${hora(corpo.recebido_em)}. Nada novo foi criado.`,
        )
      } else {
        mostrarRetorno('erro', `<b>${resposta.status}</b>: ${esc(corpo.erro || 'erro inesperado')}`)
      }

      $('curl-ultimo').firstElementChild.textContent = assinado.curl
      $('curl-ultimo-bloco').hidden = false
      atualizar()
    } catch (erro) {
      mostrarRetorno('erro', `Não deu pra disparar: ${esc(erro.message)}`)
    } finally {
      botaoDisparar.disabled = false
      botaoRepetir.disabled = ultimoCorpo === null
    }
  }

  botaoDisparar.addEventListener('click', () => disparar(false))
  botaoRepetir.addEventListener('click', () => disparar(true))

  // ---------- destino de teste ----------
  const botaoDerrubar = $('derrubar')
  const seloDestino = $('selo-destino')
  const taxa = $('taxa')
  const latencia = $('latencia')
  let salvando = false

  function aplicarDestino(config) {
    const fora = Boolean(config.fora_do_ar)
    botaoDerrubar.setAttribute('aria-pressed', String(fora))
    botaoDerrubar.querySelector('span').textContent = fora ? 'Levantar destino' : 'Derrubar destino'
    seloDestino.dataset.fora = fora ? '1' : '0'
    seloDestino.textContent = fora ? 'fora do ar' : 'no ar'
    // Não briga com quem está arrastando o controle.
    if (document.activeElement !== taxa) taxa.value = config.taxa_falha
    if (document.activeElement !== latencia) latencia.value = config.latencia_ms
    $('taxa-valor').textContent = `${taxa.value}%`
    $('latencia-valor').textContent = `${latencia.value} ms`
    const marcado = document.querySelector(`input[name="falha"][value="${config.falha}"]`)
    if (marcado && !salvando) marcado.checked = true
  }

  async function salvarDestino(mudancas) {
    salvando = true
    try {
      aplicarDestino(await postPainel('/painel/destino-teste', mudancas))
    } catch (erro) {
      mostrarRetorno('erro', `Não salvou o destino: ${esc(erro.message)}`)
    } finally {
      salvando = false
    }
  }

  botaoDerrubar.addEventListener('click', () => {
    salvarDestino({ fora_do_ar: botaoDerrubar.getAttribute('aria-pressed') !== 'true' })
  })
  taxa.addEventListener('input', () => ($('taxa-valor').textContent = `${taxa.value}%`))
  latencia.addEventListener('input', () => ($('latencia-valor').textContent = `${latencia.value} ms`))
  taxa.addEventListener('change', () => salvarDestino({ taxa_falha: Number(taxa.value) }))
  latencia.addEventListener('change', () => salvarDestino({ latencia_ms: Number(latencia.value) }))
  document.querySelectorAll('input[name="falha"]').forEach((r) =>
    r.addEventListener('change', () => salvarDestino({ falha: Number(r.value) })),
  )

  // ---------- copiar ----------
  document.querySelectorAll('[data-copiar]').forEach((botao) => {
    botao.addEventListener('click', async () => {
      const texto = $(botao.dataset.copiar).textContent
      const rotulo = botao.querySelector('span')
      try {
        await navigator.clipboard.writeText(texto)
        rotulo.textContent = 'Copiado'
      } catch {
        rotulo.textContent = 'Selecione e copie'
      }
      setTimeout(() => (rotulo.textContent = 'Copiar'), 1800)
    })
  })

  // ---------- lista de entregas (polling) ----------
  const lista = $('entregas')
  const abertos = new Set()
  let ultimoJson = ''
  let desvioRelogio = 0
  let falhasSeguidas = 0
  let timer = null

  const ROTULO_STATUS = { aguardando: 'tentando', entregue: 'entregue', morta: 'fila de mortas' }

  function esc(texto) {
    return String(texto ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c])
  }

  function hora(iso) {
    return new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit', second: '2-digit' })
  }

  function tentativaHtml(entrega, t) {
    const chave = `${entrega.id}-${t.numero}`
    const codigo = t.status_http ?? 'sem resposta'
    const detalhe = t.erro || t.trecho || 'sem corpo na resposta'
    const espera = t.espera ? `<li class="espera" aria-label="esperou ${t.espera} segundos">espera ${t.espera}s</li>` : ''
    return `<li class="tentativa" data-resultado="${esc(t.resultado)}">
        <details data-chave="${chave}" ${abertos.has(chave) ? 'open' : ''}>
          <summary><span class="num">#${t.numero}</span> <b>${esc(codigo)}</b> <span class="ms">${t.duracao_ms} ms</span></summary>
          <div class="detalhe"><span>${hora(t.feita_em)}</span><code>${esc(detalhe)}</code></div>
        </details>
      </li>${espera}`
  }

  function entregaHtml(e) {
    const linhas = e.historico.map((t) => tentativaHtml(e, t)).join('')
    let fim = ''
    if (e.status === 'aguardando') {
      fim = e.proxima_tentativa_em
        ? `<li class="proxima" data-ate="${esc(e.proxima_tentativa_em)}">próxima tentativa…</li>`
        : '<li class="proxima">enviando…</li>'
    } else if (e.status === 'entregue') {
      fim = '<li class="final ok">entregue</li>'
    }

    const morta =
      e.status === 'morta'
        ? `<div class="morta">
            <p>${esc(e.motivo)}</p>
            <button type="button" class="botao pequeno" data-reenviar="${e.id}">
              <svg class="icone" aria-hidden="true"><use href="#i-reenviar"/></svg>Reenviar
            </button>
          </div>`
        : ''

    return `<li class="entrega" data-status="${esc(e.status)}">
        <div class="entrega-topo">
          <code class="evento">${esc(e.evento)}</code>
          <span class="selo" data-status="${esc(e.status)}">${ROTULO_STATUS[e.status] ?? esc(e.status)}</span>
        </div>
        <p class="entrega-meta">${esc(e.tipo ?? 'sem tipo')} → ${esc(e.destino)} · chegou ${hora(e.recebido_em)} · ${e.tentativas} de ${window.PAINEL.tentativasMaximas} tentativa(s)</p>
        <ol class="linha-tempo" aria-label="Tentativas">${linhas}${fim}</ol>
        ${morta}
      </li>`
  }

  function desenhar(estado) {
    $('c-eventos').textContent = estado.eventos
    $('c-aguardando').textContent = estado.contagem.aguardando
    $('c-entregue').textContent = estado.contagem.entregue
    $('c-morta').textContent = estado.contagem.morta
    aplicarDestino(estado.destino_teste)

    // Só refaz a lista quando algo mudou, pra não piscar nem roubar o foco.
    const json = JSON.stringify(estado.entregas)
    if (json === ultimoJson) return
    ultimoJson = json

    const focado = document.activeElement?.dataset?.reenviar
    lista.innerHTML = estado.entregas.length
      ? estado.entregas.map(entregaHtml).join('')
      : '<li class="vazio">Nenhuma entrega ainda. Dispare um evento.</li>'
    if (focado) lista.querySelector(`[data-reenviar="${focado}"]`)?.focus()
    contarRegressivo()
  }

  function contarRegressivo() {
    const agora = Date.now() + desvioRelogio
    lista.querySelectorAll('[data-ate]').forEach((el) => {
      const faltam = Math.ceil((Date.parse(el.dataset.ate) - agora) / 1000)
      el.textContent = faltam > 0 ? `próxima em ${faltam}s` : 'na fila…'
    })
  }
  setInterval(contarRegressivo, 250)

  lista.addEventListener(
    'toggle',
    (ev) => {
      const chave = ev.target.dataset?.chave
      if (!chave) return
      if (ev.target.open) abertos.add(chave)
      else abertos.delete(chave)
    },
    true,
  )

  lista.addEventListener('click', async (ev) => {
    const botao = ev.target.closest('[data-reenviar]')
    if (!botao) return
    botao.disabled = true
    try {
      await postPainel(`/painel/entregas/${botao.dataset.reenviar}/reenviar`)
      atualizar()
    } catch (erro) {
      mostrarRetorno('erro', `Não reenviou: ${esc(erro.message)}`)
      botao.disabled = false
    }
  })

  function marcarAoVivo(ok) {
    $('ao-vivo').dataset.estado = ok ? 'ok' : 'erro'
    $('ao-vivo-texto').textContent = ok ? 'ao vivo' : 'sem conexão, tentando de novo'
  }

  async function atualizar() {
    clearTimeout(timer)
    try {
      const resposta = await fetch('/painel/estado', { headers: { Accept: 'application/json' } })
      if (!resposta.ok) throw new Error(`HTTP ${resposta.status}`)
      const estado = await resposta.json()
      desvioRelogio = Date.parse(estado.agora) - Date.now()
      desenhar(estado)
      falhasSeguidas = 0
      marcarAoVivo(true)
    } catch {
      falhasSeguidas++
      marcarAoVivo(false)
    }
    agendar()
  }

  // O próprio painel também faz backoff: se o servidor caiu, não fica martelando.
  function agendar() {
    if (document.hidden) return
    const espera = Math.min(INTERVALO_MS * 2 ** falhasSeguidas, 15000)
    timer = setTimeout(atualizar, espera)
  }

  document.addEventListener('visibilitychange', () => {
    if (document.hidden) clearTimeout(timer)
    else atualizar()
  })

  atualizar()
})()
