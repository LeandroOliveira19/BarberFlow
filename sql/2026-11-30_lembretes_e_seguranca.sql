-- BarberFlow: lembrete por email no dia anterior e reforços de segurança das contas.
-- Correr UMA vez em cada base de dados (local e UA) ANTES de publicar o código. Pode repetir-se sem erro.

-- Quando foi enviado o lembrete por email (NULL = ainda não foi)
ALTER TABLE marcacoes
  ADD COLUMN IF NOT EXISTS lembrete_email_em DATETIME NULL;

ALTER TABLE utilizadores
  ADD COLUMN IF NOT EXISTS totp_ultimo_passo BIGINT NULL,          -- último código 2FA aceite (não se pode usar outra vez)
  ADD COLUMN IF NOT EXISTS sessao_versao INT UNSIGNED NOT NULL DEFAULT 0;  -- sobe ao mudar a senha: as outras sessões caem
