# Localização e pendências – Carteira OK

Entrega do PROJETO-MCP-Localizacao.md (versão 0.32.0 do plugin). O conector do Claude **continua o mesmo** (`https://carteiraok.com.br/wp-json/carteiraok/v1/mcp`): não é preciso remover nem adicionar nada no claude.ai. As ferramentas novas aparecem sozinhas (se não aparecerem, abra uma conversa nova).

## Como ligar

1. No painel: **Minha conta › Localização › Ligar a localização**. Aparecem o usuário (`cok` + número) e a senha do OwnTracks, uma vez só. Perdeu? Use **Nova senha**.
2. No iPhone: instale o **OwnTracks** (grátis). Em Ajustes do iPhone › OwnTracks › Localização, escolha **Sempre** e deixe **Localização Precisa** ligada.
3. No OwnTracks: **(i) › Settings**
   - **Mode**: HTTP
   - **URL**: `https://carteiraok.com.br/wp-json/carteiraok/v1/localizacao`
   - **Authentication**: ligado; **UserID** e **Password** do passo 1; **DeviceID**: `iphone`
4. No mapa do OwnTracks, modo **Significant** (pouca bateria; manda quando você anda uns 500 m). **Move** só quando quiser o caminho detalhado.
5. Toque em enviar (seta) e recarregue Minha conta: aparece a "Última posição".

Liga/desliga geral (para todos): Carteiraok › Configurações › Localização.

## Ferramentas no Claude

| Ferramenta | Quando aparece | O que faz |
|---|---|---|
| `onde_estou` | localização ligada | endereço aproximado, coordenadas, precisão, bateria, há quanto tempo; avisa se tiver mais de 30 min |
| `historico_localizacao` | localização ligada | paradas (5 min ou mais) com endereço, chegada e saída, até 7 dias por consulta |
| `distancia_ate` | localização ligada | distância em linha reta até um endereço ou coordenada |
| `criar_pendencia` | sempre | o Claude chama sozinho quando indica um lugar onde você pode gastar |
| `listar_pendencias` | sempre | abertas (48 h) e possíveis gastos não lançados (7 dias) |
| `concluir_pendencia` | sempre | lança (com nome e endereço do lugar), "não gastei" ou "já registrei" |

`lancar_despesa` também aceita `estabelecimento` e `endereco`. Com a localização ligada e sem local informado, um gasto de hoje guarda as coordenadas da última posição (se ela tiver até 30 min).

## Quem pergunta "gastou lá?"

- **Robô do WhatsApp**: 40 min depois da pendência, ou antes, se a localização mostrar que você parou perto do lugar (até 150 m) e saiu (mais de 300 m). Pergunta de novo 3 h depois e manda um resumo às 20h. Botões: Sim, registrar / Não gastei / Já registrei. "Sim" pede o valor e como pagou ("45 no Nubank") e lança pelo mesmo caminho das frases, com o nome do lugar. Em shopping, aceita vários gastos.
  - Só se você falou com o robô nas últimas 23 h (mensagem grátis da Meta). Nunca no horário de silêncio (padrão 21h às 7h). No máximo 2 perguntas por pendência antes do resumo.
  - Liga/desliga e horário de silêncio: Minha conta › Lugares que o Claude indicou.
- **O Claude**: ao abrir uma conversa, ele consulta `listar_pendencias` e pergunta das abertas.
- **Tarefas agendadas no Claude** (opcional, você cria no app do Claude): por exemplo às 11h, 15h e 20h, "consulte minhas pendências na Carteira OK e, se houver alguma aberta, me pergunte". A pendência respondida num canal fecha no outro.
- Sem resposta em 48 h, a pendência expira e vai para "Possíveis gastos não lançados", em Minha conta.

## Privacidade

- Por pessoa e **desligada por padrão**. Desligada, o endereço não grava nada e as ferramentas de localização somem do Claude. Desligar não apaga; apagar (tudo ou por período) é um botão à parte, só no painel.
- Posições apagadas sozinhas depois de **90 dias** (ajustável de 1 a 365 em Minha conta).
- Pontos com precisão pior que 200 m são descartados. Senha do OwnTracks guardada só como hash. Coordenadas nunca vão para o log.
- Endereço pelas coordenadas: OpenStreetMap (Nominatim), no máximo 1 consulta por segundo, cache de 30 dias.
- Posições e pendências entram na exportação e na exclusão de conta (LGPD). A localização de outras pessoas da família fica de fora.

## Diferenças em relação ao arquivo do projeto

- Endereço do OwnTracks em `carteiraok/v1/localizacao` (mesmo espaço do resto do plugin), em vez de `localizacao/v1/owntracks`.
- Liga/desliga por pessoa (cada membro decide sobre a própria localização), além do geral no admin. Isso substitui a capacidade `localizacao_ia`.
- Tipo de lugar → categoria: tabela fixa no código (posto → Combustível, restaurante → Restaurante/Alimentação etc.), sem tela de edição por enquanto.
- Litros e preço por litro, e `buscar_perto` (Google Places): ficam para depois.
