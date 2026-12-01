-- ============================================================================
-- Explorador Cultural — Migração para Administradores, Bloqueio/Banimento e Feedback
-- Compatível com MySQL / MariaDB (XAMPP)
-- Observação: a aplicação também cria/atualiza essas estruturas automaticamente.
-- ============================================================================

-- 1) Coluna de status na tabela `usuario` (ativo, bloqueado, banido)
ALTER TABLE `usuario`
  ADD COLUMN IF NOT EXISTS `status` ENUM('ativo', 'bloqueado', 'banido') NOT NULL DEFAULT 'ativo' AFTER `senha`;

-- 2) Tabela `administrador` (vinculada a `usuario`)
CREATE TABLE IF NOT EXISTS `administrador` (
  `idUsuario` INT(11) NOT NULL,
  PRIMARY KEY (`idUsuario`),
  CONSTRAINT `fk_admin_usuario` FOREIGN KEY (`idUsuario`) REFERENCES `usuario` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 3) Tabela `pin_feedback` (likes e dislikes por usuário em cada pin)
CREATE TABLE IF NOT EXISTS `pin_feedback` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pin_id` INT UNSIGNED NOT NULL,
  `usuario_id` INT(11) NOT NULL,
  `tipo` ENUM('like', 'dislike') NOT NULL,
  `criadoEm` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `atualizadoEm` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pin_feedback_pin_user` (`pin_id`, `usuario_id`),
  KEY `idx_pin_feedback_pin_tipo` (`pin_id`, `tipo`),
  CONSTRAINT `fk_feedback_pin` FOREIGN KEY (`pin_id`) REFERENCES `pins_culturais` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_feedback_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuario` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Exemplo para promover um usuário existente a administrador (substitua 1 pelo ID desejado):
-- INSERT IGNORE INTO `administrador` (`idUsuario`) VALUES (1);
