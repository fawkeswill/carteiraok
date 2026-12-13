# Carteiraok – guia do projeto para o Claude Code

Leia este arquivo inteiro antes de mexer no código.

## O negócio

**Carteiraok** é um produto da **Visão e Comando** (mesma marca-mãe do Visaolance). Nome escolhido pelo dono em 01/12/2026; Instagram e domínio carteiraok.com.br já são dele. O nome provisório "Comando7" foi descartado.

Controle financeiro **do dono de pequeno negócio** (empreendedor, MEI, comerciante, quem tem empresa): o bolso dele e o caixa das empresas no mesmo lugar, sem misturar. O cliente manda nota, comprovante, fatura do cartão ou extrato pelo WhatsApp (depois também por e-mail) e a IA lança tudo. O resultado é simples: quanto entrou, quanto saiu, quanto sobrou e quanto já está comprometido nos próximos meses.

- Dono: Ronielson (empresário, não é programador: explique em português simples, sem jargão). Ele quer que o Claude atue como **especialista** no projeto inteiro, concordando e discordando com franqueza.
- Idioma: tudo em português do Brasil (interface, mensagens, comentários, commits).
- Duas pessoas lançam na mesma conta (ex.: o casal). Cada lançamento guarda quem lançou.
- Primeiro usuário: o próprio dono, com os dados reais.

## Modelo de referência: a planilha do dono

`~/Downloads/Controle_FinanceiroRoni.xlsx` (não versionar: são dados pessoais).
- Aba **Lançar**: meses nas colunas; ENTRADAS e DESPESAS em grupos com subgrupos (Moradia, Automóvel, Limpeza, Estudos, Família, Bancos, Cartões...); o dia de vencimento vem no nome ("Diarista (10)", "Prestação (5)"); no fim, diferença antes de investir, investimentos, resultado e acumulado.
- **Uma aba por cartão**, com o nome feito de emissor + final + dia de vencimento ("I4443-5"). Cada compra é uma linha com **Quem** (Roni, Fawkes, Brake: pessoa ou empresa) e Tipo, e as parcelas se espalham pelos meses seguintes. A primeira linha soma quanto já está comprometido em cada mês.
- Grupo **Retornos**: o que as empresas ou outras pessoas devem devolver (gasto da empresa no cartão pessoal).
- A planilha está desatualizada e cheia de #REF!. Isso prova que a dor está em preencher, não no relatório.

## Decisões de produto (não desfazer sem motivo)

1. **A primeira tela é simples** (entrou, saiu, sobrou, comprometido nos cartões). A grade estilo planilha (meses × grupos que abrem e fecham) é a "Visão do ano", para os metódicos.
2. **Contas fixas se repetem sozinhas** (recorrentes, com dia de vencimento), e o app só pede confirmação. Isso tira a maior parte do trabalho de preencher.
3. **Cartão**: compra parcelada vira N lançamentos, um em cada fatura. O total da fatura do mês é a soma do que cai nela. Fechamento e vencimento ficam no cadastro do cartão.
4. **"Quem" (titular)** em cada lançamento: a pessoa ou a empresa. Gasto de empresa em meio de pagamento pessoal gera "a receber da empresa" (os Retornos).
5. **Bancos**: na primeira versão, pelo envio do extrato (PDF, OFX ou CSV). Open Finance só via agregador pago, e só quando houver clientes pagando por isso.
6. **Guardar só o necessário**: do cartão só os 4 últimos dígitos; nunca número completo, CVV, senha ou dados de acesso ao banco. O arquivo enviado (fatura, extrato, nota) é apagado depois de lido; ficam os lançamentos. Valor sempre em **centavos (inteiro)**, nunca em ponto flutuante.

## Escopo da 0.1 (fase 1)

