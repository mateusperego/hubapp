# EL AI - controle de tokens

Saldo **mensal único por empresa** do EL AI (assistente de IA do ERP Administrador).
A empresa é o **CNPJ do local logado** no Administrador, só dígitos/letras (14 posições), ou o **CPF** (11
dígitos) quando o local é produtor rural. Local sem documento válido fica com o EL AI desligado no próprio cliente.
O saldo renova no **dia 1º** (fuso America/Sao_Paulo). Limite `null` = sem limite.

Quem usa:

| Cliente | Token | Rotas |
|---|---|---|
| EL AI (Administrador, `uELAI_Tokens.pas`) | `ELAI_APP_TOKEN` | `cota`, `uso`, `consumo` |
| HelpDesk (`uCtrlELAITokens.pas`) | `ELAI_ADMIN_TOKEN` | `admin/*` (e as do app) |

Header: `Authorization: Bearer <token>`. Respostas `{"SUCCESS": true, ...}` ou
`{"SUCCESS": false, "erro": "..."}`: 400 dado inválido (inclui valor que o Postgres recusa, SQLSTATE 22xxx:
é do item, a fila do cliente o descarta), 401 token, 404 empresa sem registro (só no detalhe admin; `historico`
e `meses` de CNPJ sem registro devolvem lista vazia), 503 banco fora (a fila do cliente para e tenta depois),
500 erro interno. Datas/hora em `YYYY-MM-DD HH:MM:SS`, horário de Brasília.

## Situações

| situacao | Regra | O EL AI faz |
|---|---|---|
| `desativada` | `ia_ativa = false` | bloqueia tudo; botão flutuante não é criado; assistentes não rodam |
| `semLimite` | `limite_mensal` nulo | libera; indicador "Meu consumo de tokens" |
| `esgotado` | usado ≥ limite | bloqueia a próxima pergunta; assistentes rodam sem comentário da IA |
| `alerta` | usado ≥ 80% do limite | libera com faixa de aviso |
| `ok` | resto | libera |

## Rotas do app

### `GET /public/elai/{cnpj}/cota`
```json
{"SUCCESS":true,"situacao":"alerta","iaAtiva":true,"limite":2000000,"usadoEmpresa":1720000,
 "restante":280000,"percentual":86.0,"mes":"2026-11","renovaEm":"2026-12-01"}
```
`?nome=` (opcional): nome do local. **Empresa ainda sem registro é registrada aqui com o EL AI desligado**
(`ia_ativa` false, limite `ELAI_LIMITE_PADRAO`) e recebe `situacao: "desativada"`: aparece no HelpDesk e só usa
a IA depois que a EL Sistemas liberar lá. Já registrada: só completa o nome se estiver vazio.

### `POST /public/elai/{cnpj}/uso`
Um uso (ou lote `{"itens":[...]}`, até 500). Devolve a cota atualizada + `gravados`/`repetidos`.
O lote é **validado inteiro antes de gravar**: um item inválido devolve 400 (com o número do item) e nada é
gravado. Banco fora depois disso é 503; o cliente reenvia e o `uuid` impede somar duas vezes.
```json
{"uuid":"6f1c...","funcionario":15,"usuario":"MARIA SOUZA","dataHora":"2026-11-18T09:41:00-03:00",
 "tipo":"conversa","origem":"EL AI completo","pergunta":"Quanto vendi ontem?","resposta":"...",
 "sql":"SELECT ...","intencao":"vendas","tokensEntrada":1240,"tokensSaida":380,
 "cacheLeitura":3200,"cacheEscrita":0,"tempoMs":6400,"ok":true,"tipoErro":"",
 "idAssistente":null,"versaoSistema":"","sessao":"","nomeEmpresa":"COMERCIAL BOA VISTA LTDA"}
```
- `tipo`: `conversa` | `relatorio` | `painel` | `assistente`.
- Total = entrada + saída + cache leitura + cache escrita (o aquecimento do cache não é enviado).
- `uuid` repetido é ignorado (a fila do cliente reenvia). O uso conta no mês de `dataHora`.
- `dataHora` é do relógio da máquina: mais de **10 minutos** no futuro (relógio adiantado na virada do mês jogaria o
  uso no mês seguinte), de antes do mês anterior ou com mais de 35 dias vira a data do hub (as duas últimas com
  `error_log` "data suspeita"), para o consumo cair no mês corrente. `esgotou_em` de um uso atrasado nunca passa
  do fim do mês dele.
