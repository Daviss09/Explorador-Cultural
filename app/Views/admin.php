<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (!function_exists('url')) {
    require_once __DIR__ . '/../helpers.php';
}

use App\Models\Pin;

$csrfToken = csrf_token();
$currentUserId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
$currentUserName = (string) ($_SESSION['user']['nome'] ?? 'Administrador');

$adminConfig = [
    'csrfToken' => $csrfToken,
    'currentUserId' => $currentUserId,
    'mapUrl' => url(),
    'endpoints' => [
        'users' => url('admin/users'),
        'userStatus' => url('admin/userStatus'),
        'toggleAdmin' => url('admin/toggleAdmin'),
        'pins' => url('admin/pins'),
        'pinUpdate' => url('pin/update'),
        'pinDelete' => url('pin/delete'),
    ],
    'categories' => array_values(array_filter(Pin::ALLOWED_CATEGORIES, static fn (string $c): bool => $c !== '')),
];
?>
<!doctype html>
<html lang="pt-BR" data-bs-theme="light">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="csrf-token" content="<?= e($csrfToken) ?>" />
    <title>Painel Administrativo — Explorador Cultural</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <style>
        body {
            background-color: #f8fafc;
            color: #0f172a;
        }
        .admin-stat-card {
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            background: #ffffff;
            padding: 1rem 1.25rem;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
        }
        .admin-stat-card__value {
            font-size: 1.6rem;
            font-weight: 700;
            line-height: 1.2;
        }
        .admin-panel-card {
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            background: #ffffff;
            box-shadow: 0 4px 16px rgba(15, 23, 42, 0.05);
        }
        .table td, .table th {
            vertical-align: middle;
        }
        .pin-thumb {
            width: 44px;
            height: 44px;
            object-fit: cover;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
        }
        .admin-toast {
            position: fixed;
            bottom: 20px;
            right: 20px;
            z-index: 1090;
            min-width: 260px;
            max-width: 400px;
        }
    </style>