- Cadastro com login e senha, convite da segunda pessoa.
- Grupos e subgrupos prontos (modelo baseado na planilha), editáveis.
- Titulares (pessoas e empresas), meios de pagamento (banco, cartão com final e dias, dinheiro).
- Lançamento manual rápido + recorrentes + parcelas no cartão.
- Lançamento pelo WhatsApp: texto, áudio, foto de nota, PDF de fatura (IA = Gemini, saída JSON com `responseSchema`), frase/áudio grava na hora com botão Desfazer (2 dias); arquivo (foto/PDF) pede "Gravar tudo" antes (decidido na 0.4.0: confirmar cada frase cansa e afasta o cliente preguiçoso).
- Visão do mês e Visão do ano (estilo planilha).
- Fase 2: extratos dos bancos e saldo por conta, e-mail de encaminhamento, importar a planilha antiga. Fase 3: projeções, análises, sugestões.

## Arquitetura

- **WordPress próprio** em carteiraok.com.br, na mesma Hostinger do Visaolance (decisão do dono, 01/12/2026), separado do visaoecomando.com.br para isolar dados financeiros e falhas.
- Plugin `carteiraok/` (pasta que vai para `wp-content/plugins/carteiraok`), classes `Carteiraok_*`, tabelas `wp_carteiraok_*`, opção `carteiraok_config`.
- Reaproveitar do Visaolance (`~/Documents/arremate/arremate/`), adaptando: login/cadastro (`class-arremate-conta.php`), planos/assinatura/Mercado Pago, WhatsApp Cloud API, Gemini (`class-arremate-ia.php`, detecção de modelos, controle de custo `ia_uso`), Telegram de avisos, LGPD (`class-arremate-privacidade.php`). O WhatsApp do Carteiraok precisa de **número próprio** (o (71) 93618-4965 já é do atendente do Visaolance).
- Fuso: America/Bahia (`Carteiraok_Util::agora()`).

### Tabelas (DB versão 1)

| Tabela | Para quê |
|---|---|
| `carteiras` | a conta da família/negócio (nome, dono) |
| `membros` | quem acessa cada carteira (até 2), papel e WhatsApp |
| `titulares` | "Quem": pessoa ou empresa (CNPJ opcional) |
| `grupos` | grupos e subgrupos (`pai_id`), tipo entrada/saída, ordem, dia de vencimento padrão |
| `meios` | banco, cartão ou dinheiro; cartão: final (4 dígitos), dia de fechamento e de vencimento |
| `recorrentes` | contas fixas que geram lançamentos previstos todo mês |
| `lancamentos` | cada entrada/saída: data, mês de competência (fatura), valor em centavos, grupo, titular, meio, parcela n/total, `compra_id` das parcelas, origem, status previsto/confirmado, quem lançou |
| `documentos` | arquivos recebidos e situação da leitura (o arquivo é apagado depois) |
| `ia_uso` | cada chamada da IA: carteira, tokens, modelo, segundos (limite diário e custo) |
| `log` | eventos (30 dias) |

- **0.4.0**: `Carteiraok_Rapido` (frase/áudio → lançamentos pela IA, resumo do mês), `Carteiraok_WhatsApp` (webhook `/wp-json/carteiraok/v1/whatsapp` com assinatura do app, responde 200 na hora e processa depois; botões gravar/descartar/desfazer), `Carteiraok_Privacidade` (CSV e exclusão de conta; toda tabela nova com `carteira_id` entra em `TABELAS`). `Lancamentos::editar` mantém o que não veio no pedido.

- **Modelos (02/12/2026)**: leitura `gemini-3.5-flash` (pensamento padrão; 16–23 s numa fatura de 10 linhas, tudo certo), frases `gemini-3.5-flash-lite` (~1 s). Não usar `thinkingLevel: low` na leitura (perdeu a linha de encargos 3 de 3 vezes) nem o 3.8-flash (7 a 126 s). Não trocar sem testar na mesma fatura.

