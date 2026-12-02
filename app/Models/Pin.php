<?php

declare(strict_types=1);

namespace App\Models;

use PDO;

class Pin
{
    public const MAX_TITULO = 80;
    public const MAX_DESCRICAO = 1000;
    public const MAX_CIDADE = 120;
    public const MAX_IMAGE_BYTES = 5242880; // 5 MB

    public const ALLOWED_CATEGORIES = [
        '',
        'Música/Dança',
        'Culinária',
        'Festas Populares',
        'Artesanato',
        'Folclore e Lendas',
        'Patrimônio e Arquitetura',
        'Outros',
    ];

    public const ALLOWED_UFS = [
        'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO',
        'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI',
        'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
    ];

    private static bool $tableEnsured = false;

    /**
     * Garante o esquema do pin e de seus componentes no banco `exploradorcultural`.
     */
    public static function ensureTable(): void
    {
        if (self::$tableEnsured) {
            return;
        }

        $pdo = Database::connect();
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `pins_culturais` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `titulo` VARCHAR(80) NOT NULL,
                `descricao` TEXT NOT NULL,
                `categoria` VARCHAR(60) NOT NULL DEFAULT "",
                `cidade` VARCHAR(120) NOT NULL,
                `estado` CHAR(2) NOT NULL,
                `latitude` DECIMAL(9,6) NOT NULL,
                `longitude` DECIMAL(9,6) NOT NULL,
                `imagem_url` VARCHAR(255) NULL DEFAULT NULL,
                `usuario_id` INT(11) NULL DEFAULT NULL,
                `criadoEm` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_pins_criado_em` (`criadoEm`),
                KEY `idx_pins_estado_cidade` (`estado`, `cidade`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $columnCheck = $pdo->query("SHOW COLUMNS FROM `pins_culturais` LIKE 'imagem_url'");
        if ($columnCheck !== false && $columnCheck->fetch() === false) {
            $pdo->exec(
                'ALTER TABLE `pins_culturais`
                 ADD COLUMN `imagem_url` VARCHAR(255) NULL DEFAULT NULL AFTER `longitude`'
            );
        }

        self::$tableEnsured = true;
    }

    private static function ensureCompositionTables(\PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `localizacao` (
                `idLocal` INT NOT NULL AUTO_INCREMENT,
                `regiao` VARCHAR(100) DEFAULT NULL,
                `uf` CHAR(2) DEFAULT NULL,
                `cidade` VARCHAR(120) DEFAULT NULL,
                `idPin` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`idLocal`),
                KEY `idx_localizacao_id_pin` (`idPin`),
                CONSTRAINT `fk_localizacao_pins_culturais`
                    FOREIGN KEY (`idPin`) REFERENCES `pins_culturais` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `midia` (
                `idMidia` INT NOT NULL AUTO_INCREMENT,
                `tipo` VARCHAR(50) DEFAULT NULL,
                `url` VARCHAR(255) NOT NULL,
                `descricao` TEXT DEFAULT NULL,
                `idPin` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`idMidia`),
                KEY `idx_midia_id_pin` (`idPin`),
                CONSTRAINT `fk_midia_pins_culturais`
                    FOREIGN KEY (`idPin`) REFERENCES `pins_culturais` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $cityColumn = $pdo->query("SHOW COLUMNS FROM `localizacao` LIKE 'cidade'")->fetch(PDO::FETCH_ASSOC);
        if (
            $cityColumn &&
            preg_match('/^varchar\((\d+)\)$/i', (string) $cityColumn['Type'], $cityTypeMatch) === 1 &&
            (int) $cityTypeMatch[1] < self::MAX_CIDADE
        ) {
            $pdo->exec(
                'ALTER TABLE `localizacao`
                 MODIFY `cidade` VARCHAR(' . self::MAX_CIDADE . ') DEFAULT NULL'
            );
        }

        self::ensurePinForeignKey($pdo, 'localizacao', 'fk_localizacao_pins_culturais');
        self::ensurePinForeignKey($pdo, 'midia', 'fk_midia_pins_culturais');
    }

    private static function ensurePinForeignKey(\PDO $pdo, string $table, string $constraint): void
    {
        $columnStmt = $pdo->prepare(
            'SELECT COLUMN_TYPE, IS_NULLABLE
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = \'idPin\''
        );
        $columnStmt->execute([':table' => $table]);
        $column = $columnStmt->fetch(\PDO::FETCH_ASSOC);
        if (!$column) {
            throw new \RuntimeException('A coluna idPin não existe na tabela ' . $table . '.');
        }

        $columnIsCompatible =
            stripos((string) $column['COLUMN_TYPE'], 'unsigned') !== false &&
            $column['IS_NULLABLE'] === 'NO';

        $foreignKeyStmt = $pdo->prepare(
            'SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE CONSTRAINT_SCHEMA = DATABASE()
               AND TABLE_NAME = :table
               AND COLUMN_NAME = \'idPin\'
               AND REFERENCED_TABLE_NAME IS NOT NULL'
        );
        $foreignKeyStmt->execute([':table' => $table]);
        $hasCorrectForeignKey = false;
        foreach ($foreignKeyStmt->fetchAll(\PDO::FETCH_ASSOC) as $foreignKey) {
            if ($columnIsCompatible && $foreignKey['REFERENCED_TABLE_NAME'] === 'pins_culturais') {
                $hasCorrectForeignKey = true;
                continue;
            }

            $constraintName = str_replace('`', '``', (string) $foreignKey['CONSTRAINT_NAME']);
            $pdo->exec("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$constraintName}`");
        }