- Cortes: resposta 8.192 caracteres, pergunta/SQL 20 mil caracteres; o caractere NUL é retirado (o Postgres o
  recusa). O cliente não manda linhas de dados nem imagens.
- **Teto:** **5.000.000** tokens por uso (`TETO_TOKENS_USO`), acima do pior relatório legítimo (~3 milhões: 12 voltas
  de ferramenta relendo o cache). Acima disso o uso **não é recusado**: é gravado cortado no teto (proporcional entre
  os 4 campos), com `tipoErro = "teto"`, e o hub loga o valor enviado. Recusar faria o cliente descartar consumo real. `funcionario`, `tempoMs` e `idAssistente` fora da faixa de `integer` viram nulo.
- Uso de empresa ainda sem registro (raro: o `GET /cota` registra antes) a cria com a IA desligada, com `nomeEmpresa`.

### `GET /public/elai/{cnpj}/consumo?funcionario=N`
Cota + `diasRestantes`, `voce {tokens, usos}`, `outros {tokens}`,
`porUso [{tipo, tokens, qtd}]` (4 tipos), `ultimos [{uuid, dataHora, tipo, tokens}]` (5) e `atualizadoEm`.
**Sem o texto da pergunta** (ver Segurança): o EL AI completa "O que foi pedido" com o registro local dele, pelo `uuid`.

## Rotas admin (HelpDesk)

| Rota | Retorno |
|---|---|
| `GET /public/elai/admin/empresas?mes=YYYY-MM` | `limitePadrao` (`ELAI_LIMITE_PADRAO`, o que uma empresa nova recebe ao ser registrada), `planos [{codigo, nome, tokensMes}]` (ativos, na ordem) e `empresas [{cnpj, nome, clienteId, iaAtiva, plano, limite, usado, usos, percentual, situacao, ultimoUsoEm, esgotouEm}]` |
| `GET /public/elai/admin/empresas/{cnpj}?mes=` | cabeçalho, `limite/usado/restante/percentual/situacao/renovaEm/esgotouEm`, `porTipo[4]`, `porUsuario[]`, `usuariosNoMes`, `ritmo {mediaDia, dias, acabaEm, mesEncerrado}`, `ultimoUso`, `alteradoPor/alteradoEm` |
| `GET .../{cnpj}/historico?mes=&funcionario=&tipo=&busca=&pagina=` | `total`, `pagina`, `porPagina` (200), `itens[]` com pergunta, resposta, SQL e tokens detalhados |
| `GET .../{cnpj}/meses` | `meses [{mes, limite, usado, usos, percentual, esgotouEm}]` (12) |
| `PUT .../{cnpj}` | corpo `{"plano": "basico" \| null, "limiteMensal": 2000000 \| null, "iaAtiva": true, "clienteId": 1234, "nome": "...", "usuario": "PEDRO"}`; devolve o detalhe (com `plano`) |

O `PUT` cria a empresa (desligada, como no 1º acesso; o próprio PUT aplica a chave pedida e registra no log)
se o EL AI dela ainda não chamou o hub (permite liberar antes do 1º acesso), grava cada
mudança em `elai_empresa_log` e aplica o limite novo ao mês corrente. `iaAtiva` é obrigatório e precisa ser
booleano: `null` ou `""` dá 400 (antes desligava a IA).