- **0.15.0 (conferência):** itens da leitura têm `cartao` (final4) e `portador` (só o primeiro nome) quando a fatura tem adicional. `Leitura::cartoes_da_fatura` liga final → titular (cartão cadastrado com o final, senão primeiro nome igual em titulares); com 2+ cartões isso vence a memória. Tela: `de_quem_todos` (selects sem name, JS troca os selects dos itens por `data-cartao`, `*` = todos).
- **0.16.0 (estorno):** estorno da leitura vira `saida` com `valor_centavos` NEGATIVO (`Lancamentos::gravar` com `negativo`), no cartão e no grupo; somas (Mês, Ano, fatura) já descontam. `editar` e `mudar_valor` mantêm o sinal se o lançamento já era negativo; `ja_existe` compara estorno com o valor negativo. Nada de valor negativo em entradas.
- **0.17.0 (recebo de volta):** `titulares.reembolsa` (DB 10), botão em Cadastros (`titular_reembolsa`). `select_titulares` põe `data-reembolsa` nas opções; o JS marca o "vou receber de volta" do mesmo item/formulário ao trocar a pessoa (só tipo saída). Conferência (`linhas_conferencia` → `reembolsa`) e `Rapido::gravar` já gravam marcado.
- **0.18.0 (organização):** `Lancamentos::saidas_por_meio($cid, $meses, $tipo)` alimenta Ano e Mês. Saídas: cartão = linha `m<cartão>` (filhos `m<cartão>g<grupo>`); o resto (banco, dinheiro, sem meio) por grupo `g<grupo>` (filhos `g<grupo>s<subgrupo>`), decisão do dono 06/12: não controla por banco. Entradas: `m<banco>`. Janela: `<tipo>|<chave>|mês` e `receber|t<titular>|todos|mês` e Mês (details por meio + `lista_curta`). `celula($tipo, $chave, $mes, $c, $nome, $gid)`: o grupo do "+ Lançar aqui" vem de data-g. `Lancamentos::destino()` + `aba_destino` (?aba=destino&de=AAAA-MM&ate=AAAA-MM).
- **0.22.0 (conferência com o total):** itens da leitura têm `secao` (lancamentos | parcelados | proximas_faturas); a IA traz TODAS as linhas, inclusive a lista "compras parceladas - próximas faturas" (testado na fatura Itaú do dono de 05/12/2026: 30 linhas, 21 s). `Leitura::marcar_repetidos` põe `suspeito` (motivo) em: linha de próximas faturas; mesma data + `chave_desc` + valor + parcela; ou parcela n+1 da mesma compra já na lista. Se com os suspeitos (menos os de próximas faturas) a soma bate exato com o total e sem eles não, eles voltam. `incluir` = vem marcado (nunca o suspeito); `somas` = total do PDF × marcados × já lançados × diferença (`sinal()`: estorno/entrada −, pagamento/transferência 0; extrato não confere). Tela: `caixa_conferencia` (em cima e presa no rodapé), JS recalcula ao marcar/mudar valor. WhatsApp "Gravar tudo" usa `incluir`.
- **Manutenção da hospedagem (Visaolance 0.70.1 / Carteiraok 0.29.4 / Fawkes Educação 1.1.0)**: `*_Manutencao` lê `statuspage.hostinger.com/api/v2/scheduled-maintenances.json` (funciona mesmo com a página fora), `classificar()` pelo nome do servidor (`gethostname()` = us-phx-web1137) e região; opção `*_manutencoes`. A faixa no painel **só aparece para `'certa'`** (nosso servidor citado pelo nome ou manutenção geral em todos os servidores Shared/Cloud/Agency/banco) e apenas em **D-1, D e durante** (no Fawkes Educação, visitantes só veem durante). Manutenções `'possivel'` ("alguns servidores nos EUA") não exibem faixa — ficam só em `wp-content/manutencao-hospedagem.json` para a página `wp-content/db-error.php` (copiada de `public/pagina-sem-banco.php` só se a de lá for nossa) caso o banco realmente caia. Manutenções sem queda (`websites will stay online`, hPanel) são descartadas. Arquivo igual nos plugins: mudou num, mude nos outros. Em 07/12/2026 a Hostinger fez manutenção de banco (07h–13h UTC) e todos os sites ficaram ~6 min com erro de banco.
- **0.25.1 (PDF com lixo no começo):** `Leitura::arrumar` corta o que vem antes de "%PDF-" (até 4 MB) quando é só zero/espaço ou tem até 1 KB; usada em `receber_upload` e `ler_conteudo` (painel e WhatsApp). Caso real: fatura Inter nov/2026 com 456 KB de zeros antes do PDF (Firefox abre, Preview mostra branco).
- **0.26.0 (Minha conta):** aba `conta` (`aba_conta`): ações `salvar_conta` (wp_update_user nome/e-mail, `Carteira::definir_whatsapp`, recusa e-mail/WhatsApp de outro usuário) e `trocar_senha` (confere a atual, wp_set_password + wp_set_auth_cookie). Aviso do dia, baixar e excluir saíram de `aba_pessoas`. Paguei do Mês aponta para `#pagar` (id da `caixa_pagamento`).
- **0.27.0 (paguei/recebi):** `WhatsApp::e_quitacao` (texto, ou a transcrição do áudio, começando com paguei | já paguei | quitei | recebi | caiu; "pago" fica de fora por ser ambíguo) → `Lancamentos::previsto_parecido` (status previsto, mesmo tipo, competência do mês da data ou anterior, a seguinte só vencendo em ≤10 dias; nome em comum via `palavras()` ou mesmo grupo com valor ≤20% diferente) → `pagar_previsto` (status, valor, meio, data; fixa mantém a competência; devolve o estado anterior) / `voltar`. Sem meio informado: `perguntar_meio` guarda `carteiraok_pagar_<chave>` (2 dias) e manda botões (≤3) ou `enviar_lista` (≤10; resposta em `list_reply`); ações `pagoem:<chave>:<meio>` e `outra:<chave>`. O botão `pago:<id>` da agenda também pergunta. Desfazer aceita `voltar` (id => estado anterior). Decisão do dono 08/12: antes de confirmar, perguntar por onde pagou se não foi dito.
- **0.24.0 (limite de IA)**: `ia_frases_dia` (200, tipos `texto`/`audio`) separado de `ia_leituras_dia` (30, o resto); `IA::usos_hoje($cid, $frase)`.
- **0.25.0 (aviso do dia)**: `Carteiraok_Avisos` (`agenda()`, `texto()`, `curto()` = 1 linha sem quebra para o {{2}} do modelo, `rodar()` no WP-Cron de hora em hora, `avisar()`). Membros (DB 11): `avisos`, `avisos_canal` (whatsapp|email), `avisos_hora`, `aviso_dia` (marcado ANTES de enviar: nunca 2 no dia), `wa_ultima` (gravado em `WhatsApp::receber`; < 23 h = janela grátis, manda a agenda com botões `pago:<id>`; senão `WhatsApp::enviar_modelo` com payload `agenda`; falhou → e-mail). WhatsApp: "bom dia/oi/hoje/agenda" → agenda; "ajuda/menu/?" → ajuda. Avisos são imprescindíveis (dono, 07/12). O "só Cloud API, sem coexistência" de 07/12 foi trocado em 08/12/2026 pela **coexistência** (com OK do dono), porque os códigos SMS e de ligação da Meta não chegavam no chip.
- **WhatsApp no ar (08/12/2026)**: número (71) 93618-5107, phone_id 1486243477905989, conta de mensagens CarteiraOK 4680097002237701, app Carteiraok 1468194394803398 (publicado; Política de Privacidade em carteiraok.com.br/privacidade/), usuário do sistema "Carteiraok Robo" 61596942137452 com token permanente, tudo no portfólio Fawkes. **Coexistência**: o app WhatsApp Business do chip continua funcionando e mostra as conversas; o dono precisa abrir o app pelo menos a cada 14 dias e nunca apagá-lo. Lições: (1) a Meta só entrega mensagens reais com o app **publicado** (em modo de teste, nada chega); (2) a coexistência só ativa quando, no painel do app (Configuração da produção → Adicionar novo número → código de acesso), o código é digitado em "Adicionar app de parceiro" no WhatsApp Business; até isso o número fica ON_PREMISE/DISCONNECTED, depois CLOUD_API/CONNECTED; (3) a assinatura da conta (`/{waba}/subscribed_apps`) e o webhook do app (`/{app}/subscriptions` com o token do app) foram feitos pelo servidor. Diagnóstico: opção `carteiraok_wa_ultimo_aviso`. Sobra na Meta: registro duplicado "Carteiraok" com o 5107 não verificado (1421523264387637), apagar só com OK e senha do dono.
- **0.5.0**: `Carteiraok_Tela` (modelo `public/tela.php` sem o tema para as páginas Painel, Entrar e capa `[carteiraok_inicio]`; CSS do tema é retirado nelas; ícones em `public/marca/`). Leitura em duas etapas: `Leitura::preparar` (confere e cria o documento "lendo") e `Leitura::processar` (IA, até 110 s), chamada depois de `Util::seguir_por_tras()` (litespeed_finish_request). Testado em 02/12/2026: o processo de fundo vive ~120 s na Hostinger; a página aberta é cortada em ~60 s. Status do documento: lendo → lido | erro → gravado/descartado; "lendo" com mais de 3 min vira erro na tela.
- **Cuidado (aprendido na 0.5.0)**: não criar página/post em `plugins_loaded` (o WordPress ainda não montou os links e o site cai com erro crítico). Migração que cria página roda em `init`.
- **Marca**: logo azul com "C" branco (`public/marca/carteiraok-logo.png`, fundo transparente). Cores: azul #0a3cf0, ciano #00c2ff, tinta #0b1220. Visual minimalista: fundo branco, cartões cinza-claro sem borda, abas em pílula; verde e vermelho só para dinheiro (sobrou/faltou).