        if (!$columnIsCompatible) {
            $pdo->exec("ALTER TABLE `{$table}` MODIFY `idPin` INT UNSIGNED NOT NULL");
        }

        if (!$hasCorrectForeignKey) {
            $pdo->exec(
                "ALTER TABLE `{$table}`
                 ADD CONSTRAINT `{$constraint}`
                 FOREIGN KEY (`idPin`) REFERENCES `pins_culturais` (`id`) ON DELETE CASCADE"
            );
        }
    }

    private static function backfillCompositionTables(\PDO $pdo): void
    {
        $pdo->exec(
            'INSERT INTO `localizacao` (`regiao`, `uf`, `cidade`, `idPin`)
             SELECT
                CASE
                    WHEN p.estado IN (\'AC\', \'AP\', \'AM\', \'PA\', \'RO\', \'RR\', \'TO\') THEN \'Norte\'
                    WHEN p.estado IN (\'AL\', \'BA\', \'CE\', \'MA\', \'PB\', \'PE\', \'PI\', \'RN\', \'SE\') THEN \'Nordeste\'
                    WHEN p.estado IN (\'DF\', \'GO\', \'MT\', \'MS\') THEN \'Centro-Oeste\'
                    WHEN p.estado IN (\'ES\', \'MG\', \'RJ\', \'SP\') THEN \'Sudeste\'
                    WHEN p.estado IN (\'PR\', \'RS\', \'SC\') THEN \'Sul\'
                    ELSE NULL
                END,
                p.estado,
                p.cidade,
                p.id
             FROM `pins_culturais` p
             LEFT JOIN `localizacao` l ON l.idPin = p.id
             WHERE l.idPin IS NULL'
        );
    }

    /**
     * Lista todos os pins culturais ou apenas os inseridos após `$afterId` (sincronização delta).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listAll(int $afterId = 0, ?int $currentUserId = null): array
    {
        self::ensureTable();
        PinFeedback::ensureTable();
        $pdo = Database::connect();

        $uid = ($currentUserId !== null && $currentUserId > 0) ? $currentUserId : 0;

        $baseSelect = 'SELECT
                p.id, p.titulo, p.descricao, p.categoria, p.cidade, p.estado,
                p.latitude, p.longitude, p.imagem_url, p.usuario_id, p.criadoEm,
                (SELECT m.url FROM midia m
                 WHERE m.idPin = p.id AND m.tipo = \'saiba-mais\'
                 ORDER BY m.idMidia DESC LIMIT 1) AS saiba_mais_url,
                COALESCE(SUM(CASE WHEN f.tipo = \'like\' THEN 1 ELSE 0 END), 0) AS likes_count,
                COALESCE(SUM(CASE WHEN f.tipo = \'dislike\' THEN 1 ELSE 0 END), 0) AS dislikes_count,
                MAX(CASE WHEN f.usuario_id = :uid THEN f.tipo ELSE NULL END) AS user_feedback
            FROM pins_culturais p
            LEFT JOIN pin_feedback f ON f.pin_id = p.id';

        if ($afterId > 0) {
            $stmt = $pdo->prepare(
                $baseSelect . '
                 WHERE p.id > :afterId
                 GROUP BY p.id
                 ORDER BY p.id ASC
                 LIMIT 500'
            );
            $stmt->bindValue(':uid', $uid, PDO::PARAM_INT);
            $stmt->bindValue(':afterId', $afterId, PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $stmt = $pdo->prepare(
                $baseSelect . '
                 GROUP BY p.id
                 ORDER BY p.criadoEm DESC, p.id DESC
                 LIMIT 2000'
            );
            $stmt->bindValue(':uid', $uid, PDO::PARAM_INT);
            $stmt->execute();
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_map([self::class, 'formatRow'], $rows);
    }

    public static function find(int $pinId, ?int $currentUserId = null): ?array
    {
        if ($pinId <= 0) {
            return null;
        }
        self::ensureTable();
        PinFeedback::ensureTable();
        $pdo = Database::connect();

        $uid = ($currentUserId !== null && $currentUserId > 0) ? $currentUserId : 0;
        $stmt = $pdo->prepare(
            'SELECT
                p.id, p.titulo, p.descricao, p.categoria, p.cidade, p.estado,
                p.latitude, p.longitude, p.imagem_url, p.usuario_id, p.criadoEm,
                (SELECT m.url FROM midia m
                 WHERE m.idPin = p.id AND m.tipo = \'saiba-mais\'
                 ORDER BY m.idMidia DESC LIMIT 1) AS saiba_mais_url,
                COALESCE(SUM(CASE WHEN f.tipo = \'like\' THEN 1 ELSE 0 END), 0) AS likes_count,
                COALESCE(SUM(CASE WHEN f.tipo = \'dislike\' THEN 1 ELSE 0 END), 0) AS dislikes_count,
                MAX(CASE WHEN f.usuario_id = :uid THEN f.tipo ELSE NULL END) AS user_feedback
             FROM pins_culturais p
             LEFT JOIN pin_feedback f ON f.pin_id = p.id
             WHERE p.id = :pinId
             GROUP BY p.id
             LIMIT 1'
        );
        $stmt->bindValue(':uid', $uid, PDO::PARAM_INT);
        $stmt->bindValue(':pinId', $pinId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? self::formatRow($row) : null;
    }

    /**
     * Lista pins para o painel administrativo, incluindo autor e contagem de avaliações.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listForAdmin(string $sort = 'worst'): array
    {
        self::ensureTable();
        PinFeedback::ensureTable();
        User::ensureSchema();
        $pdo = Database::connect();

        $likesExpr = "COALESCE(SUM(CASE WHEN f.tipo = 'like' THEN 1 ELSE 0 END), 0)";
        $dislikesExpr = "COALESCE(SUM(CASE WHEN f.tipo = 'dislike' THEN 1 ELSE 0 END), 0)";
        $scoreExpr = "({$likesExpr} - {$dislikesExpr})";

        $orderBy = match ($sort) {
            'recent' => 'p.criadoEm DESC, p.id DESC',
            'best' => "likes_count DESC, {$scoreExpr} DESC, p.criadoEm DESC",
            default => "dislikes_count DESC, {$scoreExpr} ASC, p.criadoEm DESC",
        };

        $sql = "SELECT
                    p.id, p.titulo, p.descricao, p.categoria, p.cidade, p.estado,
                    p.latitude, p.longitude, p.imagem_url, p.usuario_id, p.criadoEm,
                    u.nome AS autor_nome,
                    u.status AS autor_status,
                    COALESCE(SUM(CASE WHEN f.tipo = 'like' THEN 1 ELSE 0 END), 0) AS likes_count,
                    COALESCE(SUM(CASE WHEN f.tipo = 'dislike' THEN 1 ELSE 0 END), 0) AS dislikes_count
                FROM pins_culturais p
                LEFT JOIN usuario u ON u.id = p.usuario_id
                LEFT JOIN pin_feedback f ON f.pin_id = p.id
                GROUP BY p.id, u.nome, u.status
                ORDER BY {$orderBy}
                LIMIT 2000";

        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function (array $row): array {
            $formatted = self::formatRow($row);
            $formatted['autorNome'] = isset($row['autor_nome']) ? (string) $row['autor_nome'] : null;
            $formatted['autorStatus'] = isset($row['autor_status']) ? (string) $row['autor_status'] : null;
            $formatted['score'] = $formatted['likesCount'] - $formatted['dislikesCount'];
            return $formatted;
        }, $rows);
    }

    /**
     * Valida e higieniza o payload recebido antes de gravar no MySQL.
     *
     * @param array<string, mixed> $input
     * @return array{valid: bool, errors: string[], data: array<string, mixed>}
     */
    public static function validateAndNormalize(array $input): array
    {
        $errors = [];

        $titulo = self::normalizeSingleLine((string) ($input['titulo'] ?? ''));
        $descricao = self::normalizeMultiline((string) ($input['descricao'] ?? ''));
        $categoria = self::normalizeSingleLine((string) ($input['categoria'] ?? ''));
        $cidade = self::normalizeSingleLine((string) ($input['cidade'] ?? ''));
        $estado = strtoupper(self::normalizeSingleLine((string) ($input['estado'] ?? '')));
        $saibaMaisUrl = self::normalizeSingleLine((string) ($input['saibaMaisUrl'] ?? ''));

        $latRaw = $input['latitude'] ?? null;
        $lngRaw = $input['longitude'] ?? null;
        $latitude = is_numeric($latRaw) ? (float) $latRaw : NAN;
        $longitude = is_numeric($lngRaw) ? (float) $lngRaw : NAN;

        $tituloLen = mb_strlen($titulo, 'UTF-8');
        if ($tituloLen === 0) {
            $errors[] = 'Informe o título da manifestação cultural.';
        } elseif ($tituloLen > self::MAX_TITULO) {
            $errors[] = 'O título deve ter no máximo ' . self::MAX_TITULO . ' caracteres.';
        }

        $descLen = mb_strlen($descricao, 'UTF-8');
        if ($descLen === 0) {
            $errors[] = 'Informe a descrição da cultura ou tradição.';
        } elseif ($descLen > self::MAX_DESCRICAO) {
            $errors[] = 'A descrição deve ter no máximo ' . self::MAX_DESCRICAO . ' caracteres.';
        }

        if (!in_array($categoria, self::ALLOWED_CATEGORIES, true)) {
            $errors[] = 'Categoria selecionada inválida.';
        }

        $cidadeLen = mb_strlen($cidade, 'UTF-8');
        if ($cidadeLen === 0 || $cidadeLen > self::MAX_CIDADE) {
            $errors[] = 'Município inválido para o ponto selecionado.';
        }

        if (!in_array($estado, self::ALLOWED_UFS, true)) {
            $errors[] = 'UF inválida para o ponto selecionado.';
        }

        if (mb_strlen($saibaMaisUrl, 'UTF-8') > 255) {
            $errors[] = 'O link Saiba Mais deve ter no máximo 255 caracteres.';
        } elseif (
            $saibaMaisUrl !== '' &&
            (
                filter_var($saibaMaisUrl, FILTER_VALIDATE_URL) === false ||
                !\in_array(strtolower((string) parse_url($saibaMaisUrl, PHP_URL_SCHEME)), ['http', 'https'], true)
            )
        ) {
            $errors[] = 'Informe um link Saiba Mais válido, iniciado por http:// ou https://.';
        }

        if (
            !is_finite($latitude) || !is_finite($longitude) ||
            $latitude < -35.0 || $latitude > 6.0 ||
            $longitude < -75.0 || $longitude > -28.0
        ) {
            $errors[] = 'Coordenadas fora da área territorial do Brasil.';
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'data' => [
                'titulo' => $titulo,
                'descricao' => $descricao,
                'categoria' => $categoria,
                'cidade' => $cidade,
                'estado' => $estado,
                'latitude' => round($latitude, 6),
                'longitude' => round($longitude, 6),
                'saibaMaisUrl' => $saibaMaisUrl,
            ],
        ];
    }

    /**
     * Insere um novo pin cultural no banco de dados e retorna o registro salvo.
     *
     * @param array<string, mixed> $validatedData
     * @return array<string, mixed>
     */
    public static function create(array $validatedData, ?int $usuarioId = null, ?string $imagemUrl = null): array
    {
        self::ensureTable();
        $pdo = Database::connect();

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO pins_culturais (titulo, descricao, categoria, cidade, estado, latitude, longitude, imagem_url, usuario_id)
                 VALUES (:titulo, :descricao, :categoria, :cidade, :estado, :latitude, :longitude, :imagem_url, :usuario_id)'
            );

            $stmt->execute([
                ':titulo' => $validatedData['titulo'],
                ':descricao' => $validatedData['descricao'],
                ':categoria' => $validatedData['categoria'],
                ':cidade' => $validatedData['cidade'],
                ':estado' => $validatedData['estado'],
                ':latitude' => $validatedData['latitude'],
                ':longitude' => $validatedData['longitude'],
                ':imagem_url' => $imagemUrl,
                ':usuario_id' => $usuarioId,
            ]);

            $newId = (int) $pdo->lastInsertId();
            if (($validatedData['saibaMaisUrl'] ?? '') !== '') {
                $mediaStmt = $pdo->prepare(
                    'INSERT INTO midia (tipo, url, descricao, idPin)
                     VALUES (\'saiba-mais\', :url, \'Saiba Mais\', :pinId)'
                );
                $mediaStmt->execute([
                    ':url' => $validatedData['saibaMaisUrl'],
                    ':pinId' => $newId,
                ]);
            }

            $select = $pdo->prepare(
                'SELECT id, titulo, descricao, categoria, cidade, estado, latitude, longitude,
                        imagem_url, usuario_id, criadoEm,
                        (SELECT m.url FROM midia m
                         WHERE m.idPin = pins_culturais.id AND m.tipo = \'saiba-mais\'
                         ORDER BY m.idMidia DESC LIMIT 1) AS saiba_mais_url
                 FROM pins_culturais
                 WHERE id = ?'
            );
            $select->execute([$newId]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        if (!$row) {
            return [
                'id' => $newId,
                ...$validatedData,
                'imagemUrl' => $imagemUrl !== null ? url($imagemUrl) : null,
                'saibaMaisUrl' => $validatedData['saibaMaisUrl'] ?? null,
                'usuarioId' => $usuarioId,
                'criadoEm' => date('c'),
                'likesCount' => 0,
                'dislikesCount' => 0,
                'userFeedback' => null,
            ];
        }

        return self::formatRow($row);
    }

    /**
     * Valida os campos editáveis de conteúdo de um pin cultural.
     *
     * @param array<string, mixed> $input
     * @return array{valid: bool, errors: string[], data: array{titulo: string, descricao: string, categoria: string}}
     */
    public static function validateEditableFields(array $input): array
    {
        $errors = [];

        $titulo = self::normalizeSingleLine((string) ($input['titulo'] ?? ''));
        $descricao = self::normalizeMultiline((string) ($input['descricao'] ?? ''));
        $categoria = self::normalizeSingleLine((string) ($input['categoria'] ?? ''));

        $tituloLen = mb_strlen($titulo, 'UTF-8');
        if ($tituloLen === 0) {
            $errors[] = 'Informe o título da manifestação cultural.';
        } elseif ($tituloLen > self::MAX_TITULO) {
            $errors[] = 'O título deve ter no máximo ' . self::MAX_TITULO . ' caracteres.';
        }

        $descLen = mb_strlen($descricao, 'UTF-8');
        if ($descLen === 0) {
            $errors[] = 'Informe a descrição da cultura ou tradição.';
        } elseif ($descLen > self::MAX_DESCRICAO) {
            $errors[] = 'A descrição deve ter no máximo ' . self::MAX_DESCRICAO . ' caracteres.';
        }

        if (!in_array($categoria, self::ALLOWED_CATEGORIES, true)) {
            $errors[] = 'Categoria selecionada inválida.';
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'data' => [
                'titulo' => $titulo,
                'descricao' => $descricao,
                'categoria' => $categoria,
            ],
        ];
    }

    /**
     * Atualiza título, descrição, categoria e opcionalmente a imagem de um pin.
     *
     * @param array{titulo: string, descricao: string, categoria: string} $validatedData
     * @return array{status: 'updated'|'not_found'|'forbidden', pin?: array<string, mixed>}
     */
    public static function updateContent(
        int $pinId,
        int $usuarioId,
        bool $isAdmin,
        array $validatedData,
        ?string $newImagePath = null,
        bool $removeImage = false
    ): array {
        self::ensureTable();
        $pdo = Database::connect();

        $stmt = $pdo->prepare(
            'SELECT usuario_id, imagem_url
             FROM pins_culturais
             WHERE id = ?
             LIMIT 1'
        );
        $stmt->execute([$pinId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return ['status' => 'not_found'];
        }

        $ownerId = isset($row['usuario_id']) ? (int) $row['usuario_id'] : null;
        if (!$isAdmin && ($ownerId === null || $ownerId !== $usuarioId)) {
            return ['status' => 'forbidden'];
        }

        $oldImage = isset($row['imagem_url']) && $row['imagem_url'] !== '' ? (string) $row['imagem_url'] : null;
        $nextImage = $oldImage;
        if ($newImagePath !== null) {
            $nextImage = $newImagePath;
        } elseif ($removeImage) {
            $nextImage = null;
        }

        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare(
                'UPDATE pins_culturais
                 SET titulo = :titulo,
                     descricao = :descricao,
                     categoria = :categoria,
                     imagem_url = :imagem_url
                 WHERE id = :id
                 LIMIT 1'
            );
            $upd->execute([
                ':titulo' => $validatedData['titulo'],
                ':descricao' => $validatedData['descricao'],
                ':categoria' => $validatedData['categoria'],
                ':imagem_url' => $nextImage,
                ':id' => $pinId,
            ]);

            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        if ($oldImage !== null && $oldImage !== $nextImage) {
            self::deleteLocalImage($oldImage);
        }

        $updated = self::find($pinId, $usuarioId);
        return [
            'status' => 'updated',
            'pin' => $updated,
        ];
    }

    /**
     * Exclui um pin cultural se pertencer ao usuário informado ou se o usuário for administrador.
     *
     * @return 'deleted'|'not_found'|'forbidden'
     */
    public static function deletePin(int $pinId, int $usuarioId, bool $isAdmin = false): string
    {
        self::ensureTable();
        $pdo = Database::connect();

        $stmt = $pdo->prepare(
            'SELECT usuario_id, imagem_url
             FROM pins_culturais
             WHERE id = ?
             LIMIT 1'
        );
        $stmt->execute([$pinId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return 'not_found';
        }

        $ownerId = isset($row['usuario_id']) ? (int) $row['usuario_id'] : null;
        if (!$isAdmin && ($ownerId === null || $ownerId !== $usuarioId)) {
            return 'forbidden';
        }

        $pdo->beginTransaction();
        try {
            $deleteMedia = $pdo->prepare('DELETE FROM `midia` WHERE `idPin` = ?');
            $deleteMedia->execute([$pinId]);
            $deleteLocation = $pdo->prepare('DELETE FROM `localizacao` WHERE `idPin` = ?');
            $deleteLocation->execute([$pinId]);

            $deleteStmt = $pdo->prepare(
                'DELETE FROM pins_culturais
                 WHERE id = ?
                 LIMIT 1'
            );
            $deleteStmt->execute([$pinId]);

            if ($deleteStmt->rowCount() <= 0) {
                $pdo->rollBack();
                return 'not_found';
            }
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        if (!empty($row['imagem_url'])) {
            self::deleteLocalImage((string) $row['imagem_url']);
        }

        return 'deleted';
    }

    /**
     * Exclui um pin cultural apenas se pertencer ao usuário informado.
     *
     * @return 'deleted'|'not_found'|'forbidden'
     */
    public static function deleteOwnedByUser(int $pinId, int $usuarioId): string
    {
        return self::deletePin($pinId, $usuarioId, false);
    }

    private static function regionForUf(string $uf): ?string
    {
        return match ($uf) {
            'AC', 'AP', 'AM', 'PA', 'RO', 'RR', 'TO' => 'Norte',
            'AL', 'BA', 'CE', 'MA', 'PB', 'PE', 'PI', 'RN', 'SE' => 'Nordeste',
            'DF', 'GO', 'MT', 'MS' => 'Centro-Oeste',
            'ES', 'MG', 'RJ', 'SP' => 'Sudeste',
            'PR', 'RS', 'SC' => 'Sul',
            default => null,
        };
    }

    public static function deleteLocalImage(string $relativePath): void
    {
        $normalized = ltrim(str_replace('\\', '/', $relativePath), '/');
        if (!str_starts_with($normalized, 'uploads/pins/')) {
            return;
        }

        $uploadsDir = realpath(__DIR__ . '/../../public/uploads/pins');
        $targetFile = realpath(__DIR__ . '/../../public/' . $normalized);
        if (
            $uploadsDir !== false &&
            $targetFile !== false &&
            str_starts_with($targetFile, $uploadsDir . DIRECTORY_SEPARATOR) &&
            is_file($targetFile)
        ) {
            @unlink($targetFile);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function formatRow(array $row): array
    {
        $rawDate = (string) ($row['criadoEm'] ?? '');
        $timestamp = $rawDate !== '' ? strtotime($rawDate) : false;
        $rawImagePath = isset($row['imagem_url']) ? trim((string) $row['imagem_url']) : '';

        return [
            'id' => (int) $row['id'],
            'titulo' => (string) $row['titulo'],
            'descricao' => (string) $row['descricao'],
            'categoria' => (string) ($row['categoria'] ?? ''),
            'cidade' => (string) $row['cidade'],
            'estado' => (string) $row['estado'],
            'latitude' => (float) $row['latitude'],
            'longitude' => (float) $row['longitude'],
            'imagemUrl' => $rawImagePath !== '' ? url($rawImagePath) : null,
            'saibaMaisUrl' => isset($row['saiba_mais_url']) && $row['saiba_mais_url'] !== ''
                ? (string) $row['saiba_mais_url']
                : null,
            'usuarioId' => isset($row['usuario_id']) ? (int) $row['usuario_id'] : null,
            'criadoEm' => $timestamp !== false ? date('c', $timestamp) : $rawDate,
            'likesCount' => isset($row['likes_count']) ? (int) $row['likes_count'] : 0,
            'dislikesCount' => isset($row['dislikes_count']) ? (int) $row['dislikes_count'] : 0,
            'userFeedback' => isset($row['user_feedback']) && in_array($row['user_feedback'], ['like', 'dislike'], true)
                ? (string) $row['user_feedback']
                : null,
        ];
    }

    private static function normalizeSingleLine(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '';
        $collapsed = preg_replace('/\s+/u', ' ', $cleaned) ?? '';
        return trim($collapsed);
    }

    private static function normalizeMultiline(string $value): string
    {
        $normalizedBreaks = str_replace(["\r\n", "\r"], "\n", $value);
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $normalizedBreaks) ?? '';
        return trim($cleaned);
    }
}
