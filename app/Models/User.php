<?php

namespace App\Models;

use PDO;

class User
{
    public const STATUS_ATIVO = 'ativo';
    public const STATUS_BLOQUEADO = 'bloqueado';
    public const STATUS_BANIDO = 'banido';
    public const ALLOWED_STATUSES = [
        self::STATUS_ATIVO,
        self::STATUS_BLOQUEADO,
        self::STATUS_BANIDO,
    ];

    private static bool $schemaEnsured = false;

    public static function ensureSchema(): void
    {
        if (self::$schemaEnsured) {
            return;
        }

        $pdo = Database::connect();

        $colCheck = $pdo->query("SHOW COLUMNS FROM `usuario` LIKE 'status'");
        if ($colCheck !== false && $colCheck->fetch() === false) {
            $pdo->exec(
                "ALTER TABLE `usuario`
                 ADD COLUMN `status` ENUM('ativo', 'bloqueado', 'banido') NOT NULL DEFAULT 'ativo' AFTER `senha`"
            );
        }

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `administrador` (
                `idUsuario` INT(11) NOT NULL,
                PRIMARY KEY (`idUsuario`),
                CONSTRAINT `fk_admin_usuario` FOREIGN KEY (`idUsuario`) REFERENCES `usuario` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        self::$schemaEnsured = true;
    }

    public static function all(): array
    {
        self::ensureSchema();
        return Database::connect()
            ->query('SELECT id, nome, cidade, status FROM usuario ORDER BY nome')
            ->fetchAll();
    }

    public static function allWithDetails(): array
    {
        self::ensureSchema();
        Pin::ensureTable();

        $sql = 'SELECT
                    u.id,
                    u.nome,
                    u.cidade,
                    u.status,
                    CASE WHEN a.idUsuario IS NOT NULL THEN 1 ELSE 0 END AS is_admin,
                    COUNT(p.id) AS pins_count
                FROM usuario u
                LEFT JOIN administrador a ON a.idUsuario = u.id
                LEFT JOIN pins_culturais p ON p.usuario_id = u.id
                GROUP BY u.id, u.nome, u.cidade, u.status, a.idUsuario
                ORDER BY is_admin DESC, u.id ASC';

        $rows = Database::connect()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'nome' => (string) $row['nome'],
                'cidade' => $row['cidade'] !== null ? (string) $row['cidade'] : null,
                'status' => (string) ($row['status'] ?? self::STATUS_ATIVO),
                'is_admin' => (bool) ((int) ($row['is_admin'] ?? 0)),
                'pins_count' => (int) ($row['pins_count'] ?? 0),
            ];
        }, $rows);
    }

    public static function find(int $id): ?array
    {
        self::ensureSchema();
        $stmt = Database::connect()->prepare(
            'SELECT u.id, u.nome, u.cidade, u.status,
                    CASE WHEN a.idUsuario IS NOT NULL THEN 1 ELSE 0 END AS is_admin
             FROM usuario u
             LEFT JOIN administrador a ON a.idUsuario = u.id
             WHERE u.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['is_admin'] = (bool) ((int) ($row['is_admin'] ?? 0));
        return $row;
    }

    public static function isAdmin(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        self::ensureSchema();
        $stmt = Database::connect()->prepare(
            'SELECT 1
             FROM administrador a
             INNER JOIN usuario u ON u.id = a.idUsuario
             WHERE a.idUsuario = ? AND u.status = ?
             LIMIT 1'
        );
        $stmt->execute([$id, self::STATUS_ATIVO]);
        return (bool) $stmt->fetchColumn();
    }

    public static function getStatus(int $id): ?string
    {
        if ($id <= 0) {
            return null;
        }
        self::ensureSchema();
        $stmt = Database::connect()->prepare('SELECT status FROM usuario WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $status = $stmt->fetchColumn();
        return is_string($status) ? $status : null;
    }

    public static function updateStatus(int $id, string $status): bool
    {
        if ($id <= 0 || !in_array($status, self::ALLOWED_STATUSES, true)) {
            return false;
        }
        self::ensureSchema();
        $stmt = Database::connect()->prepare('UPDATE usuario SET status = ? WHERE id = ? LIMIT 1');
        $stmt->execute([$status, $id]);
        return $stmt->rowCount() > 0 || self::getStatus($id) === $status;
    }

    public static function setAdmin(int $id, bool $makeAdmin): bool
    {
        if ($id <= 0) {
            return false;
        }
        self::ensureSchema();
        $pdo = Database::connect();
        if ($makeAdmin) {
            $stmt = $pdo->prepare('INSERT IGNORE INTO administrador (idUsuario) VALUES (?)');
            return $stmt->execute([$id]);
        }
        $stmt = $pdo->prepare('DELETE FROM administrador WHERE idUsuario = ?');
        return $stmt->execute([$id]);
    }

    public static function nomeExists(string $nome): bool
    {
        $stmt = Database::connect()->prepare('SELECT 1 FROM usuario WHERE nome = ?');
        $stmt->execute([$nome]);
        return (bool) $stmt->fetchColumn();
    }

    public static function findByNome(string $nome): ?array
    {
        self::ensureSchema();
        $stmt = Database::connect()->prepare(
            'SELECT u.id, u.nome, u.cidade, u.senha, u.status,
                    CASE WHEN a.idUsuario IS NOT NULL THEN 1 ELSE 0 END AS is_admin
             FROM usuario u
             LEFT JOIN administrador a ON a.idUsuario = u.id
             WHERE u.nome = ?'
        );
        $stmt->execute([$nome]);
        return $stmt->fetch() ?: null;
    }

    /**
     * @return array{ok: bool, user: ?array, error: ?string}
     */
    public static function attemptLogin(string $nome, string $senha): array
    {
        $user = self::findByNome($nome);
        if (!$user || !password_verify($senha, $user['senha'])) {
            return ['ok' => false, 'user' => null, 'error' => 'Usuário ou senha incorretos.'];
        }

        $status = (string) ($user['status'] ?? self::STATUS_ATIVO);
        if ($status === self::STATUS_BANIDO) {
            return ['ok' => false, 'user' => null, 'error' => 'Sua conta foi banida por um administrador.'];
        }
        if ($status === self::STATUS_BLOQUEADO) {
            return ['ok' => false, 'user' => null, 'error' => 'Sua conta está temporariamente bloqueada.'];
        }

        unset($user['senha']);
        $user['id'] = (int) $user['id'];
        $user['is_admin'] = (bool) ((int) ($user['is_admin'] ?? 0));
        return ['ok' => true, 'user' => $user, 'error' => null];
    }

    public static function authenticate(string $nome, string $senha): ?array
    {
        $result = self::attemptLogin($nome, $senha);
        return $result['ok'] ? $result['user'] : null;
    }

    public static function create(string $nome, string $senha, ?string $endereco = null): int
    {
        self::ensureSchema();
        $hash = password_hash($senha, PASSWORD_DEFAULT);
        $stmt = Database::connect()->prepare(
            'INSERT INTO usuario (nome, cidade, senha, status) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$nome, $endereco, $hash, self::STATUS_ATIVO]);
        return (int) Database::connect()->lastInsertId();
    }
}