- **0.28.0 (transferências)**: tabela `transferencias` (DB 12: de_id, para_id, data, valor_centavos, descricao, origem manual|whatsapp|extrato), classe `Carteiraok_Transferencias` (`transferir` recusa cartão, mesma conta e contas de titulares diferentes com código `donos`; `ja_existe` = mesmo par e valor, ±3 dias; `efeito_no_saldo` entra em `Carteira::saldo_meio`; `conta_pelo_texto` só aceita quando 1 conta combina). Fica fora de `lancamentos` de propósito (como `pagamentos`). Painel: `caixa_transferencias` no Mês, ações `transferir`/`apagar_transferencia`. WhatsApp: intenção `transferir` da IA (objeto `transferencia` com de/para meio_id), Desfazer com `transf`. Extrato: itens com `sentido` (saiu|entrou) e `outra_conta` → `Leitura::gravar_transferencias` (ainda não testado com um extrato real). Em `Privacidade::TABELAS`.
- **0.30.0 (captura do celular, melhoria 1 do PROJETO-Melhorias):** `Carteiraok_Captura`, rota `POST /carteiraok/v1/captura` (JSON `chave`, `texto`, `app_origem`, `data_hora`). Chave por pessoa: só o hash HMAC em user meta `carteiraok_captura_chave` (some com o usuário na exclusão LGPD); criada/trocada/desligada em Minha conta (`caixa_captura`, ações `captura_chave`/`captura_desligar`), mostrada uma vez por transient. `regras()` (valor, final4, parcelas) valem mais que a IA; a IA é `Rapido::interpretar` com o texto do aviso (tipo `texto`, conta no limite de frases); se a IA diz que não é lançamento, ignora mesmo com R$ no texto; só sem resposta da IA usa as regras sozinhas. Anti-duplicidade: transient do mesmo texto (30 min) e `ja_existe` (tipo, valor ou 1ª parcela, ±1 dia, mesmo meio ou sem meio). Grava `status = previsto`, `origem = captura` (fora do aviso do dia); a fatura confirma pelo `Leitura::ja_existe`. WhatsApp só na janela de 23 h (`wa_ultima`), botões `capok:<id>` / `capno:<id>` (apaga a compra inteira). Config `captura_ligada` (padrão 1). Dono usa **iPhone** (12/12/2026): Atalhos com automação Transação (Apple Pay) e Mensagem (SMS); o iOS não deixa ler notificação de app. Os projetos MCP e Localização (pré-requisitos no arquivo do dono) ainda não existem: o "a confirmar" usa o previsto. Por esse arquivo, **nada vai para produção sem OK do dono**.
- **0.31.0 (conector do Claude, PROJETO-MCP-CarteiraOK.md):** caminho B (decisão do dono 12/12/2026: sem MCP Adapter nem usuário à parte, porque o usuário extra ocuparia a vaga do 2º membro e não serve para clientes). `Carteiraok_MCP` = Streamable HTTP só JSON em `POST /carteiraok/v1/mcp` (GET/DELETE 405; notificação 202; lote aceito), ferramentas `f_<nome>` (lista em `ferramentas()`), reaproveitam `Lancamentos::gravar/editar/resumo_mes/faturas` e `Carteira::saldo_meio`; origem `claude`. `editar` do painel zera o meio se não vier: o MCP sempre manda o `meio_id` atual. `Carteiraok_OAuth` = OAuth 2.1 + PKCE S256 + cadastro dinâmico: `/.well-known/oauth-*` tratados em `init` pelo REQUEST_URI; tela Permitir em `/?carteiraok_oauth=autorizar` (template_redirect; sem login vai para Entrar com `pedido` guardado 30 min em transient, e `Conta::acao_entrar` volta para ela); códigos em transient 10 min, uso único; tokens `coka_` (24 h) e `cokr_` (180 dias, troca a cada uso), só o hash HMAC na tabela `conectores` (DB 13, em `Privacidade::TABELAS`); clientes na opção `carteiraok_oauth_clientes` (máx. 100, retorno só claude.ai/claude.com/anthropic.com/localhost). Config `mcp_ligado`. Minha conta: `caixa_claude`, ação `claude_desligar`. Manual em `CONECTOR-CLAUDE.md`. Conector confirmado funcionando no Claude do dono em 12/12/2026. Localização: ver 0.32.0.
- **0.32.0 (Localização e pendências, PROJETO-MCP-Localizacao.md, lista e 90 dias aprovados pelo dono 13/12/2026):** `Carteiraok_Localizacao`: rota `POST /carteiraok/v1/localizacao` (OwnTracks modo HTTP; Basic Auth com usuário `cok<user_id>` e senha cujo hash HMAC fica em user meta `carteiraok_local_senha`; aceita `?u=&p=` se o cabeçalho sumir; filtro `application_password_is_api_request` evita que o WordPress trate o Basic como senha de aplicativo). Liga por pessoa (`carteiraok_local_ligado`, padrão desligado) e geral (`local_permitido`). Desligado: responde `[]` sem gravar e `MCP::ferramentas($uid)` esconde onde_estou/historico_localizacao/distancia_ate. Grava só `_type=location`, precisão ≤200 m, sem repetir `tst`, ≤3000/dia; `registrado_em` em UTC (`bahia()` converte). Retenção diária (`reter_se_preciso` no 1º ponto do dia) pelo prazo da pessoa (`carteiraok_local_retencao`, 90). Endereço: Nominatim (1/s, cache 30 dias por 4 casas). `paradas()`: grupo a ≤150 m, vale com ≥5 min ou sem ponto por ≥10 min. `Carteiraok_Pendencias` (tabela `pendencias`): criar/abertas/fechar/juntar (shopping, `varios`)/`ja_registrado`; WP-Cron `carteiraok_pendencias` a cada 5 min (`carteiraok_5min`): expira em 48 h, 1ª pergunta em 40 min e 2ª em +3 h (conta mesmo se fora da janela de 23 h, para não perguntar atrasado), resumo às 20h (`carteiraok_pend_resumo`), silêncio `carteiraok_pend_silencio` "21-7", `carteiraok_pend_whatsapp`. `ao_receber`: parou a ≤150 m e está a >300 m há ≥5 min → pergunta já. WhatsApp: botões `pensim/penno/penja/pennada`; o transient `carteiraok_pend_aguarda_<uid>` (3 h) faz `receber` mandar a frase com o nome do lugar (`frase_com_lugar`) e `depois_da_frase` liga os lançamentos novos (origem whatsapp, ≤3 min). Lançamentos: `local_nome`, `local_endereco`, `lat`, `lon` (DB 14), via `Pendencias::marcar_local`; `MCP::lancar` é pública e põe a última posição (≤30 min) se o gasto é de hoje e veio sem local. Minha conta: `caixa_localizacao` (ações local_ligar/local_senha/local_desligar/local_config/local_apagar/pend_config). Manual em `CONECTOR-LOCALIZACAO.md`. Fora por ora: litros/preço por litro, `buscar_perto`, tela de tipo→categoria.
- **0.7.0**: tabela `pagamentos` (DB 6) = pagamento de fatura (cartão + mês + banco + data + valor). Fica fora de `lancamentos` de propósito: nunca entra em entrou/saiu/grade do ano; só desconta no `Carteira::saldo_meio`. Está em `Privacidade::TABELAS`.

