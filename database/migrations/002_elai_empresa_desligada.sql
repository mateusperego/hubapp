-- 002_elai_empresa_desligada.sql
-- Empresa nova entra com o EL AI DESLIGADO: a EL Sistemas libera no HelpDesk
-- (Licenca > EL AI - Tokens por empresa). O service ja grava ia_ativa = false
-- explicitamente; o DEFAULT acompanha para qualquer INSERT sem a coluna.
-- Idempotente. Empresas ja registradas NAO mudam (quem esta ativo continua).

ALTER TABLE elai_empresa ALTER COLUMN ia_ativa SET DEFAULT false;
