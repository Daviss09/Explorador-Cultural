<?php

declare(strict_types=1);

namespace App\Models;

use PDO;

class PinFeedback
{
    public const TYPE_LIKE = 'like';
    public const TYPE_DISLIKE = 'dislike';
    public const ALLOWED_TYPES = [self::TYPE_LIKE, self::TYPE_DISLIKE];

    private static bool $tableEnsured = false;

    public static function ensureTable(): void
    {
        if (self::$tableEnsured) {
            return;
        }

        Pin::ensureTable();
        $pdo = Database::connect();

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `pin_feedback` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `pin_id` INT UNSIGNED NOT NULL,
                `usuario_id` INT(11) NOT NULL,
                `tipo` ENUM(\'like\', \'dislike\') NOT NULL,
                `criadoEm` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `atualizadoEm` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_pin_feedback_pin_user` (`pin_id`, `usuario_id`),
                KEY `idx_pin_feedback_pin_tipo` (`pin_id`, `tipo`),
                CONSTRAINT `fk_feedback_pin` FOREIGN KEY (`pin_id`) REFERENCES `pins_culturais` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_feedback_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuario` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        self::$tableEnsured = true;
    }

    /**
     * Registra, alterna ou remove o feedback (like/dislike) de um usuário em um pin.
     *
     * @return array{ok: bool, status?: int, error?: string, likesCount?: int, dislikesCount?: int, userFeedback?: ?string}
     */
    public static function toggle(int $pinId, int $usuarioId, string $tipo): array
    {
        if ($pinId <= 0 || $usuarioId <= 0 || !in_array($tipo, self::ALLOWED_TYPES, true)) {
            return ['ok' => false, 'status' => 422, 'error' => 'Dados de avaliação inválidos.'];
        }

        self::ensureTable();
        $pdo = Database::connect();

        $pinCheck = $pdo->prepare('SELECT 1 FROM pins_culturais WHERE id = ? LIMIT 1');
        $pinCheck->execute([$pinId]);
        if (!$pinCheck->fetchColumn()) {
            return ['ok' => false, 'status' => 404, 'error' => 'Pin não encontrado.'];
        }

        $existingStmt = $pdo->prepare(
            'SELECT id, tipo FROM pin_feedback WHERE pin_id = ? AND usuario_id = ? LIMIT 1'
        );
        $existingStmt->execute([$pinId, $usuarioId]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            if ($existing['tipo'] === $tipo) {
                $delStmt = $pdo->prepare('DELETE FROM pin_feedback WHERE id = ? LIMIT 1');
                $delStmt->execute([(int) $existing['id']]);
            } else {
                $updStmt = $pdo->prepare('UPDATE pin_feedback SET tipo = ? WHERE id = ? LIMIT 1');
                $updStmt->execute([$tipo, (int) $existing['id']]);
            }
        } else {
            $insStmt = $pdo->prepare(
                'INSERT INTO pin_feedback (pin_id, usuario_id, tipo) VALUES (?, ?, ?)'
            );
            $insStmt->execute([$pinId, $usuarioId, $tipo]);
        }

        $stats = self::getStatsForPin($pinId, $usuarioId);
        return [
            'ok' => true,
            ...$stats,
        ];
    }

    /**
     * @return array{likesCount: int, dislikesCount: int, userFeedback: ?string}
     */
    public static function getStatsForPin(int $pinId, ?int $usuarioId = null): array
    {
        self::ensureTable();
        $pdo = Database::connect();

        $stmt = $pdo->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN tipo = 'like' THEN 1 ELSE 0 END), 0) AS likes_count,
                COALESCE(SUM(CASE WHEN tipo = 'dislike' THEN 1 ELSE 0 END), 0) AS dislikes_count
             FROM pin_feedback
             WHERE pin_id = ?"
        );
        $stmt->execute([$pinId]);
        $counts = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $userFeedback = null;
        if ($usuarioId !== null && $usuarioId > 0) {
            $userStmt = $pdo->prepare(
                'SELECT tipo FROM pin_feedback WHERE pin_id = ? AND usuario_id = ? LIMIT 1'
            );
            $userStmt->execute([$pinId, $usuarioId]);
            $val = $userStmt->fetchColumn();
            if (is_string($val) && in_array($val, self::ALLOWED_TYPES, true)) {
                $userFeedback = $val;
            }
        }

        return [
            'likesCount' => (int) ($counts['likes_count'] ?? 0),
            'dislikesCount' => (int) ($counts['dislikes_count'] ?? 0),
            'userFeedback' => $userFeedback,
        ];
    }
}
