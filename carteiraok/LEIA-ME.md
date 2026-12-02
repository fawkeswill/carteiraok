# Carteiraok – manual

Controle financeiro do dono de pequeno negócio: o bolso dele e o caixa das empresas, sem misturar.

## Versões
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

## Regras importantes
- Dinheiro em centavos (inteiro). Do cartão só os 4 últimos números.
- Fatura: compra até o dia de fechamento entra no ciclo do mês; depois, no seguinte. Se o vencimento é antes do fechamento no calendário (fecha 28, vence 5), a fatura vence no mês seguinte ao ciclo.

## Instalação
Enviar `carteiraok/` para `wp-content/plugins/carteiraok` do site carteiraok.com.br e ativar. A ativação cria as tabelas e as páginas Entrar (`/entrar/`) e Minha carteira (`/minha-carteira/`).
