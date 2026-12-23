# Conector dos assistentes de IA – Carteira OK

Desde a 0.58.0 (22/12/2026) serve para qualquer assistente com MCP, não só o Claude.

Entrega do PROJETO-MCP-CarteiraOK.md (versão 0.31.0 do plugin). Caminho B, aprovado pelo dono em 12/12/2026: o próprio plugin fala o protocolo MCP, e cada pessoa liga o Claude à **própria** carteira pelo login do Carteiraok (OAuth). Não há usuário à parte, senha de aplicativo ou plugin extra.

## Endereço do conector

`https://carteiraok.com.br/wp-json/carteiraok/v1/mcp`

## Como ligar (o que o dono faz)

1. No Claude (claude.ai ou app), abra **Configurações › Conectores › Adicionar conector personalizado**.
2. Nome: `Carteira OK`. URL: o endereço acima. Não precisa preencher nada em "Configurações avançadas".
3. **Adicionar** › **Conectar**. Abre a tela do Carteiraok: entre com o e-mail e a senha de sempre e toque em **Permitir**.
4. Pronto. Em uma conversa, peça por exemplo: "quanto gastei com combustível este mês?", "lança 85 de almoço hoje no cartão itaú", "qual meu saldo?", "me mostra os 10 últimos lançamentos".

O passo a passo também está no painel, em **Minha conta › Assistentes de IA**, com a lista de conexões ativas e o botão **Desligar** (corta o acesso na hora).

## Ferramentas

| Ferramenta | O que faz |
|---|---|
| `consultar_saldo` | saldo de cada banco/dinheiro e total; fatura deste mês e do próximo de cada cartão |
| `listar_lancamentos` | por período, categoria (com subgrupos), tipo, conta e busca na descrição; 20 por padrão, até 100 |
| `resumo_por_categoria` | receitas, despesas, investimentos, sobrou e despesas por categoria num mês ou período (até 24 meses) |
| `listar_categorias_e_contas` | categorias, contas (cartão com final e dias) e pessoas/empresas válidas |
| `lancar_despesa` | grava gasto (categoria obrigatória e existente; conta, parcelas no cartão, de quem é, vou receber de volta) |
| `lancar_receita` | grava entrada |
| `editar_lancamento` | corrige lançamento dos últimos 30 dias (só os campos enviados; pode marcar previsto como pago) |

| `contas_a_vencer`, `resumo_semanal` | agenda e resumo da semana |
| `criar_pendencia`, `listar_pendencias`, `concluir_pendencia` | lugares indicados |
| `onde_estou`, `historico_localizacao`, `distancia_ate` | só com a Localização ligada |
| `consultar_orcamento`, `definir_orcamento` | limites por categoria |
| `parcelar_compra` | divide compra à vista dos últimos 30 dias |
| `marcar_fatura_paga`, `registrar_transferencia` | só anotam; não movimentam dinheiro |
| `desfazer_lancamento` | apaga só o que assistente lançou para a mesma pessoa em 24 h |

## O que a pessoa escolhe

Cada conexão tem grupos de funções (`Carteiraok_MCP::FUNCOES`): Consultar, Lançar, Corrigir, Orçamento e Anotar lugares vêm marcados; Localização, Fatura/transferência e Desfazer vêm desmarcados. "Desligar todos" corta o acesso sem apagar as conexões. Conexões antigas seguem com o que tinham.

## Outros assistentes

- Pelo login: Claude, ChatGPT, Muse (Meta), Grok, Perplexity, Mistral (lista em `Carteiraok_OAuth::RETORNOS`).
- Pela chave (Bearer `cokm_...`): criada em Minha conta, aparece uma vez, só o hash fica no banco, vence com 180 dias sem uso.

Fora desta versão: apagar lançamentos em geral e mexer em configurações.

## Regras

- Fuso America/Bahia; valores em reais com ponto na API (gravados em centavos, como todo o Carteiraok).
- Valor zero ou negativo é recusado. Categoria, conta e pessoa precisam existir: o erro devolve a lista das válidas.
- Lançamento igual (valor, descrição, data, tipo) nos últimos 2 minutos é recusado, a não ser com `confirmar_duplicado: true`.
- Gravação pelas mesmas funções do painel e do WhatsApp, com `origem = claude` e `lancado_por` = a pessoa conectada. Data futura entra como prevista.
- Cada gravação e correção fica no log (ferramenta, id, carteira), sem credencial.

## Segurança

- Login OAuth 2.1 com PKCE (S256) e cadastro automático do cliente. Endereços de retorno aceitos: só os de `RETORNOS` e localhost (MCP Inspector).
- Token de acesso vale 24 h e é renovado sozinho (renovação vale 180 dias e troca a cada uso). Só o hash dos tokens fica no banco (tabela `conectores`, DB 13), e ela entra na exclusão de conta (LGPD).
- O token só vale para a carteira de quem autorizou. Se a pessoa sair da carteira, para de valer.
- Liga/desliga geral: Carteiraok › Configurações › Conector dos assistentes de IA.

## Endereços técnicos

- Metadados: `/.well-known/oauth-protected-resource` e `/.well-known/oauth-authorization-server`
- Tela Permitir: `/?carteiraok_oauth=autorizar`
- Cadastro, token e revogação: `/wp-json/carteiraok/v1/oauth/registrar`, `/token`, `/revogar`
