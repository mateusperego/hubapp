# HubApp

## Visão geral
Backend PHP multiuso hospedado no Jelastic que serve de hub para os apps: armazena/entrega JSON do Agro Produtor, gera e serve PDFs de DANFE, envia push (FCM), serve imagens e logos, integra LetsSign e guarda backups dos vendedores. Inclui um relay WebSocket (Workerman) de suporte remoto entre o painel `el_monitor_apps` e o app `adm_vendas`.

## Stack e versões
- PHP 7.4+ (vanilla, sem framework; do CLAUDE.md), Apache com mod_rewrite
- Composer (PSR-4 `HubApp\` → `src/`); versões do `composer.lock`:
  - `nikic/fast-route` v1.3.0 (roteamento)
  - `workerman/workerman` v4.2.1 (relay WebSocket)
  - `nfephp-org/sped-da` dev-master (DANFE)
  - `firebase/php-jwt` v7.0.2, `guzzlehttp/guzzle` 7.10.0, `vlucas/phpdotenv` v5.6.3
- Persistência em arquivos sob `storage/`; a única exceção é o controle de tokens do EL AI, em Postgres (Jelastic, `pdo_pgsql`)

## Estrutura de pastas
- `public/index.php` — front controller + todas as rotas (FastRoute); `public/.htaccess` reescreve para ele
- `.htaccess` (raiz) — bloqueia acesso HTTP a `.env`, `config/`, `storage/`, `src/`, `bin/`, `vendor/` (o DocumentRoot no Jelastic é a raiz do projeto, por isso as rotas têm prefixo `/public/`)
- `bin/relay.php` — daemon WebSocket do relay de suporte (CLI, fora do Apache)
- `src/Controllers/` — handlers (AgroProdutor, Danfe, PushNotification, Backup, Image, Logo, LetsSign)
- `src/Services/` — regra de negócio (JsonStorage, Danfe, BackupStorage, Image, Logo, LetsSign)
- `src/Relay/` — protocolo do relay (Handshake, Envelope, registries, MirrorRouter)
- `src/Helpers/` — `EnvHelper`, `RequestHelper`, `ResponseHelper`; `src/Auth/GoogleOAuth.php`, `src/Firebase/FcmClient.php`; `src/bootstrap.php`
- `config/firebase/{cnpj}/{app}/firebase.php` — config Firebase por cliente (chave privada vem do ambiente)
- `storage/` — runtime (json, pdf, imagens, logos, backups, logs); não versionado
- `docs/relay-protocol.md` — contrato do relay
- `vendor/` — versionado de propósito (deploy por `git pull`)

## Comandos
```bash
composer install              # dependências (vendor/ já vem versionado)
php bin/relay.php start       # relay em primeiro plano
php bin/relay.php start -d    # relay como daemon
php bin/relay.php status
php bin/relay.php stop
```
- Testes automatizados: A preencher pelo Lucas (não há suíte no repositório).

## API / Backend
- API Delphi: Não se aplica (o hubapp é o backend). Recebe dados do servidor Delphi `/Volumes/192.168.254.200/ELINFO/Agil_Coletas_Server` (somente leitura; `AgilColetas.dpr`, unit `Classes/uCtrlAppAgroProdutor.pas`), que faz `setjson` e `danfe/.../gerar`.
- Consumidores: `agro_produtor` (agroprodutor + danfe), `adm_vendas` (logos, backups, relay), `el_monitor_apps` (relay + listagem/download de backups).
- Rotas (`public/index.php`):
  - DANFE: `POST /public/danfe/{apelido}/{moduleName}/gerar`; `GET /public/danfe/{apelido}/{moduleName}/pdf/{clifor}/{dataMov}`
  - Agro Produtor: `POST /public/agroprodutor/{apelido}/{moduleName}/setjson[/{campoChave}]`; `GET .../{moduleName}/getjson[/{jsonName}]`; `POST .../{moduleName}/register`; `POST .../{moduleName}/validate`; `GET /public/agroprodutor/{apelido}/auth/list`; `DELETE /public/agroprodutor/{apelido}/auth/delete`
  - Push: `POST /public/push/{cnpj}/{app}/send` · `/send-multi` · `/topic`
  - Backups: `POST /public/backups/{cnpj}/{sellerId}/upload`; `GET /public/backups/{cnpj}/{sellerId}`; `GET /public/backups/{cnpj}/{sellerId}/download/{file}`
  - Imagens: `POST /public/images/upload`; `GET /public/images/{cnpj}`; `GET|DELETE /public/images/{cnpj}/{codigo}`
  - Logos: `GET /public/logos/{cnpj}` (ETag / `If-None-Match`)
  - LetsSign: `POST /public/letssign/sign` · `/sign-upload`; `GET /public/letssign/download/{documentId}` · `/status/{documentId}`
  - EL AI (tokens): `GET /public/elai/{cnpj}/cota`; `POST /public/elai/{cnpj}/uso`; `GET /public/elai/{cnpj}/consumo?funcionario=N`; admin: `GET /public/elai/admin/empresas?mes=`; `GET|PUT /public/elai/admin/empresas/{cnpj}`; `GET .../{cnpj}/historico`; `GET .../{cnpj}/meses` (contrato em `docs/elai-tokens.md`)
  - Relay: WebSocket `wss://<domínio>/relay` (Apache `mod_proxy_wstunnel` → Workerman local); contrato em `docs/relay-protocol.md`
- Autenticação:
  - Backups: header `Authorization` comparado ao `RELAY_TOKEN` (`BackupController::authorized`).
  - Relay: mensagem `hello` com `role` (`panel`/`seller`) e `token` (= `RELAY_TOKEN`) em até 10 s; `RELAY_SELLER_ALLOWLIST` restringe `seller_id`.
  - Agro Produtor: `validate` confere `CNPJCPF`/`PASSWORD` contra o arquivo do módulo `auth`; as demais rotas agroprodutor, danfe, imagens e logos são abertas.
  - EL AI (tokens): header `Authorization: Bearer` com `ELAI_APP_TOKEN` (Administrador) ou `ELAI_ADMIN_TOKEN` (HelpDesk; único que acessa `/admin/`) — `ElaiTokensController::autorizado`.
  - Push: service account Firebase por cliente (`GoogleOAuth` + `FcmClient`).
- Variáveis de ambiente (nomes, em `.env.example`): `COPTIL_FIREBASE_PRIVATE_KEY`, `COOPROLAT_FIREBASE_PRIVATE_KEY`, `RELAY_TOKEN`, `RELAY_PORT`, `RELAY_BIND`, `RELAY_SELLER_ALLOWLIST`, `ELAI_PG_HOST`, `ELAI_PG_PORT`, `ELAI_PG_DB`, `ELAI_PG_USER`, `ELAI_PG_PASSWORD`, `ELAI_APP_TOKEN`, `ELAI_ADMIN_TOKEN`, `ELAI_LIMITE_PADRAO`. Ler sempre via `HubApp\Helpers\EnvHelper` (`get`/`required`), nunca `$_ENV` direto.

## Convenções do código
- Namespace `HubApp\` (PSR-4); controllers finos chamando services estáticos; respostas via `ResponseHelper` (JSON por padrão).
- Segmentos de rota que viram caminho em `storage/` são validados (`JsonStorageService::nomeDeArquivoValido`) contra path traversal.
- Erros no formato `{"SUCCESS": false, "erro": ...}`; 404/405 do roteador usam `error`.
- Fatal do PHP é logado em `storage/logs/fatal_<data>.log` e vira 500 JSON (shutdown handler em `public/index.php`).
- `setjson` rejeita o lote inteiro se houver registro inválido (nada é gravado).
- Comentários e mensagens em português.

## Banco de dados
- Postgres (Jelastic) só para os tokens do EL AI: `src/Database/Postgres.php`, migrations em `database/migrations/` (aplicar com `psql -f`; idempotentes). Tabelas `elai_empresa`, `elai_uso`, `elai_consumo_mes`, `elai_empresa_log`.
- Demais dados em arquivos: `storage/json/{apelido}/{moduleName}/`, `storage/pdf/{apelido}/{moduleName}/{clifor}/{dataMov}.pdf`, `storage/xml/`, `storage/images/`, `storage/logos/`, `storage/backups/{cnpj}/{sellerId}/`, `storage/logs/`.
- `storage/` precisa de volume persistente no Jelastic e não é versionado.

## Deploy
- Jelastic, nó Apache, deploy por `git pull` (por isso `vendor/` é versionado; logs/pid do Workerman ficam no `.gitignore`).
- Variáveis de produção: painel Jelastic > nó Apache > Additionally > Variables > Apply + restart do nó (não existe `.env` em produção).
- Relay: processo CLI que não herda as Variables do nó; lê um arquivo de ambiente próprio fora do webroot (ver `docs/relay-protocol.md`).

## Armadilhas conhecidas
- Do CLAUDE.md: as rotas carregam o prefixo `/public/` porque o DocumentRoot no Jelastic é a raiz do projeto.
- Do CLAUDE.md: ler `$_ENV` direto não funciona em produção (`variables_order` GPCS); usar `EnvHelper`.
- Demais: A preencher pelo Lucas

## Regras para agentes
- O código da API em /Volumes/192.168.254.200/ELINFO/Gerenciador é somente leitura; alterações na API são feitas pelo Lucas no Windows
- Ao mudar chamadas de API no app, conferir o endpoint correspondente no código Delphi antes
- Não alterar arquivos .dfm/.fmx manualmente
- Não editar migrations já aplicadas; criar novas
- Nunca executar comandos contra bancos de produção
- Perguntar antes de qualquer comando destrutivo
- /Volumes/192.168.254.200/ELINFO/Agil_Coletas_Server (cliente das rotas setjson/danfe) é somente leitura; mudança de contrato nessas rotas exige conferir `Classes/uCtrlAppAgroProdutor.pas` (CP1252) e o app `agro_produtor`; mudança no relay exige atualizar `docs/relay-protocol.md` e conferir `el_monitor_apps`/`adm_vendas`
