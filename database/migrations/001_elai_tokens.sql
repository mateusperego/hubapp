-- ============================================================================
-- 001_elai_tokens.sql - controle de tokens do EL AI (ERP Administrador)
-- ----------------------------------------------------------------------------
-- Saldo MENSAL UNICO por empresa (CNPJ do local logado no Administrador),
-- renovado no dia 1o (fuso America/Sao_Paulo). Quem consome: o EL AI de dentro
-- do Administrador (chat, relatorios, paineis BI e assistentes). Quem configura
-- o limite e a chave "IA ativa": o HelpDesk interno da EL Sistemas.
--
-- Idempotente: pode rodar mais de uma vez (CREATE ... IF NOT EXISTS).
-- Aplicar com:  psql "<url do banco>" -f database/migrations/001_elai_tokens.sql
-- Nao edite esta migration depois de aplicada: crie a 002.
-- ============================================================================

-- Empresa (uma linha por CNPJ). Criada sozinha no primeiro uso, ou pelo
-- HelpDesk (PUT), o que permite desligar a IA antes do primeiro uso.
CREATE TABLE IF NOT EXISTS elai_empresa (
    cnpj           varchar(14)  PRIMARY KEY,
    nome           varchar(120),
    cliente_id     integer,                         -- LICENCA.ID no HelpDesk (cadastro de clientes)
    ia_ativa       boolean      NOT NULL DEFAULT true,
    limite_mensal  bigint,                          -- NULL = sem limite
    alterado_por   varchar(60),
    alterado_em    timestamptz,
    criado_em      timestamptz  NOT NULL DEFAULT now(),
    ultimo_uso_em  timestamptz
);

-- Historico completo: uma linha por interacao com a IA.
CREATE TABLE IF NOT EXISTS elai_uso (
    id              bigserial    PRIMARY KEY,
    uuid            uuid         NOT NULL UNIQUE,   -- idempotencia da fila do cliente
    cnpj            varchar(14)  NOT NULL REFERENCES elai_empresa (cnpj),
    funcionario     integer,
    usuario         varchar(60),
    data_hora       timestamptz  NOT NULL,          -- hora do cliente
    recebido_em     timestamptz  NOT NULL DEFAULT now(),
    tipo            varchar(12)  NOT NULL
                    CHECK (tipo IN ('conversa', 'relatorio', 'painel', 'assistente')),
    origem          varchar(120),
    pergunta        text,
    resposta        text,                           -- Markdown cortado em 8 KB
    sql             text,
    intencao        varchar(200),
    tokens_entrada  bigint       NOT NULL DEFAULT 0,
    tokens_saida    bigint       NOT NULL DEFAULT 0,
    cache_leitura   bigint       NOT NULL DEFAULT 0,
    cache_escrita   bigint       NOT NULL DEFAULT 0,
    tokens_total    bigint       NOT NULL DEFAULT 0,                -- teto de 5 milhoes por uso no service (corta, tipo_erro='teto')
    tempo_ms        integer,
    ok              boolean      NOT NULL DEFAULT true,
    tipo_erro       varchar(20),
    id_assistente   integer,
    versao_sistema  varchar(20),
    sessao          varchar(36)                     -- agrupa a conversa
);

CREATE INDEX IF NOT EXISTS ix_elai_uso_cnpj_data
    ON elai_uso (cnpj, data_hora DESC);
CREATE INDEX IF NOT EXISTS ix_elai_uso_cnpj_func_data
    ON elai_uso (cnpj, funcionario, data_hora DESC);

-- Agregado do mes (a consulta de cota nao soma elai_uso a cada pergunta).
-- Atualizado na MESMA transacao do insert em elai_uso.
CREATE TABLE IF NOT EXISTS elai_consumo_mes (
    cnpj              varchar(14)  NOT NULL REFERENCES elai_empresa (cnpj),
    competencia       date         NOT NULL,        -- dia 1 do mes
    limite            bigint,                       -- copia do limite do mes
    total             bigint       NOT NULL DEFAULT 0,
    usos              integer      NOT NULL DEFAULT 0,
    esgotou_em        timestamptz,
    total_conversa    bigint       NOT NULL DEFAULT 0,
    total_relatorio   bigint       NOT NULL DEFAULT 0,
    total_painel      bigint       NOT NULL DEFAULT 0,
    total_assistente  bigint       NOT NULL DEFAULT 0,
    qtd_conversa      integer      NOT NULL DEFAULT 0,
    qtd_relatorio     integer      NOT NULL DEFAULT 0,
    qtd_painel        integer      NOT NULL DEFAULT 0,
    qtd_assistente    integer      NOT NULL DEFAULT 0,
    PRIMARY KEY (cnpj, competencia)
);

-- Auditoria das alteracoes feitas pelo HelpDesk.
CREATE TABLE IF NOT EXISTS elai_empresa_log (
    id              bigserial    PRIMARY KEY,
    cnpj            varchar(14)  NOT NULL,
    campo           varchar(20)  NOT NULL,          -- limite | ia_ativa
    valor_anterior  varchar(40),
    valor_novo      varchar(40),
    usuario         varchar(60),
    data_hora       timestamptz  NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS ix_elai_empresa_log_cnpj
    ON elai_empresa_log (cnpj, data_hora DESC);