## Logos dos bancos (0.8.0)

- `Carteiraok_Logos`: lista de 20 bancos (`BANCOS`, arquivos em `public/bancos/`, origem e ISPB no `LEIA.txt` de lá), reconhecimento pelo apelido (`pelo_apelido`), logo própria em `uploads/carteiraok-logos/<carteira>/<aleatório>.png` (128×128, conferida com getimagesize + editor do WP).
- `meios.instituicao` = banco escolhido ('bradesco'… ou 'outro'); vazio = reconhece pelo apelido. `meios.logo` = logo própria (ganha da lista).
- As marcas são dos bancos: usar só para o cliente identificar as próprias contas, nunca em propaganda do Carteiraok.

## Fixas (0.9.0)

- `recorrentes.frequencia` (mensal, bimestral, trimestral, semestral, anual; o mês de `inicio` é a primeira vez) e `recorrentes.automatico` (1 = no dia entra confirmado sozinho).
- `Lancamentos::gerar_fixas()` roda ao abrir o painel e termina com `confirmar_automaticas()`, que confirma as previstas automáticas cujo dia chegou. Não há cron: se ninguém abrir o painel, a confirmação acontece na próxima abertura (o saldo só aparece no painel).
- 13º = duas entradas anuais (nov e dez), atalhos na tela.
- Fixa em % das entradas (0.14.0, dízimo): `recorrentes.percentual` (DB 9). Não passa pelo laço normal de `gerar_fixas`; `recalcular_percentuais()` cria/muda/apaga a previsão de cada mês conforme a soma das entradas do mês (recebidas + previstas). Só mexe em linha `previsto` com `origem = 'fixa'`: pagar ou mudar o valor à mão (vira `origem = 'manual'`) congela. No Editar, "deste mês em diante" (0.14.1) chama `em_diante()`, que leva nome, grupo, de quem é (todos os meses seguintes) e meio/valor (só previstos; valor não, se a fixa é em %) para a fixa e os meses seguintes; a pergunta aparece quando muda qualquer campo com `data-original`. Na janela do Ano e no Pago ✓ o alcance é só do valor (`valor_em_diante`) e não aparece para fixa em %.
- Aba Ano (0.14.0): cada célula de grupo/subgrupo abre um `<dialog>` com os lançamentos dela (JSON `#cok-ano-itens` montado por `grade_ano()['itens']`, chave `tipo|grupo|mês`); ações `valor` (só o valor, com alcance) e `apagar`, que voltam para o Ano por `volta_ano`. "+ Lançar aqui" abre Lançar com `tipo`, `grupo` e `data` na URL.

