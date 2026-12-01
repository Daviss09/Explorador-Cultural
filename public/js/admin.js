import { createSafeElement, formatDatePtBr, isSafeMediaUrl } from './utils/sanitize.js?v=2';

function readAdminConfig() {
    const el = document.getElementById('admin-config-data');
    if (!el) return {};
    try {
        return JSON.parse(el.textContent || '{}');
    } catch {
        return {};
    }
}

function getCsrfToken(config) {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || config.csrfToken || '';
}

async function apiFetch(url, { method = 'GET', body = null, csrfToken = '' } = {}) {
    const headers = { Accept: 'application/json' };
    if (body !== null) {
        headers['Content-Type'] = 'application/json';
    }
    if (csrfToken) {
        headers['X-CSRF-Token'] = csrfToken;
    }

    const res = await fetch(url, {
        method,
        headers,
        credentials: 'same-origin',
        body: body !== null ? JSON.stringify(body) : undefined,
    });

    let data = null;
    try {
        data = await res.json();
    } catch {
        data = null;
    }

    if (!res.ok || !data?.ok) {
        throw new Error(data?.error || `Erro na requisição (HTTP ${res.status}).`);
    }

    return data;
}

function showAdminToast(toastEl, toastBodyEl, message, variant = 'success') {
    if (!toastEl || !toastBodyEl) return;
    toastEl.classList.remove('text-bg-success', 'text-bg-danger', 'text-bg-warning', 'text-bg-primary');
    const bgClass = variant === 'error' ? 'text-bg-danger' : variant === 'info' ? 'text-bg-primary' : 'text-bg-success';
    toastEl.classList.add(bgClass);
    toastBodyEl.textContent = message;
    const toast = bootstrap.Toast.getOrCreateInstance(toastEl, { delay: 3800 });
    toast.show();
}

function createStatusBadge(status) {
    const map = {
        ativo: { label: 'Ativo', cls: 'bg-success-subtle text-success border border-success-subtle' },
        bloqueado: { label: 'Bloqueado', cls: 'bg-warning-subtle text-warning-emphasis border border-warning-subtle' },
        banido: { label: 'Banido', cls: 'bg-danger-subtle text-danger border border-danger-subtle' },
    };
    const meta = map[status] || map.ativo;
    return createSafeElement('span', {
        className: `badge ${meta.cls}`,
        text: meta.label,
    });
}

