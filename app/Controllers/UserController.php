<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Database;
use App\Models\User;
use PDOException;
use Throwable;

class UserController
{
    public function index(): void
    {
        render('main');
    }

    public function cadastro(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        $error = '';
        $success = '';
        $nome = '';
        $endereco = '';

        $dbConectado = false;
        try {
            Database::connect();
            $dbConectado = true;
        } catch (Throwable $e) {
            $error = 'Não foi possível conectar ao banco de dados: ' . $e->getMessage();
        }

        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $dbConectado) {
            verify_csrf();

            $nome = trim((string) ($_POST['username'] ?? ''));
            $endereco = trim((string) ($_POST['endereco'] ?? ''));
            $senha = (string) ($_POST['password'] ?? '');
            $confirm = (string) ($_POST['confirm_password'] ?? '');

            if ($nome === '' || $senha === '') {
                $error = 'Nome de usuário e senha são obrigatórios.';
            } elseif (strlen($nome) < 3) {
                $error = 'O nome de usuário deve ter pelo menos 3 caracteres.';
            } elseif (strlen($senha) < 6) {
                $error = 'A senha deve ter pelo menos 6 caracteres.';
            } elseif ($senha !== $confirm) {
                $error = 'As senhas não coincidem.';
            } else {
                try {
                    if (User::nomeExists($nome)) {
                        $error = 'Este nome de usuário já está cadastrado.';
                    } else {
                        User::create($nome, $senha, $endereco !== '' ? $endereco : null);
                        $success = 'Cadastro realizado com sucesso! Usuário salvo no banco de dados.';
                        $nome = '';
                        $endereco = '';
                    }
                } catch (PDOException $e) {
                    $error = 'Erro ao salvar usuário no banco de dados: ' . $e->getMessage();
                }
            }
        }

        render('cadastro', [
            'error' => $error,
            'success' => $success,
            'nome' => $nome,
            'endereco' => $endereco,
        ]);
    }

    public function create(): void
    {
        $this->cadastro();
    }

    public function store(): void
    {
        $this->cadastro();
    }

    public function login(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        $error = '';
        $nome = '';

        $dbConectado = false;
        try {
            Database::connect();
            $dbConectado = true;
        } catch (Throwable $e) {
            $error = 'Não foi possível conectar ao banco de dados: ' . $e->getMessage();
        }

        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $dbConectado) {
            verify_csrf();

            $nome = trim((string) ($_POST['username'] ?? ''));
            $senha = (string) ($_POST['password'] ?? '');

            if ($nome === '' || $senha === '') {
                $error = 'Por favor, preencha o usuário e a senha.';
            } else {
                try {
                    $loginResult = User::attemptLogin($nome, $senha);
                    if ($loginResult['ok'] && $loginResult['user']) {
                        $_SESSION['user'] = $loginResult['user'];
                        redirect('');
                    }
                    $error = $loginResult['error'] ?? 'Usuário ou senha incorretos.';
                } catch (PDOException $e) {
                    $error = 'Erro ao consultar banco de dados: ' . $e->getMessage();
                }
            }
        }

        render('login', [
            'error' => $error,
            'nome' => $nome,
        ]);
    }

    public function logout(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        unset($_SESSION['user']);
        session_destroy();
        redirect('');
    }
}
