# Carteiraok – manual

Controle financeiro do dono de pequeno negócio: o bolso dele e o caixa das empresas, sem misturar.

## Versões
- **0.14.1 (06/12/2026)** – **"Só este mês ou daqui pra frente" vale para tudo da fixa:** no Editar de um mês de fixa, mudar o nome, o grupo, de quem é ou o banco/cartão (não só o valor) pergunta se é só aquele mês ou deste mês em diante. "Daqui pra frente" grava na fixa e nos meses seguintes: nome, grupo e de quem é mudam em todos; valor e banco/cartão só nos ainda previstos. No dízimo, o valor continua sendo o % das entradas.
- **0.14.0 (06/12/2026)** – **Dízimo (fixa em % das entradas):** em Fixas, uma conta pode ser "% de tudo que entrou no mês" (atalho **Dízimo (10%)**). Todo mês o valor é 10% das entradas daquele mês, recebidas e previstas, e acompanha quando uma entrada muda, entra ou sai; depois de marcado como pago, não muda mais. Mês sem entrada não tem dízimo. **Aba Ano editável:** toque num valor da tabela e abre uma janela com o que está nele: mude o valor (numa fixa, escolhe "só este mês" ou "daqui pra frente"), apague, abra a edição completa ou use "+ Lançar aqui" (já vem com o grupo e o mês). Novos atalhos de contas fixas: Aluguel, Energia, Água, Internet, Escola, IPVA.
- **0.13.0 (06/12/2026)** – **Fixa com valor novo:** ao mudar o valor de uma fixa no Editar ou no "Pago ✓" do mês, aparece a pergunta "Só este mês" ou "Deste mês em diante". "Deste mês em diante" muda o valor da fixa e dos meses seguintes que ainda estão previstos; os meses já confirmados não mudam. Se o valor não mudou, a pergunta não aparece.
- **0.12.0 (06/12/2026)** – **Fixas em qualquer ano:** ao abrir um ano (ou mês) mais à frente, as fixas daquele período são montadas na hora, sem buraco, até 10 anos à frente (antes só iam 12 meses). **Campos só com o que cabe:** valor e saldo aceitam números, vírgula, ponto e "-" no começo (colar "R$ 1.234,56" vira "1.234,56"); dia, parcelas e final do cartão só números (teclado de números no celular); nome de pessoa só letras (empresa pode ter números); WhatsApp números e ( ) + -. Descrições e apelidos aceitam letras e números.
- **0.11.0 (03/12/2026)** – **"Repete?" no Lançar.** Ao lançar uma entrada ou saída, escolha se repete (todo mês, a cada 2/3/6 meses, uma vez por ano) e "eu confirmo" ou "entra sozinho". O lançamento é gravado e vira uma fixa (aba Fixas) com o mesmo dia da data: os próximos meses aparecem sozinhos, sem duplicar o deste mês. O deste mês entra confirmado se a data já chegou. Parcelado não repete (avisa).
- **0.10.0 (03/12/2026)** – **Grupo e "de quem é" escolhidos pelo que você escreve** (Lançar, Editar e Fixas). Enquanto digita a descrição, o app: 1) repete o grupo e a pessoa de quando você já lançou algo com essa descrição; 2) acha o nome de uma pessoa/empresa cadastrada ("Salário de Pami" ou "Pamy" → Pamila); 3) reconhece palavras comuns (luz/Coelba → Energia, posto/Shell → Combustível, Netflix → Assinaturas, salário/pró-labore → entrada). Se precisar, troca sozinho entre entrada e saída. O campo escolhido pisca em azul. Nunca troca o que você escolheu com a mão; salário e pró-labore ficam com a pessoa que recebe, mesmo com o nome da empresa na descrição.
- **0.9.0 (03/12/2026)** – Aba **Fixas** (antes "Contas fixas") separada em **Entradas fixas** e **Contas fixas**, em cards com a logo do banco. Cada uma tem **repetição** (todo mês, a cada 2, 3 ou 6 meses, uma vez por ano), **dia que cai na conta / vence**, **banco em que cai** e **quando chegar o dia: "eu confirmo" ou "entra sozinho"** (já conta no saldo). Atalhos para Salário, Pró-labore, 13º (1ª parcela em novembro, 2ª em dezembro), Férias e Aluguel recebido. Agora dá para **editar** uma fixa (os meses futuros ainda não confirmados são refeitos). DB 8: recorrentes.frequencia e recorrentes.automatico.
- **0.8.0 (03/12/2026)** – **Logos dos bancos.** O app reconhece o banco pelo apelido ("Bradesco Pamy", "Cartão Nu", "Itaú Roni") e mostra a logo nos cards, em "Nos bancos hoje" e em "Faturas deste mês". No cadastro e no Editar há a lista dos 20 bancos mais usados com a logo (escolher um preenche o apelido) e "Outro" com **logo própria** (PNG/JPG/WEBP até 2 MB, reduzida para 128×128, vale só para a carteira; apagada ao trocar, ao apagar o banco ou ao excluir a conta). Logos da lista: repositório rzmt/logos-bancos-br (MIT), em public/bancos/. DB 7: coluna meios.logo; meios.instituicao guarda o banco escolhido.
- **0.7.2 (03/12/2026)** – Cadastros em **cards**, separados em Bancos (com o total), Cartões e Dinheiro: 3 colunas no computador, 2 no tablet, 1 no celular (nome e saldo na mesma linha). Editar, Acertar saldo e Apagar no rodapé de cada card; o formulário abre dentro do card. O formulário de novo banco/cartão fica recolhido em "+ Adicionar" depois do primeiro cadastro.
- **0.7.1 (03/12/2026)** – Cadastros: **Editar** banco/cartão/dinheiro (apelido, final, dias da fatura, de quem é) e **Apagar**. Só apaga se ainda não tiver lançamento, pagamento de fatura ou conta fixa; se tiver, esconde (some das listas, histórico intacto) e explica. Mudar os dias do cartão vale para as próximas compras.
- **0.7.0 (03/12/2026)** – pagamento de fatura pelo banco: na fatura (aba Cartões → toque no valor) ou pela lista "Faturas deste mês" na tela do Mês, botão **Paguei** (valor já preenchido, banco e data; aceita pagar em partes, e Desfazer). Tira do saldo do banco, mas não conta como gasto de novo (as compras já contaram no mês da fatura). Fatura quitada ganha ✓.
- **0.6.0 (03/12/2026)** – saldo inicial de banco e dinheiro: no cadastro ("Saldo hoje" + data) e em "Acertar saldo" depois. Não conta como "entrou". Saldo atual = saldo informado + entradas − saídas e investimentos lançados nesse banco depois da data (o saldo do dia já inclui o próprio dia). Tela do Mês mostra "Nos bancos hoje" com o total. Cadastro abre em Banco.
- **0.5.0 (03/12/2026)** – visual novo, minimalista, com a logo (azul #0a3cf0); Painel, Entrar e a capa do site em tela própria, sem o tema; ícone no navegador e no celular; capa em carteiraok.com.br. Leitura por trás: o cliente envia, vê "Lendo seu arquivo…" e a tela atualiza sozinha (fatura do Bradesco de 4 páginas e 139 linhas leva ~85 s; a hospedagem só deixa a página aberta ~60 s, mas o processo de fundo vive ~120 s). Conferência compara o total com gastos menos estornos. Fatura com cartão adicional = uma fatura só, no cartão principal.
- **0.4.1 (02/12/2026)** – primeiro teste real com a IA: frases certas em ~1 s; fatura de 10 linhas lida certa em ~20 s. A escolha automática passa a preferir o gemini-3.5-flash (leitura) e o 3.5-flash-lite (frases): o 3.8-flash levou até 126 s, além do corte de ~60 s da hospedagem, e o modo "pensar pouco" esqueceu os encargos.
- **0.4.0 (02/12/2026)** – editar lançamento (na compra parcelada, nome/grupo/quem valem para todas as parcelas, o valor só para a escolhida); WhatsApp pronto para ligar (frase, áudio, foto e PDF; resumo do mês; botão Desfazer); aba Pessoas com "Baixar meus lançamentos" (planilha) e "Excluir minha conta".
- **0.3.0 (02/12/2026)** – leitura pela IA: o cliente manda PDF ou foto da fatura, nota, comprovante ou extrato em "+ Lançar"; confere e grava. Tela Carteiraok no wp-admin (chave do Gemini, limite de leituras, uso da IA, registro).
- **0.2.2 (02/12/2026)** – "De quem é" já vem com a pessoa que está lançando; "Sobrou (antes de investir)" quando há investimento no mês.
- **0.2.1 (02/12/2026)** – correção: grupos e contas fixas de Investimento não eram gravados (campo curto demais); migração cria os grupos de Investimentos que faltaram.
- **0.2.0 (01/12/2026)** – entrar e criar conta, convite da segunda pessoa, painel com Mês, Lançar, Ano, Cartões, Contas fixas, Cadastros e Pessoas.
- **0.1.0 (01/12/2026)** – esqueleto: tabelas, configurações, carteira com grupos padrão.

## Como o cliente usa
1. **Criar conta** (página Entrar → Criar conta): nome, e-mail, WhatsApp e senha. A carteira já nasce com grupos prontos (Moradia, Alimentação, Automóvel, Saúde, Impostos, Investimentos...).
2. **Cadastros**: cartões (apelido, 4 últimos números, dia de fechamento e de vencimento), bancos e dinheiro; pessoas e empresas ("de quem é"); grupos e subgrupos (criar ou esconder).
3. **Contas fixas**: aluguel, energia, diarista, pró-labore... Viram lançamentos *previstos* nos próximos 12 meses. Na aba Mês, o botão "Pago ✓" confirma (dá para corrigir o valor). Mudar o valor de uma conta fixa refaz os previstos futuros.
4. **Lançar**: saída, entrada ou investimento. No cartão, informe o valor total e o número de parcelas: cada parcela cai na fatura certa, pelo dia de fechamento. "Vou receber de volta" marca gasto da empresa ou de outra pessoa (aparece como "a receber").
5. **Mês**: entrou, saiu, sobrou, quanto já está comprometido nos cartões nos próximos 6 meses, para onde foi o dinheiro, de quem é cada gasto, lista de lançamentos.
6. **Ano**: a grade da planilha (grupos × meses, subgrupos abrem ao tocar), resultado antes e depois de investir e acumulado.
7. **Cartões**: total de cada fatura nos próximos 12 meses; tocar num valor mostra as compras daquela fatura.
8. **Pessoas**: o dono gera um link de convite (vale 7 dias, uma vez) para a segunda pessoa criar a conta dela e lançar na mesma carteira.

## Leitura pela IA (0.3.0)
- Em **+ Lançar → Mande a fatura, a nota ou o extrato**: PDF ou foto (até 15 MB). A IA (Gemini) devolve os itens; nada é gravado antes da conferência.
- **Conferência**: cartão ou banco já sugerido pelo final de 4 dígitos e pelo nome do banco; mês da fatura pelo vencimento; cada item com grupo e "de quem é" sugeridos. Dá para corrigir descrição, valor, grupo e quem, e desmarcar o que não deve entrar.
- **Sem duplicar**: parcela que já estava prevista (ex.: 4/10, lançada junto com a 3/10 na fatura anterior) é confirmada; gasto igual já lançado aparece como "já lançado" e vem desmarcado. O mesmo arquivo enviado de novo é recusado.
- **Não é gasto**: pagamento de fatura e transferência entre contas próprias vêm desmarcados (o gasto já está no cartão). Estorno também vem desmarcado.
- **Aprende**: descrição parecida com uma já classificada (mesmas duas primeiras palavras) usa o mesmo grupo e o mesmo "de quem é" ("como da última vez"), sem gastar IA.
- **Privacidade**: o arquivo não é guardado; depois de gravar, do envio fica só um resumo (tipo, emissor, quantos itens). PDF com senha é recusado com instrução para tirar a senha.
- **Custos**: cada leitura fica em `ia_uso` (tokens, modelo, tempo). Limite padrão: 30 leituras por carteira por dia (Carteiraok → Configurações).

## WhatsApp (0.4.0, desligado até ter número próprio)
- Frase ou áudio ("gastei 80 no mercado no Nubank", "recebi 2 mil do cliente João") é lançado na hora, com botão **Desfazer** (vale 2 dias). Sem cartão/banco dito, fica sem "pago com"; "De quem" é quem mandou.
- Foto ou PDF (fatura, nota, extrato): a IA lê e mostra o resumo com **Gravar tudo** / **Descartar**. Se não souber de qual cartão é, manda o link para conferir no painel.
- "resumo" devolve o mês até agora; "oi" ou "ajuda" explica o uso. Número que não é de nenhum cliente recebe o link de cadastro.
- O número é reconhecido pelos 8 últimos dígitos + DDD (com ou sem 55 e com ou sem o 9).
- Para ligar: wp-admin → Carteiraok → WhatsApp: token permanente, ID do número, chave secreta do app, marcar "Robô ligado". No app da Meta, webhook com a URL e o código mostrados na tela, campo `messages`.

## Seus dados (LGPD, 0.4.0)
- Aba Pessoas → **Baixar meus lançamentos**: planilha CSV que abre no Excel (vírgula nos centavos, acentos certos).
- **Excluir minha conta** pede a senha e a palavra EXCLUIR. Dono: apaga a carteira inteira e a conta de quem participa. Participante: só sai; os lançamentos ficam com o dono. Conta de administrador não é excluída por ali.

## Regras importantes
- Dinheiro em centavos (inteiro). Do cartão só os 4 últimos números.
- Fatura: compra até o dia de fechamento entra no ciclo do mês; depois, no seguinte. Se o vencimento é antes do fechamento no calendário (fecha 28, vence 5), a fatura vence no mês seguinte ao ciclo.

## Instalação
Enviar `carteiraok/` para `wp-content/plugins/carteiraok` do site carteiraok.com.br e ativar. A ativação cria as tabelas e as páginas Entrar (`/entrar/`) e Minha carteira (`/minha-carteira/`).
