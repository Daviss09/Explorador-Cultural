<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Pin;
use App\Models\User;
use PDOException;

class AdminController
{
    public function index(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        $userId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
        if ($userId <= 0) {
            session_write_close();
            redirect('user/login');
        }

        try {
            $status = User::getStatus($userId);
            if ($status !== User::STATUS_ATIVO) {
                unset($_SESSION['user']);
                session_write_close();
                redirect('user/login');
            }

            if (!User::isAdmin($userId)) {
                $_SESSION['user']['is_admin'] = false;
                session_write_close();
                redirect('');
            }

            $_SESSION['user']['is_admin'] = true;
        } catch (PDOException) {
            session_write_close();
            redirect('');
        }

        require __DIR__ . '/../Views/admin.php';
    }

    public function users(): void
    {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            $this->sendJson(['ok' => false, 'error' => 'Método HTTP não permitido.'], 405);
            return;
        }

        $adminId = $this->requireAdminApi(false);
        if ($adminId === null) {
            return;
        }

        try {
            $users = User::allWithDetails();
            $this->sendJson(['ok' => true, 'users' => $users]);
        } catch (PDOException) {
            $this->sendJson(['ok' => false, 'error' => 'Erro ao listar usuários no banco de dados.'], 500);
        }
    }

    public function userStatus(): void
    {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->sendJson(['ok' => false, 'error' => 'Método HTTP não permitido.'], 405);
            return;
        }

        $adminId = $this->requireAdminApi(true);
        if ($adminId === null) {
            return;
        }

        $payload = $this->readJsonOrPost();
        $targetId = isset($payload['userId']) && is_numeric($payload['userId']) ? (int) $payload['userId'] : 0;
        $status = strtolower(trim((string) ($payload['status'] ?? '')));

        if ($targetId <= 0 || !in_array($status, User::ALLOWED_STATUSES, true)) {
            $this->sendJson(['ok' => false, 'error' => 'Parâmetros inválidos para atualização de status.'], 422);
            return;
        }

        if ($targetId === $adminId) {
            $this->sendJson(['ok' => false, 'error' => 'Você não pode alterar o status da sua própria conta.'], 400);
            return;
        }

        try {
            $target = User::find($targetId);
            if (!$target) {
                $this->sendJson(['ok' => false, 'error' => 'Usuário não encontrado.'], 404);
                return;
            }

            User::updateStatus($targetId, $status);
            $updated = User::find($targetId);
            $this->sendJson([
                'ok' => true,
                'user' => $updated,
            ]);
        } catch (PDOException) {
            $this->sendJson(['ok' => false, 'error' => 'Erro ao atualizar status do usuário.'], 500);
        }
    }

    public function toggleAdmin(): void
    {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->sendJson(['ok' => false, 'error' => 'Método HTTP não permitido.'], 405);
            return;
        }

        $adminId = $this->requireAdminApi(true);
        if ($adminId === null) {
            return;
        }

        $payload = $this->readJsonOrPost();
        $targetId = isset($payload['userId']) && is_numeric($payload['userId']) ? (int) $payload['userId'] : 0;
        $makeAdmin = (bool) ($payload['isAdmin'] ?? false);

        if ($targetId <= 0) {
            $this->sendJson(['ok' => false, 'error' => 'Identificador de usuário inválido.'], 422);
            return;
        }

        if ($targetId === $adminId && !$makeAdmin) {
            $this->sendJson(['ok' => false, 'error' => 'Você não pode remover seu próprio acesso de administrador.'], 400);
            return;
        }

        try {
            $target = User::find($targetId);
            if (!$target) {
                $this->sendJson(['ok' => false, 'error' => 'Usuário não encontrado.'], 404);
                return;
            }

            User::setAdmin($targetId, $makeAdmin);
            $updated = User::find($targetId);
            $this->sendJson([
                'ok' => true,
                'user' => $updated,
            ]);
        } catch (PDOException) {
            $this->sendJson(['ok' => false, 'error' => 'Erro ao atualizar permissão de administrador.'], 500);
        }
    }

    public function pins(): void
    {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            $this->sendJson(['ok' => false, 'error' => 'Método HTTP não permitido.'], 405);
            return;
        }

        $adminId = $this->requireAdminApi(false);
        if ($adminId === null) {
            return;
        }

        $sort = strtolower(trim((string) ($_GET['sort'] ?? 'worst')));
        if (!in_array($sort, ['worst', 'recent', 'best'], true)) {
            $sort = 'worst';
        }

        try {
            $pins = Pin::listForAdmin($sort);
            $this->sendJson(['ok' => true, 'pins' => $pins]);
        } catch (PDOException) {
            $this->sendJson(['ok' => false, 'error' => 'Erro ao listar pins no banco de dados.'], 500);
        }
    }

    private function requireAdminApi(bool $requireCsrf): ?int
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        $expectedCsrf = (string) ($_SESSION['_csrf'] ?? '');
        $submittedCsrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $userId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;

        if ($requireCsrf && ($expectedCsrf === '' || $submittedCsrf === '' || !hash_equals($expectedCsrf, $submittedCsrf))) {
            session_write_close();
            $this->sendJson([
                'ok' => false,
                'error' => 'Sessão expirada (token CSRF inválido). Atualize a página e tente novamente.',
            ], 419);
            return null;
        }

        if ($userId <= 0) {
            session_write_close();
            $this->sendJson(['ok' => false, 'error' => 'Autenticação necessária.'], 401);
            return null;
        }

        try {
            $status = User::getStatus($userId);
            if ($status !== User::STATUS_ATIVO) {
                unset($_SESSION['user']);
                session_write_close();
                $this->sendJson(['ok' => false, 'error' => 'Conta bloqueada ou banida.'], 403);
                return null;
            }

            if (!User::isAdmin($userId)) {
                $_SESSION['user']['is_admin'] = false;
                session_write_close();
                $this->sendJson(['ok' => false, 'error' => 'Acesso restrito a administradores.'], 403);
                return null;
            }

            $_SESSION['user']['is_admin'] = true;
            session_write_close();
            return $userId;
        } catch (PDOException) {
            session_write_close();
            $this->sendJson(['ok' => false, 'error' => 'Erro ao validar permissões administrativas.'], 503);
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonOrPost(): array
    {
        $rawBody = file_get_contents('php://input');
        $decoded = json_decode($rawBody ?: '', true);
        return is_array($decoded) ? $decoded : $_POST;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function sendJson(array $data, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