document.addEventListener('DOMContentLoaded', async () => {
    const config = readAdminConfig();
    const endpoints = config.endpoints || {};
    const csrf = getCsrfToken(config);
    const currentUserId = Number(config.currentUserId || 0);

    const statTotalUsers = document.getElementById('stat-total-users');
    const statRestrictedUsers = document.getElementById('stat-restricted-users');
    const statTotalPins = document.getElementById('stat-total-pins');
    const statDislikedPins = document.getElementById('stat-disliked-pins');

    const pinsTbody = document.getElementById('admin-pins-tbody');
    const pinSearchInput = document.getElementById('admin-pin-search');
    const pinSortSelect = document.getElementById('admin-pin-sort');
    const refreshPinsBtn = document.getElementById('admin-refresh-pins-btn');

    const usersTbody = document.getElementById('admin-users-tbody');
    const userSearchInput = document.getElementById('admin-user-search');
    const userStatusFilter = document.getElementById('admin-user-status-filter');
    const refreshUsersBtn = document.getElementById('admin-refresh-users-btn');

    const editModalEl = document.getElementById('editPinModal');
    const editModal = editModalEl ? new bootstrap.Modal(editModalEl) : null;
    const editForm = document.getElementById('admin-edit-pin-form');
    const editIdInput = document.getElementById('edit-pin-id');
    const editTituloInput = document.getElementById('edit-pin-titulo');
    const editCategoriaSelect = document.getElementById('edit-pin-categoria');
    const editDescricaoInput = document.getElementById('edit-pin-descricao');
    const editRemovePhotoWrap = document.getElementById('edit-pin-remove-photo-wrap');
    const editRemovePhotoCheck = document.getElementById('edit-pin-remove-photo');
    const editErrorBox = document.getElementById('edit-pin-error');
    const editSubmitBtn = document.getElementById('edit-pin-submit-btn');

    const toastEl = document.getElementById('admin-toast');
    const toastBodyEl = document.getElementById('admin-toast-body');

    if (editCategoriaSelect && Array.isArray(config.categories)) {
        for (const cat of config.categories) {
            editCategoriaSelect.appendChild(createSafeElement('option', { text: cat, attrs: { value: cat } }));
        }
    }

    let allPins = [];
    let allUsers = [];

    function updateStats() {
        if (statTotalUsers) statTotalUsers.textContent = String(allUsers.length);
        if (statRestrictedUsers) {
            const restricted = allUsers.filter((u) => u.status === 'bloqueado' || u.status === 'banido').length;
            statRestrictedUsers.textContent = String(restricted);
        }
        if (statTotalPins) statTotalPins.textContent = String(allPins.length);
        if (statDislikedPins) {
            const disliked = allPins.filter((p) => Number(p.dislikesCount || 0) > 0).length;
            statDislikedPins.textContent = String(disliked);
        }
    }

    function openEditModal(pin) {
        if (!editModal) return;
        editIdInput.value = String(pin.id);
        editTituloInput.value = pin.titulo || '';
        editCategoriaSelect.value = pin.categoria || '';
        editDescricaoInput.value = pin.descricao || '';
        editErrorBox.classList.add('d-none');
        editErrorBox.textContent = '';

        if (pin.imagemUrl) {
            editRemovePhotoWrap.classList.remove('d-none');
            editRemovePhotoCheck.checked = false;
        } else {
            editRemovePhotoWrap.classList.add('d-none');
            editRemovePhotoCheck.checked = false;
        }
        editModal.show();
    }

    function renderPinsTable() {
        if (!pinsTbody) return;
        const term = (pinSearchInput?.value || '').trim().toLowerCase();
        const filtered = allPins.filter((pin) => {
            if (!term) return true;
            const hay = `${pin.titulo} ${pin.cidade} ${pin.estado} ${pin.categoria} ${pin.autorNome || ''}`.toLowerCase();
            return hay.includes(term);
        });

        pinsTbody.replaceChildren();

        if (filtered.length === 0) {
            const tr = createSafeElement('tr');
            const td = createSafeElement('td', {
                className: 'text-center text-secondary py-4',
                text: 'Nenhum pin encontrado.',
                attrs: { colspan: '6' },
            });
            tr.appendChild(td);
            pinsTbody.appendChild(tr);
            return;
        }

        for (const pin of filtered) {
            const tr = createSafeElement('tr');

            // Pin cell
            const tdPin = createSafeElement('td');
            const pinFlex = createSafeElement('div', { className: 'd-flex align-items-center gap-2' });
            if (isSafeMediaUrl(pin.imagemUrl)) {
                const img = createSafeElement('img', {
                    className: 'pin-thumb',
                    attrs: { src: pin.imagemUrl, alt: pin.titulo },
                });
                pinFlex.appendChild(img);
            }
            const pinInfo = createSafeElement('div');
            pinInfo.appendChild(createSafeElement('div', { className: 'fw-semibold', text: pin.titulo }));
            pinInfo.appendChild(
                createSafeElement('small', {
                    className: 'text-secondary',
                    text: pin.categoria || 'Sem categoria',
                })
            );
            pinFlex.appendChild(pinInfo);
            tdPin.appendChild(pinFlex);
            tr.appendChild(tdPin);

            // Localização
            tr.appendChild(
                createSafeElement('td', {
                    text: pin.estado ? `${pin.cidade} — ${pin.estado}` : pin.cidade,
                })
            );

            // Autor
            const tdAutor = createSafeElement('td');
            tdAutor.appendChild(
                createSafeElement('span', {
                    text: pin.autorNome || 'Anônimo',
                    className: 'me-1',
                })
            );
            if (pin.autorStatus && pin.autorStatus !== 'ativo') {
                tdAutor.appendChild(createStatusBadge(pin.autorStatus));
            }
            tr.appendChild(tdAutor);

            // Avaliações
            const tdEval = createSafeElement('td');
            const evalWrap = createSafeElement('div', { className: 'd-flex align-items-center gap-2 flex-wrap' });
            const likesBadge = createSafeElement('span', {
                className: 'badge bg-success-subtle text-success border border-success-subtle',
                text: `👍 ${pin.likesCount ?? 0}`,
            });
            const dislikesBadge = createSafeElement('span', {
                className:
                    Number(pin.dislikesCount || 0) > 0
                        ? 'badge bg-danger text-white'
                        : 'badge bg-light text-secondary border',
                text: `👎 ${pin.dislikesCount ?? 0}`,
            });
            const score = Number(pin.likesCount || 0) - Number(pin.dislikesCount || 0);
            const scoreText = createSafeElement('small', {
                className: score < 0 ? 'text-danger fw-bold' : 'text-secondary',
                text: `Saldo: ${score > 0 ? '+' : ''}${score}`,
            });
            evalWrap.appendChild(likesBadge);
            evalWrap.appendChild(dislikesBadge);
            evalWrap.appendChild(scoreText);
            tdEval.appendChild(evalWrap);
            tr.appendChild(tdEval);

            // Data
            tr.appendChild(
                createSafeElement('td', {
                    className: 'small text-secondary',
                    text: formatDatePtBr(pin.criadoEm),
                })
            );

            // Ações
            const tdActions = createSafeElement('td', { className: 'text-end' });
            const btnGroup = createSafeElement('div', { className: 'btn-group btn-group-sm' });

            const viewLink = createSafeElement('a', {
                className: 'btn btn-outline-secondary',
                attrs: {
                    href: `${config.mapUrl}?pinId=${encodeURIComponent(String(pin.id))}`,
                    title: 'Ver no mapa',
                },
            });
            viewLink.appendChild(createSafeElement('i', { className: 'fas fa-map-pin' }));

            const editBtn = createSafeElement('button', {
                className: 'btn btn-outline-primary',
                attrs: { type: 'button', title: 'Editar pin' },
            });
            editBtn.appendChild(createSafeElement('i', { className: 'fas fa-pen' }));
            editBtn.addEventListener('click', () => openEditModal(pin));

            const deleteBtn = createSafeElement('button', {
                className: 'btn btn-outline-danger',
                attrs: { type: 'button', title: 'Excluir pin' },
            });
            deleteBtn.appendChild(createSafeElement('i', { className: 'fas fa-trash-alt' }));
            deleteBtn.addEventListener('click', async () => {
                if (!window.confirm(`Deseja realmente excluir o pin "${pin.titulo}"?`)) {
                    return;
                }
                deleteBtn.disabled = true;
                try {
                    await apiFetch(`${endpoints.pinDelete}?id=${encodeURIComponent(String(pin.id))}`, {
                        method: 'DELETE',
                        body: { id: pin.id },
                        csrfToken: csrf,
                    });
                    allPins = allPins.filter((p) => Number(p.id) !== Number(pin.id));
                    renderPinsTable();
                    updateStats();
                    showAdminToast(toastEl, toastBodyEl, `Pin "${pin.titulo}" excluído.`, 'success');
                } catch (err) {
                    deleteBtn.disabled = false;
                    showAdminToast(toastEl, toastBodyEl, err.message, 'error');
                }
            });

            btnGroup.appendChild(viewLink);
            btnGroup.appendChild(editBtn);
            btnGroup.appendChild(deleteBtn);
            tdActions.appendChild(btnGroup);
            tr.appendChild(tdActions);

            pinsTbody.appendChild(tr);
        }
    }

    function renderUsersTable() {
        if (!usersTbody) return;
        const term = (userSearchInput?.value || '').trim().toLowerCase();
        const statusFilter = userStatusFilter?.value || '';

        const filtered = allUsers.filter((user) => {
            if (statusFilter && user.status !== statusFilter) return false;
            if (!term) return true;
            const hay = `${user.nome} ${user.cidade || ''} ${user.id}`.toLowerCase();
            return hay.includes(term);
        });

        usersTbody.replaceChildren();

        if (filtered.length === 0) {
            const tr = createSafeElement('tr');
            tr.appendChild(
                createSafeElement('td', {
                    className: 'text-center text-secondary py-4',
                    text: 'Nenhum usuário encontrado.',
                    attrs: { colspan: '7' },
                })
            );
            usersTbody.appendChild(tr);
            return;
        }

        for (const user of filtered) {
            const tr = createSafeElement('tr');
            const isSelf = Number(user.id) === currentUserId;

            tr.appendChild(createSafeElement('td', { className: 'text-secondary', text: `#${user.id}` }));

            const tdName = createSafeElement('td');
            tdName.appendChild(createSafeElement('span', { className: 'fw-semibold', text: user.nome }));
            if (isSelf) {
                tdName.appendChild(
                    createSafeElement('span', {
                        className: 'badge bg-info-subtle text-info-emphasis ms-1',
                        text: 'Você',
                    })
                );
            }
            tr.appendChild(tdName);

            tr.appendChild(createSafeElement('td', { text: user.cidade || '—' }));

            const tdRole = createSafeElement('td');
            tdRole.appendChild(
                createSafeElement('span', {
                    className: user.is_admin
                        ? 'badge bg-primary-subtle text-primary border border-primary-subtle'
                        : 'badge bg-light text-secondary border',
                    text: user.is_admin ? 'Administrador' : 'Usuário',
                })
            );
            tr.appendChild(tdRole);

            const tdStatus = createSafeElement('td');
            tdStatus.appendChild(createStatusBadge(user.status));
            tr.appendChild(tdStatus);

            tr.appendChild(createSafeElement('td', { text: String(user.pins_count ?? 0) }));

            const tdActions = createSafeElement('td', { className: 'text-end' });
            if (isSelf) {
                tdActions.appendChild(
                    createSafeElement('span', { className: 'text-secondary small', text: 'Conta atual' })
                );
            } else {
                const wrap = createSafeElement('div', { className: 'd-inline-flex flex-wrap gap-1 justify-content-end' });

                const applyStatus = async (nextStatus, btn) => {
                    const verb =
                        nextStatus === 'bloqueado'
                            ? 'bloquear'
                            : nextStatus === 'banido'
                            ? 'banir'
                            : 'reativar';
                    if (!window.confirm(`Deseja realmente ${verb} o usuário "${user.nome}"?`)) {
                        return;
                    }
                    btn.disabled = true;
                    try {
                        await apiFetch(endpoints.userStatus, {
                            method: 'POST',
                            body: { userId: user.id, status: nextStatus },
                            csrfToken: csrf,
                        });
                        user.status = nextStatus;
                        renderUsersTable();
                        updateStats();
                        showAdminToast(toastEl, toastBodyEl, `Status de "${user.nome}" atualizado para ${nextStatus}.`, 'success');
                    } catch (err) {
                        btn.disabled = false;
                        showAdminToast(toastEl, toastBodyEl, err.message, 'error');
                    }
                };

                if (user.status === 'ativo') {
                    const blockBtn = createSafeElement('button', {
                        className: 'btn btn-outline-warning btn-sm',
                        text: 'Bloquear',
                        attrs: { type: 'button' },
                    });
                    blockBtn.addEventListener('click', () => applyStatus('bloqueado', blockBtn));
                    wrap.appendChild(blockBtn);
                } else {
                    const unblockBtn = createSafeElement('button', {
                        className: 'btn btn-outline-success btn-sm',
                        text: user.status === 'banido' ? 'Reativar' : 'Desbloquear',
                        attrs: { type: 'button' },
                    });
                    unblockBtn.addEventListener('click', () => applyStatus('ativo', unblockBtn));
                    wrap.appendChild(unblockBtn);
                }

                if (user.status !== 'banido') {
                    const banBtn = createSafeElement('button', {
                        className: 'btn btn-outline-danger btn-sm',
                        text: 'Banir',
                        attrs: { type: 'button' },
                    });
                    banBtn.addEventListener('click', () => applyStatus('banido', banBtn));
                    wrap.appendChild(banBtn);
                }

                const adminBtn = createSafeElement('button', {
                    className: user.is_admin ? 'btn btn-outline-secondary btn-sm' : 'btn btn-outline-primary btn-sm',
                    text: user.is_admin ? 'Remover Admin' : 'Tornar Admin',
                    attrs: { type: 'button' },
                });
                adminBtn.addEventListener('click', async () => {
                    const nextAdmin = !user.is_admin;
                    adminBtn.disabled = true;
                    try {
                        await apiFetch(endpoints.toggleAdmin, {
                            method: 'POST',
                            body: { userId: user.id, isAdmin: nextAdmin },
                            csrfToken: csrf,
                        });
                        user.is_admin = nextAdmin;
                        renderUsersTable();
                        showAdminToast(
                            toastEl,
                            toastBodyEl,
                            nextAdmin
                                ? `"${user.nome}" agora é administrador.`
                                : `Permissão de administrador removida de "${user.nome}".`,
                            'success'
                        );
                    } catch (err) {
                        adminBtn.disabled = false;
                        showAdminToast(toastEl, toastBodyEl, err.message, 'error');
                    }
                });
                wrap.appendChild(adminBtn);

                tdActions.appendChild(wrap);
            }

            tr.appendChild(tdActions);
            usersTbody.appendChild(tr);
        }
    }

    async function loadPins() {
        const sort = pinSortSelect?.value || 'worst';
        try {
            const data = await apiFetch(`${endpoints.pins}?sort=${encodeURIComponent(sort)}`);
            allPins = Array.isArray(data.pins) ? data.pins : [];
            renderPinsTable();
            updateStats();
        } catch (err) {
            showAdminToast(toastEl, toastBodyEl, err.message, 'error');
        }
    }

    async function loadUsers() {
        try {
            const data = await apiFetch(endpoints.users);
            allUsers = Array.isArray(data.users) ? data.users : [];
            renderUsersTable();
            updateStats();
        } catch (err) {
            showAdminToast(toastEl, toastBodyEl, err.message, 'error');
        }
    }

    pinSearchInput?.addEventListener('input', renderPinsTable);
    pinSortSelect?.addEventListener('change', loadPins);
    refreshPinsBtn?.addEventListener('click', loadPins);

    userSearchInput?.addEventListener('input', renderUsersTable);
    userStatusFilter?.addEventListener('change', renderUsersTable);
    refreshUsersBtn?.addEventListener('click', loadUsers);

    editForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        editErrorBox.classList.add('d-none');
        editErrorBox.textContent = '';

        const pinId = Number(editIdInput.value);
        if (!Number.isInteger(pinId) || pinId <= 0) return;

        editSubmitBtn.disabled = true;
        try {
            const data = await apiFetch(`${endpoints.pinUpdate}?id=${encodeURIComponent(String(pinId))}`, {
                method: 'POST',
                body: {
                    id: pinId,
                    titulo: editTituloInput.value,
                    categoria: editCategoriaSelect.value,
                    descricao: editDescricaoInput.value,
                    remover_foto: editRemovePhotoCheck.checked,
                },
                csrfToken: csrf,
            });
            const updated = data.pin;
            if (updated) {
                allPins = allPins.map((p) => (Number(p.id) === pinId ? { ...p, ...updated } : p));
                renderPinsTable();
            }
            editModal?.hide();
            showAdminToast(toastEl, toastBodyEl, 'Pin atualizado com sucesso.', 'success');
        } catch (err) {
            editErrorBox.textContent = err.message;
            editErrorBox.classList.remove('d-none');
        } finally {
            editSubmitBtn.disabled = false;
        }
    });

    await Promise.all([loadPins(), loadUsers()]);
});