**Planos** (`elai_plano`, migration `003_elai_planos.sql`; nome e tokens, sem preço): com `plano` no `PUT` o limite
sai do plano e `limiteMensal` é ignorado; `plano` null ou ausente = personalizado (vale `limiteMensal`, null = sem
limite). A troca de plano vai para `elai_empresa_log` (campo `plano`). Mudar os tokens de um plano: ver o comentário
da migration (as empresas do plano precisam do `UPDATE` junto).

Mês passado na lista e no detalhe: vale o limite gravado na linha daquele mês em `elai_consumo_mes`, inclusive
`NULL` (estava sem limite). Só um mês sem linha (sem uso) mostra o limite atual da empresa.

## Segurança (decisão registrada)

O `ELAI_APP_TOKEN` vai embutido no executável do Administrador e deve ser tratado como **público**: quem o extrair e
souber um CNPJ consegue chamar as rotas do app em nome de qualquer empresa. Decisão (01/12/2026): manter uma chave
única do app, sem chave por empresa, com estas travas:

- **Nenhum texto de uso sai pelas rotas do app.** `/consumo` devolve só tipo, data, tokens e `uuid`; pergunta,
  resposta e SQL só saem nas rotas `admin` (`ELAI_ADMIN_TOKEN`, que fica só no HelpDesk interno).
- **Teto de 5.000.000 tokens por uso** (grava cortado, marcado `teto`). Não impede que alguém esgote o saldo de outra empresa com muitas chamadas,
  mas impede que uma chamada só faça isso, e o abuso aparece no histórico do HelpDesk (usuário/origem forjados).
- Limite e chave "IA ativa" só mudam com o token admin.

Riscos que continuam (aceitos até existir chave por empresa): registrar uso falso (consumir saldo ou poluir o
histórico de outra empresa), ler a situação/percentual da cota de outro CNPJ e **registrar CNPJs inventados**
(o `GET /cota` registra qualquer documento de 11/14 posições, desligado, com o `?nome=` enviado; o dígito
verificador não é conferido de propósito: um local com CNPJ digitado errado precisa entrar desligado, e não
ficar de fora do controle). Lixo assim aparece na lista do HelpDesk como "IA desligada" e não consome nada. A troca para uma chave por empresa
fica concentrada em `ElaiTokensController::autorizado` e em `uELAI_Tokens.Requisitar`.

## Banco

`database/migrations/001_elai_tokens.sql` (idempotente):

```bash
psql "host=... dbname=... user=..." -f database/migrations/001_elai_tokens.sql
```

Precisa da extensão `pdo_pgsql` no PHP do nó Apache (`php -m | grep pgsql`).
Variáveis: `ELAI_PG_HOST`, `ELAI_PG_PORT`, `ELAI_PG_DB`, `ELAI_PG_USER`, `ELAI_PG_PASSWORD`,
`ELAI_APP_TOKEN`, `ELAI_ADMIN_TOKEN`, `ELAI_LIMITE_PADRAO`.

## Teste rápido (homologação)

```bash
H=https://<hub>; C=12345678000190
curl -s -H "Authorization: Bearer $ELAI_APP_TOKEN" $H/public/elai/$C/cota
curl -s -X POST -H "Authorization: Bearer $ELAI_APP_TOKEN" -H "Content-Type: application/json" \
  --data '{"uuid":"11111111-2222-3333-4444-555555555555","funcionario":15,"usuario":"TESTE","tipo":"conversa","pergunta":"teste","tokensEntrada":100,"tokensSaida":50,"ok":true}' \
  $H/public/elai/$C/uso        # repetir: "repetidos":1 e o total não muda
curl -s -X PUT -H "Authorization: Bearer $ELAI_ADMIN_TOKEN" -H "Content-Type: application/json" \
  --data '{"limiteMensal":1000,"iaAtiva":true,"usuario":"TESTE"}' $H/public/elai/admin/empresas/$C
curl -s -H "Authorization: Bearer $ELAI_APP_TOKEN" $H/public/elai/admin/empresas   # 401
```