## Como trabalhar neste projeto

1. A cada mudança: subir `CARTEIRAOK_VERSION` (e `CARTEIRAOK_DB_VERSION` se mudar tabela, com migração em `Carteiraok_DB::verificar_atualizacao`), atualizar o `LEIA-ME.md`, rodar `php -l` (não há PHP no Mac: `ssh hostinger /opt/alt/php83/usr/bin/php -l < arquivo.php`).
2. Segurança: nonces, `current_user_can`, `$wpdb->prepare`, escapar toda saída; **toda consulta filtra pela carteira do usuário** (nunca confiar em id vindo do navegador).
3. Novas tabelas com dados do cliente entram na exportação/exclusão LGPD.
4. Chaves de API só em `carteiraok_config` no banco; nunca no código, em commits ou em logs.
5. Commits pequenos, mensagem em português explicando o porquê.
6. Mostrar ao dono o resultado em linguagem de negócio.

## Servidor

- WordPress do Carteiraok: `~/domains/carteiraok.com.br/public_html` (criado pelo dono no hPanel em 01/12/2026; WordPress 7.1, tema Twenty Twenty-Five). Plugin ativo desde a 0.2.0.
- Implantação: `rsync -rlptc --exclude='.DS_Store' -e ssh carteiraok/ hostinger:domains/carteiraok.com.br/public_html/wp-content/plugins/carteiraok/` (sem `--delete`).
- WP-CLI: `ssh hostinger "/opt/alt/php83/usr/bin/php /usr/local/bin/wp --path=/home/u157550430/domains/carteiraok.com.br/public_html ..."`. Testes de lógica: `wp eval-file -` com um script pela entrada padrão, criando usuários de teste e apagando tudo no fim.