</head>
<body>
    <header class="bg-white border-bottom shadow-sm">
        <div class="container-fluid px-3 px-lg-4 py-2 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-3">
                <a class="navbar-brand fw-bold text-primary d-flex align-items-center text-decoration-none" href="<?= url() ?>">
                    <i class="fas fa-compass me-2"></i>Explorador Cultural
                </a>
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle">
                    <i class="fas fa-shield-halved me-1"></i>Painel Admin
                </span>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="text-secondary small me-2">
                    <i class="fas fa-user-shield me-1 text-primary"></i><strong><?= e($currentUserName) ?></strong>
                </span>
                <a class="btn btn-outline-primary btn-sm" href="<?= url() ?>">
                    <i class="fas fa-map-marked-alt me-1"></i>Voltar ao Mapa
                </a>
                <a class="btn btn-outline-danger btn-sm" href="<?= url('user/logout') ?>">
                    <i class="fas fa-sign-out-alt me-1"></i>Sair
                </a>
            </div>
        </div>
    </header>

    <main class="container-fluid px-3 px-lg-4 py-4">
        <!-- Resumo -->
        <div class="row g-3 mb-4">
            <div class="col-6 col-lg-3">
                <div class="admin-stat-card">
                    <div class="text-secondary small fw-semibold">Total de Usuários</div>
                    <div id="stat-total-users" class="admin-stat-card__value text-primary mt-1">—</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="admin-stat-card">
                    <div class="text-secondary small fw-semibold">Bloqueados / Banidos</div>
                    <div id="stat-restricted-users" class="admin-stat-card__value text-danger mt-1">—</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="admin-stat-card">
                    <div class="text-secondary small fw-semibold">Total de Pins</div>
                    <div id="stat-total-pins" class="admin-stat-card__value text-dark mt-1">—</div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="admin-stat-card">
                    <div class="text-secondary small fw-semibold">Pins com Dislikes</div>
                    <div id="stat-disliked-pins" class="admin-stat-card__value text-warning mt-1">—</div>
                </div>
            </div>
        </div>

        <!-- Abas -->
        <ul class="nav nav-tabs mb-3" id="adminTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active fw-semibold" id="tab-pins-btn" data-bs-toggle="tab" data-bs-target="#tab-pins" type="button" role="tab">
                    <i class="fas fa-thumbs-down me-1 text-danger"></i>Conteúdos &amp; Mais Mal Avaliados
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link fw-semibold" id="tab-users-btn" data-bs-toggle="tab" data-bs-target="#tab-users" type="button" role="tab">
                    <i class="fas fa-users-cog me-1 text-primary"></i>Usuários
                </button>
            </li>
        </ul>

        <div class="tab-content">
            <!-- Aba Pins / Mais Mal Avaliados -->
            <section class="tab-pane fade show active" id="tab-pins" role="tabpanel">
                <div class="admin-panel-card p-3 p-md-4">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <div>
                            <h5 class="mb-0 fw-bold">Moderação de Pins Culturais</h5>
                            <small class="text-secondary">Visualize os conteúdos mais mal avaliados, edite ou exclua pins.</small>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <input id="admin-pin-search" type="search" class="form-control form-control-sm" style="width: 230px;" placeholder="Buscar título, cidade ou autor..." />
                            <select id="admin-pin-sort" class="form-select form-select-sm" style="width: 230px;">
                                <option value="worst" selected>Mais mal avaliados (Dislikes)</option>
                                <option value="recent">Mais recentes</option>
                                <option value="best">Melhor avaliados (Likes)</option>
                            </select>
                            <button id="admin-refresh-pins-btn" type="button" class="btn btn-outline-secondary btn-sm">
                                <i class="fas fa-rotate-right"></i>
                            </button>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Pin</th>
                                    <th>Localização</th>
                                    <th>Autor</th>
                                    <th>Avaliações</th>
                                    <th>Criado em</th>
                                    <th class="text-end">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="admin-pins-tbody">
                                <tr>
                                    <td colspan="6" class="text-center text-secondary py-4">Carregando pins...</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- Aba Usuários -->
            <section class="tab-pane fade" id="tab-users" role="tabpanel">
                <div class="admin-panel-card p-3 p-md-4">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <div>
                            <h5 class="mb-0 fw-bold">Gerenciamento de Usuários</h5>
                            <small class="text-secondary">Visualize contas cadastradas e bloqueie ou bana usuários quando necessário.</small>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <input id="admin-user-search" type="search" class="form-control form-control-sm" style="width: 220px;" placeholder="Buscar usuário ou cidade..." />
                            <select id="admin-user-status-filter" class="form-select form-select-sm" style="width: 170px;">
                                <option value="">Todos os status</option>
                                <option value="ativo">Ativos</option>
                                <option value="bloqueado">Bloqueados</option>
                                <option value="banido">Banidos</option>
                            </select>
                            <button id="admin-refresh-users-btn" type="button" class="btn btn-outline-secondary btn-sm">
                                <i class="fas fa-rotate-right"></i>
                            </button>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>ID</th>
                                    <th>Usuário</th>
                                    <th>Cidade</th>
                                    <th>Papel</th>
                                    <th>Status</th>
                                    <th>Pins</th>
                                    <th class="text-end">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="admin-users-tbody">
                                <tr>
                                    <td colspan="7" class="text-center text-secondary py-4">Carregando usuários...</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        </div>
    </main>

    <!-- Modal de Edição de Pin -->
    <div class="modal fade" id="editPinModal" tabindex="-1" aria-labelledby="editPinModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form id="admin-edit-pin-form" class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold" id="editPinModalLabel">
                        <i class="fas fa-pen-to-square me-2 text-primary"></i>Editar Pin Cultural
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="edit-pin-id" />
                    <div class="mb-3">
                        <label for="edit-pin-titulo" class="form-label fw-semibold">Título *</label>
                        <input type="text" class="form-control" id="edit-pin-titulo" maxlength="80" required />
                    </div>
                    <div class="mb-3">
                        <label for="edit-pin-categoria" class="form-label fw-semibold">Categoria</label>
                        <select class="form-select" id="edit-pin-categoria">
                            <option value="">Sem categoria</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="edit-pin-descricao" class="form-label fw-semibold">Descrição *</label>
                        <textarea class="form-control" id="edit-pin-descricao" rows="4" maxlength="1000" required></textarea>
                    </div>
                    <div id="edit-pin-remove-photo-wrap" class="form-check d-none">
                        <input class="form-check-input" type="checkbox" id="edit-pin-remove-photo" />
                        <label class="form-check-label text-danger small" for="edit-pin-remove-photo">
                            Remover foto atual deste pin
                        </label>
                    </div>
                    <div id="edit-pin-error" class="alert alert-danger mt-3 mb-0 d-none" role="alert"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" id="edit-pin-submit-btn" class="btn btn-primary">
                        <i class="fas fa-save me-1"></i>Salvar alterações
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div id="admin-toast" class="toast align-items-center border-0 admin-toast" role="alert" aria-live="assertive" aria-atomic="true">
        <div class="d-flex">
            <div id="admin-toast-body" class="toast-body fw-semibold"></div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Fechar"></button>
        </div>
    </div>

    <script type="application/json" id="admin-config-data">
        <?= json_encode($adminConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>
    </script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script type="module" src="<?= url('js/admin.js') ?>?v=<?= (int) @filemtime(__DIR__ . '/../../public/js/admin.js') ?>"></script>
</body>
</html>
