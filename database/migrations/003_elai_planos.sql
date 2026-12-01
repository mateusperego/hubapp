-- 003_elai_planos.sql
-- Planos do EL AI: o HelpDesk escolhe o plano e o limite mensal sai dele (o
-- financeiro nao digita milhoes). Sem preco: a mensalidade e controlada fora.
-- Idempotente. Empresas ja registradas ficam sem plano ("Personalizado") ate
-- alguem escolher um no HelpDesk.
--
-- Mudar os tokens de um plano depois (as empresas dele acompanham):
--   UPDATE elai_plano SET tokens_mes = 12000000 WHERE codigo = 'basico';
--   UPDATE elai_empresa e SET limite_mensal = p.tokens_mes
--     FROM elai_plano p WHERE e.plano = p.codigo AND p.codigo = 'basico';
-- Tirar um plano da lista do HelpDesk (quem ja tem continua com ele):
--   UPDATE elai_plano SET ativo = false WHERE codigo = 'empresarial';

CREATE TABLE IF NOT EXISTS elai_plano (
    codigo      varchar(20)  PRIMARY KEY,                 -- chave fixa (basico, profissional...)
    nome        varchar(60)  NOT NULL,                    -- o que aparece no HelpDesk
    tokens_mes  bigint       NOT NULL CHECK (tokens_mes >= 0),
    ordem       integer      NOT NULL DEFAULT 0,          -- ordem no combo do HelpDesk
    ativo       boolean      NOT NULL DEFAULT true        -- false = some da lista para escolha
);

INSERT INTO elai_plano (codigo, nome, tokens_mes, ordem) VALUES
    ('basico',       'Básico',       10000000, 1),
    ('profissional', 'Profissional', 30000000, 2),
    ('empresarial',  'Empresarial',  80000000, 3)
ON CONFLICT (codigo) DO NOTHING;

-- NULL = sem plano: limite personalizado (ou sem limite).
ALTER TABLE elai_empresa ADD COLUMN IF NOT EXISTS plano varchar(20) REFERENCES elai_plano (codigo);