## Pendências do dono

- Busca no INPI do nome Carteiraok (classes 36 e 9).
- DNS apontado para a Hostinger em 01/12/2026 (propagação em andamento).
- Termos de Uso do Carteiraok (a Política de Privacidade está publicada desde 08/12/2026 em /privacidade/, página 3; o cadastro só pede o aceite quando os Termos também estiverem publicados e configurados). Revisar o texto da Política e trocar o e-mail de contato quando houver um do Carteiraok.
- WhatsApp: cadastrar forma de pagamento e fuso horário na conta do WhatsApp (sem isso, só responde quem escreve primeiro); criar o modelo `carteiraok_agenda` para o aviso do dia.

## Para o final (pedidos do dono, fazer antes de abrir para clientes)

- **Trilha de aprendizado no primeiro acesso** (dono, 03/12/2026): todo usuário novo passa por ela ao entrar pela primeira vez (cadastrar cartão/banco, mandar a primeira fatura, conferir, ver o mês). Inspiração: tour do primeiro acesso e "Primeiros passos que se marcam sozinhos" do Visaolance (`Arremate_Ajuda`, 0.53.0). Vale também para quem entra por convite.
- **Visão "planilha" + exportar no formato da planilha do dono** (dono, 03/12/2026): além da visão compacta, uma tela no jeito do Controle_FinanceiroRoni.xlsx (grupos nas linhas, meses nas colunas, totais) e botão para baixar em .xlsx nesse mesmo formato. A aba Ano já é a base dos números.
- **Redesenho do visual** (dono, 03/12/2026): "algo melhor, mas nada muito cheio de coisa". Ideias já discutidas: número principal grande (Sobrou) no topo do mês, navegação embaixo no celular, lista de lançamentos mais leve (tocar no item para editar).
