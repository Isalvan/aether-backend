/**
 * Consola de desarrollo para aether-backend
 * Módulo ES sin dependencias externas.
 */

// -----------------------------------------------------------------------------
// Control del tema visual (claro / oscuro / sistema)
// -----------------------------------------------------------------------------

const THEME_STORAGE_KEY = 'aether-console-theme';

function getStoredTheme() {
  try {
    return localStorage.getItem(THEME_STORAGE_KEY);
  } catch {
    return null;
  }
}

function setStoredTheme(theme) {
  try {
    if (theme === 'light' || theme === 'dark') {
      localStorage.setItem(THEME_STORAGE_KEY, theme);
    } else {
      localStorage.removeItem(THEME_STORAGE_KEY);
    }
  } catch {
    // Manejo seguro si localStorage está bloqueado o no disponible
  }
}

function applyTheme(theme) {
  if (theme === 'light' || theme === 'dark') {
    document.documentElement.setAttribute('data-theme', theme);
  } else {
    document.documentElement.removeAttribute('data-theme');
  }
}

// Aplicar tema inmediatamente al cargar el módulo (sin esperar al DOM)
let currentTheme = getStoredTheme();
if (currentTheme !== 'light' && currentTheme !== 'dark') {
  currentTheme = 'system';
}
applyTheme(currentTheme);

function getThemeLabel(theme) {
  if (theme === 'light') return 'Tema: claro';
  if (theme === 'dark') return 'Tema: oscuro';
  return 'Tema: sistema';
}

function getThemeAriaLabel(theme) {
  if (theme === 'light') return 'Tema actual: claro. Pulsa para cambiar a oscuro';
  if (theme === 'dark') return 'Tema actual: oscuro. Pulsa para cambiar a sistema';
  return 'Tema actual: sistema. Pulsa para cambiar a claro';
}

function updateThemeToggleBtn() {
  const btn = document.getElementById('theme-toggle');
  if (!btn) return;
  btn.textContent = getThemeLabel(currentTheme);
  btn.setAttribute('aria-label', getThemeAriaLabel(currentTheme));
}

function cycleTheme() {
  if (currentTheme === 'system') {
    currentTheme = 'light';
  } else if (currentTheme === 'light') {
    currentTheme = 'dark';
  } else {
    currentTheme = 'system';
  }
  setStoredTheme(currentTheme);
  applyTheme(currentTheme);
  updateThemeToggleBtn();
}

// Estado global de la aplicación en memoria
const state = {
  currentUser: null,
  activeView: 'auth',
  pagination: {
    users: { page: 1, lastPage: 1 },
    invitations: { page: 1, lastPage: 1 },
    adminApps: { page: 1, lastPage: 1 },
    appUsers: { page: 1, lastPage: 1, appId: null },
    audit: { page: 1, lastPage: 1 },
    notifications: { page: 1, lastPage: 1 },
    outbox: { page: 1, lastPage: 1 },
  },
};

// -----------------------------------------------------------------------------
// Utilidades del DOM (inserción segura: textContent o nodos, nunca innerHTML con datos)
// -----------------------------------------------------------------------------

function el(tag, options = {}) {
  const node = document.createElement(tag);
  if (options.className) node.className = options.className;
  if (options.text !== undefined && options.text !== null) node.textContent = String(options.text);
  if (options.attrs) {
    for (const [key, value] of Object.entries(options.attrs)) {
      if (value !== null && value !== undefined) {
        node.setAttribute(key, String(value));
      }
    }
  }
  if (options.children) {
    for (const child of options.children) {
      if (child) node.appendChild(child);
    }
  }
  return node;
}

function clearNode(node) {
  while (node.firstChild) {
    node.removeChild(node.firstChild);
  }
}

function formatDate(isoString) {
  if (!isoString) return '—';
  try {
    const d = new Date(isoString);
    if (isNaN(d.getTime())) return isoString;
    return d.toLocaleString('es-ES', {
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
    });
  } catch {
    return isoString;
  }
}

function createBadge(type, label) {
  return el('span', { className: `badge badge-${type}`, text: label || type });
}

// -----------------------------------------------------------------------------
// Avisos globales
// -----------------------------------------------------------------------------

function showAlert(type, message) {
  const container = document.getElementById('global-alert-container');
  if (!container) return;

  const alert = el('div', {
    className: `alert alert-${type}`,
    children: [
      el('span', { text: message }),
      el('button', {
        className: 'alert-close',
        text: '×',
        attrs: { type: 'button' },
      }),
    ],
  });

  const closeBtn = alert.querySelector('.alert-close');
  if (closeBtn) {
    closeBtn.addEventListener('click', () => alert.remove());
  }

  container.prepend(alert);

  // Auto-cierre tras 8 segundos en avisos no críticos
  if (type === 'success' || type === 'info') {
    setTimeout(() => {
      if (alert.parentNode) alert.remove();
    }, 8000);
  }
}

function clearFormErrors(form) {
  if (!form) return;
  const errors = form.querySelectorAll('.field-error');
  errors.forEach((err) => {
    err.textContent = '';
  });
}

function setFormErrors(form, errorsObj) {
  if (!form || !errorsObj) return;
  for (const [field, messages] of Object.entries(errorsObj)) {
    const errorContainer = form.querySelector(`[data-error-for="${field}"]`);
    if (errorContainer) {
      const msg = Array.isArray(messages) ? messages.join(' ') : String(messages);
      errorContainer.textContent = msg;
    }
  }
}

// -----------------------------------------------------------------------------
// Panel "Última petición" (depuración)
// -----------------------------------------------------------------------------

function updateDebugPanel(method, url, status, durationMs, body) {
  const badgeMethod = document.getElementById('debug-badge-method');
  const summaryUrl = document.getElementById('debug-summary-url');
  const badgeStatus = document.getElementById('debug-badge-status');
  const summaryTime = document.getElementById('debug-summary-time');

  const detailMethod = document.getElementById('debug-detail-method');
  const detailUrl = document.getElementById('debug-detail-url');
  const detailStatus = document.getElementById('debug-detail-status');
  const detailDuration = document.getElementById('debug-detail-duration');
  const detailBody = document.getElementById('debug-detail-body');

  if (badgeMethod) badgeMethod.textContent = method;
  if (summaryUrl) summaryUrl.textContent = url;
  if (summaryTime) summaryTime.textContent = `${durationMs}ms`;

  if (badgeStatus) {
    badgeStatus.textContent = String(status);
    badgeStatus.className = 'badge';
    if (status >= 200 && status < 300) {
      badgeStatus.classList.add('badge-active');
    } else if (status === 401 || status === 403 || status === 409 || status === 422) {
      badgeStatus.classList.add('badge-warning');
    } else {
      badgeStatus.classList.add('badge-deleted');
    }
  }

  if (detailMethod) detailMethod.textContent = method;
  if (detailUrl) detailUrl.textContent = url;
  if (detailStatus) detailStatus.textContent = String(status);
  if (detailDuration) detailDuration.textContent = `${durationMs} ms`;

  if (detailBody) {
    if (body === null || body === undefined || body === '') {
      detailBody.textContent = '(Sin cuerpo de respuesta)';
    } else if (typeof body === 'object') {
      detailBody.textContent = JSON.stringify(body, null, 2);
    } else {
      detailBody.textContent = String(body);
    }
  }
}

// -----------------------------------------------------------------------------
// Cliente HTTP centralizado (apiFetch)
// -----------------------------------------------------------------------------

async function apiFetch(url, options = {}) {
  const method = options.method || 'GET';
  const headers = {
    Accept: 'application/json',
    ...(options.headers || {}),
  };

  let body = options.body;
  if (body && typeof body === 'object' && !(body instanceof FormData)) {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(body);
  }

  const startTime = performance.now();
  let response;
  let responseData = null;

  try {
    response = await fetch(url, {
      method,
      headers,
      body,
      credentials: 'same-origin',
    });
  } catch (netError) {
    const duration = Math.round(performance.now() - startTime);
    updateDebugPanel(method, url, 0, duration, { error: netError.message });
    showAlert('danger', `Error de red al conectar con el servidor: ${netError.message}`);
    return { ok: false, status: 0, data: null, error: netError };
  }

  const duration = Math.round(performance.now() - startTime);

  // Leer respuesta según Content-Type
  const contentType = response.headers.get('content-type') || '';
  if (response.status !== 204 && contentType.includes('application/json')) {
    try {
      responseData = await response.json();
    } catch {
      responseData = null;
    }
  } else if (response.status !== 204) {
    try {
      responseData = await response.text();
    } catch {
      responseData = null;
    }
  }

  updateDebugPanel(method, url, response.status, duration, responseData);

  // Manejo uniforme de errores según requisitos
  if (!response.ok) {
    const errorMsg = responseData?.message || `Error HTTP ${response.status}`;

    if (response.status === 401) {
      // Sesión expirada o inválida: volver a la pantalla de acceso
      if (state.currentUser !== null) {
        showAlert('warning', errorMsg || 'Sesión no válida o caducada. Inicia sesión de nuevo.');
      }
      setSessionUser(null);
      navigateTo('auth');
    } else if (response.status === 403) {
      showAlert('danger', errorMsg || 'Acceso denegado: permiso insuficiente.');
    } else if (response.status === 409) {
      showAlert('warning', errorMsg || 'Conflicto de negocio en la operación.');
    } else if (response.status === 419) {
      showAlert('warning', errorMsg || 'Token CSRF no válido o expirado.');
    } else if (response.status === 429) {
      showAlert('danger', errorMsg || 'Límite de peticiones excedido (rate limiting).');
    } else if (response.status === 422) {
      // Validación: los formularios pintan sus propios campos
    } else if (response.status === 404) {
      // 404 se gestiona de forma específica en cada pantalla
    } else if (response.status === 503) {
      showAlert('warning', errorMsg || 'El broker de mensajes no está disponible.');
    } else {
      showAlert('danger', errorMsg);
    }
  }

  return {
    ok: response.ok,
    status: response.status,
    data: responseData,
  };
}

// -----------------------------------------------------------------------------
// Sesión y navegación
// -----------------------------------------------------------------------------

function setSessionUser(user) {
  state.currentUser = user;
  const userBadge = document.getElementById('user-badge');
  const userText = document.getElementById('header-user-text');
  const logoutBtn = document.getElementById('header-logout-btn');
  const adminNav = document.getElementById('admin-nav-group');
  const navItemNotifications = document.getElementById('nav-item-notifications');

  if (user) {
    if (userBadge) userBadge.classList.add('authenticated');
    if (userText) userText.textContent = `${user.name} (${user.role}) [${user.email}]`;
    if (logoutBtn) logoutBtn.classList.remove('hidden');

    if (user.role === 'admin') {
      if (adminNav) adminNav.classList.remove('hidden');
    } else {
      if (adminNav) adminNav.classList.add('hidden');
    }

    if (navItemNotifications) {
      navItemNotifications.classList.remove('hidden');
    }
    updateUnreadNotificationsCount();
  } else {
    if (userBadge) userBadge.classList.remove('authenticated');
    if (userText) userText.textContent = 'Sin sesión';
    if (logoutBtn) logoutBtn.classList.remove('hidden');
    if (logoutBtn) logoutBtn.classList.add('hidden');
    if (adminNav) adminNav.classList.add('hidden');

    if (navItemNotifications) {
      navItemNotifications.classList.add('hidden');
      navItemNotifications.textContent = 'Notificaciones';
    }
  }
}

async function checkSession() {
  const res = await apiFetch('/api/v1/auth/me');
  if (res.ok && res.data?.user) {
    setSessionUser(res.data.user);
    return res.data.user;
  } else {
    setSessionUser(null);
    return null;
  }
}

function navigateTo(viewId) {
  // Al cambiar de sección no debe quedar ninguna ventana emergente abierta encima.
  document.querySelectorAll('.modal-backdrop').forEach((modal) => modal.classList.add('hidden'));
  document.querySelectorAll('.token-alert').forEach((box) => box.classList.add('hidden'));
  const alertTruncated = document.getElementById('alert-failed-truncated');
  if (alertTruncated) alertTruncated.classList.add('hidden');

  // Comprobar si la vista requiere permiso admin
  const adminViews = ['admin-users', 'admin-invitations', 'admin-apps', 'admin-audit', 'admin-events'];
  if (adminViews.includes(viewId) && state.currentUser?.role !== 'admin') {
    showAlert('danger', 'Se requiere rol de administrador para acceder a esta sección.');
    viewId = state.currentUser ? 'account' : 'auth';
  }

  // Comprobar si la vista requiere sesión iniciada
  if (viewId === 'notifications' && !state.currentUser) {
    showAlert('warning', 'Inicia sesión para ver tus notificaciones.');
    viewId = 'auth';
  }

  state.activeView = viewId;

  // Actualizar botones de navegación
  const navItems = document.querySelectorAll('.sidebar-nav .nav-item');
  navItems.forEach((btn) => {
    if (btn.getAttribute('data-view') === viewId) {
      btn.classList.add('active');
    } else {
      btn.classList.remove('active');
    }
  });

  // Actualizar visibilidad de vistas
  const views = document.querySelectorAll('.view-section');
  views.forEach((sec) => {
    if (sec.id === `view-${viewId}`) {
      sec.classList.add('active');
    } else {
      sec.classList.remove('active');
    }
  });

  // Actualizar título de cabecera
  const viewTitle = document.getElementById('current-view-title');
  const activeBtn = document.querySelector(`.sidebar-nav .nav-item[data-view="${viewId}"]`);
  if (viewTitle && activeBtn) {
    viewTitle.textContent = viewId === 'notifications' ? 'Notificaciones' : activeBtn.textContent;
  }

  // Cargar datos correspondientes a la vista
  if (viewId === 'account') loadAccountDetails();
  if (viewId === 'my-apps') loadMyApplications();
  if (viewId === 'notifications') {
    loadNotifications(1);
    updateUnreadNotificationsCount();
  }
  if (viewId === 'admin-users') loadUsers();
  if (viewId === 'admin-invitations') loadInvitations();
  if (viewId === 'admin-apps') loadAdminApplications();
  if (viewId === 'admin-audit') loadAuditEntries();
  if (viewId === 'admin-events') loadAdminEvents();
  if (viewId === 'status') loadHealthStatus();
}

// -----------------------------------------------------------------------------
// Retorno de Google (OAuth2 callback)
// -----------------------------------------------------------------------------

function handleGoogleCallbackParams() {
  const urlParams = new URLSearchParams(window.location.search);
  const google = urlParams.get('google');
  if (!google) return false;

  const action = urlParams.get('action');
  const code = urlParams.get('code');

  if (google === 'ok') {
    let msg = 'Operación con Google completada correctamente.';
    if (action === 'login') {
      msg = 'Sesión iniciada con Google correctamente.';
    } else if (action === 'registered') {
      msg = 'Registro con Google completado correctamente.';
    } else if (action === 'linked') {
      msg = 'Cuenta de Google vinculada correctamente.';
    }
    showAlert('success', msg);
  } else if (google === 'error') {
    let msg = 'Error en la autenticación con Google.';
    if (code === 'not_allowed') {
      msg = 'No se ha podido entrar con esa cuenta de Google';
    } else if (code === 'email_not_verified') {
      msg = 'El correo de Google no está verificado.';
    } else if (code === 'already_linked') {
      msg = 'Esta cuenta de Google ya está vinculada a otra cuenta o tu cuenta ya tiene una identidad de Google vinculada.';
    } else if (code === 'provider_error') {
      msg = 'Error en el proveedor de Google o el usuario canceló la autenticación.';
    } else if (code === 'not_configured') {
      msg = 'Google no está configurado en este entorno (faltan GOOGLE_CLIENT_ID y GOOGLE_CLIENT_SECRET)';
    } else if (code === 'unauthenticated') {
      msg = 'Debes iniciar sesión para vincular tu cuenta de Google.';
    } else if (code) {
      msg = `Error de autenticación con Google (${code}).`;
    }
    showAlert('danger', msg);
  }

  // Limpiar parámetros de la URL usando history.replaceState
  const currentUrl = new URL(window.location.href);
  currentUrl.searchParams.delete('google');
  currentUrl.searchParams.delete('action');
  currentUrl.searchParams.delete('code');
  const cleanSearch = currentUrl.searchParams.toString();
  const newUrl = currentUrl.pathname + (cleanSearch ? `?${cleanSearch}` : '') + currentUrl.hash;
  window.history.replaceState({}, document.title, newUrl);

  return google === 'ok';
}

// -----------------------------------------------------------------------------
// Pantalla 1: Acceso (Login, Registro y Restablecimiento)
// -----------------------------------------------------------------------------

function setupAuthForms() {
  const formLogin = document.getElementById('form-login');
  if (formLogin) {
    formLogin.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(formLogin);

      const email = formLogin.email.value.trim();
      const password = formLogin.password.value;

      const res = await apiFetch('/api/v1/auth/login', {
        method: 'POST',
        body: { email, password },
      });

      if (res.ok && res.data?.user) {
        setSessionUser(res.data.user);
        showAlert('success', `Sesión iniciada correctamente como ${res.data.user.name}.`);
        formLogin.reset();
        navigateTo('account');
      } else if (res.status === 422) {
        setFormErrors(formLogin, res.data?.errors);
      }
    });
  }

  const btnGoogleLogin = document.getElementById('btn-google-login');
  if (btnGoogleLogin) {
    btnGoogleLogin.addEventListener('click', () => {
      window.location.href = '/api/v1/auth/google/redirect?intent=login';
    });
  }

  const formRegister = document.getElementById('form-register');
  if (formRegister) {
    formRegister.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(formRegister);

      const name = formRegister.name.value.trim();
      const email = formRegister.email.value.trim();
      const password = formRegister.password.value;
      const invitation_token = formRegister.invitation_token.value.trim();

      const res = await apiFetch('/api/v1/auth/register', {
        method: 'POST',
        body: { name, email, password, invitation_token },
      });

      if (res.ok && res.data?.user) {
        setSessionUser(res.data.user);
        showAlert('success', `Cuenta creada e iniciada correctamente para ${res.data.user.name}.`);
        formRegister.reset();
        navigateTo('account');
      } else if (res.status === 422) {
        setFormErrors(formRegister, res.data?.errors);
      }
    });
  }

  const btnGoogleRegister = document.getElementById('btn-google-register');
  if (btnGoogleRegister) {
    btnGoogleRegister.addEventListener('click', async () => {
      if (formRegister) clearFormErrors(formRegister);
      const token = document.getElementById('reg-token')?.value.trim();
      if (!token) {
        if (formRegister) {
          setFormErrors(formRegister, {
            invitation_token: ['Introduce el token de invitación para registrarte con Google.'],
          });
        }
        showAlert('warning', 'Introduce el token de invitación antes de continuar con Google.');
        return;
      }

      const res = await apiFetch('/api/v1/auth/google/invitation', {
        method: 'POST',
        body: { invitation_token: token },
      });

      if (res.ok) {
        window.location.href = '/api/v1/auth/google/redirect?intent=register';
      } else {
        if (res.status === 422 && formRegister) {
          setFormErrors(formRegister, res.data?.errors);
        }
        if (res.status === 422) {
          showAlert('danger', res.data?.message || 'El token de invitación no es válido.');
        } else if (res.status === 404) {
          showAlert('danger', 'Endpoint de invitación de Google no encontrado (HTTP 404).');
        }
      }
    });
  }

  const formPasswordReset = document.getElementById('form-password-reset');
  if (formPasswordReset) {
    formPasswordReset.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(formPasswordReset);

      const email = formPasswordReset.email.value.trim();
      const token = formPasswordReset.token.value.trim();
      const password = formPasswordReset.password.value;
      const password_confirmation = formPasswordReset.password_confirmation.value;

      const res = await apiFetch('/api/v1/auth/password/reset', {
        method: 'POST',
        body: { email, token, password, password_confirmation },
      });

      if (res.ok) {
        showAlert('success', 'Contraseña restablecida correctamente. Ya puedes iniciar sesión con tu nueva contraseña.');
        formPasswordReset.reset();
        const loginEmail = document.getElementById('login-email');
        if (loginEmail) {
          loginEmail.value = email;
        }
        document.getElementById('login-password')?.focus();
      } else if (res.status === 422) {
        setFormErrors(formPasswordReset, res.data?.errors);
      }
    });
  }
}

// -----------------------------------------------------------------------------
// Pantalla 2: Mi cuenta (Identidad, Contraseña, Google y Sesiones)
// -----------------------------------------------------------------------------

async function loadAccountDetails() {
  const container = document.getElementById('account-details');
  if (!container) return;

  clearNode(container);
  container.appendChild(el('p', { className: 'text-muted', text: 'Cargando datos de cuenta...' }));

  const res = await apiFetch('/api/v1/auth/me');
  clearNode(container);

  if (!res.ok || !res.data?.user) {
    container.appendChild(el('p', { className: 'text-danger', text: 'No se pudo obtener la identidad de la sesión.' }));
    return;
  }

  const user = res.data.user;
  setSessionUser(user);

  const hasPassword = Boolean(user.has_password ?? res.data?.has_password);
  const googleLinked = Boolean(user.google_linked ?? res.data?.google_linked);

  const fields = [
    { label: 'Identificador (UUID)', value: user.id },
    { label: 'Nombre completo', value: user.name },
    { label: 'Correo electrónico', value: user.email },
    { label: 'Rol asignado', badge: createBadge(user.role, user.role) },
    { label: 'Estado de cuenta', badge: createBadge(user.status, user.status) },
    { label: 'Contraseña configurada', badge: createBadge(hasPassword ? 'active' : 'disabled', hasPassword ? 'Sí' : 'No') },
    { label: 'Google vinculado', badge: createBadge(googleLinked ? 'active' : 'disabled', googleLinked ? 'Sí' : 'No') },
  ];

  fields.forEach((item) => {
    const row = el('div', {
      className: 'detail-row',
      children: [
        el('div', { className: 'detail-label', text: item.label }),
        el('div', {
          className: 'detail-value',
          children: item.badge ? [item.badge] : [el('span', { text: item.value })],
        }),
      ],
    });
    container.appendChild(row);
  });

  // Configuración de la tarjeta "Contraseña" según has_password
  const cardTitle = document.getElementById('title-account-password');
  const cardDesc = document.getElementById('desc-account-password');
  const currentPwdGroup = document.getElementById('group-current-password');
  const submitBtn = document.getElementById('btn-submit-account-password');

  if (hasPassword) {
    if (cardTitle) cardTitle.textContent = 'Cambiar contraseña';
    if (cardDesc) cardDesc.textContent = 'Actualiza la contraseña de tu cuenta (PUT /api/v1/account/password).';
    if (currentPwdGroup) currentPwdGroup.classList.remove('hidden');
    if (submitBtn) submitBtn.textContent = 'Cambiar contraseña';
  } else {
    if (cardTitle) cardTitle.textContent = 'Establecer contraseña';
    if (cardDesc) cardDesc.textContent = 'Tu cuenta no tiene contraseña configurada. Puedes establecer una ahora (PUT /api/v1/account/password).';
    if (currentPwdGroup) currentPwdGroup.classList.add('hidden');
    if (submitBtn) submitBtn.textContent = 'Establecer contraseña';
  }

  // Cargar perfil y preferencias de la cuenta
  await loadAccountProfile();
  await loadAccountPreferences();

  // Cargar identidades de Google
  await loadAccountIdentities();
}

async function loadAccountIdentities() {
  const container = document.getElementById('account-google-content');
  if (!container) return;

  clearNode(container);
  container.appendChild(el('p', { className: 'text-muted text-sm', text: 'Consultando identidades de cuenta...' }));

  const res = await apiFetch('/api/v1/account/identities');
  clearNode(container);

  if (res.status === 404) {
    container.appendChild(
      el('p', {
        className: 'text-warning text-sm',
        text: 'Endpoint de identidades aún no disponible (404 Not Found · Fase 4 en desarrollo).',
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    container.appendChild(el('p', { className: 'text-danger text-sm', text: 'No se pudieron consultar las identidades de la cuenta.' }));
    return;
  }

  const identities = res.data.data;
  const googleIdentity = identities.find((item) => item.provider === 'google');

  if (!googleIdentity) {
    container.appendChild(
      el('p', {
        className: 'text-sm text-muted mb-3',
        text: 'No tienes ninguna cuenta de Google vinculada actualmente.',
      })
    );
    const btnLink = el('button', {
      className: 'btn btn-outline',
      text: 'Vincular Google',
      attrs: { type: 'button' },
    });
    btnLink.addEventListener('click', () => {
      window.location.href = '/api/v1/auth/google/redirect?intent=link';
    });
    container.appendChild(btnLink);
  } else {
    const details = el('div', { className: 'details-list mb-3' });
    [
      { label: 'Proveedor', value: 'Google' },
      { label: 'Correo de Google', value: googleIdentity.provider_email || '—' },
      { label: 'Vinculado el', value: formatDate(googleIdentity.linked_at) },
      { label: 'Último uso', value: formatDate(googleIdentity.last_used_at) },
    ].forEach((item) => {
      details.appendChild(
        el('div', {
          className: 'detail-row',
          children: [
            el('div', { className: 'detail-label', text: item.label }),
            el('div', { className: 'detail-value', text: item.value }),
          ],
        })
      );
    });
    container.appendChild(details);

    const btnUnlink = el('button', {
      className: 'btn btn-danger-outline',
      text: 'Desvincular',
      attrs: { type: 'button' },
    });
    btnUnlink.addEventListener('click', async () => {
      if (!confirm('¿Seguro que deseas desvincular tu cuenta de Google? Si tu cuenta no tiene contraseña configurada, no podrás iniciar sesión.')) {
        return;
      }
      const r = await apiFetch('/api/v1/account/identities/google', { method: 'DELETE' });
      if (r.ok) {
        showAlert('success', 'Cuenta de Google desvinculada correctamente.');
        loadAccountDetails();
      }
    });
    container.appendChild(btnUnlink);
  }
}

async function loadAccountProfile() {
  const res = await apiFetch('/api/v1/account/profile');
  if (!res.ok || !res.data?.data) return;

  const profile = res.data.data;
  const emailEl = document.getElementById('profile-email');
  if (emailEl) emailEl.textContent = profile.email || '—';

  const createdAtEl = document.getElementById('profile-created-at');
  if (createdAtEl) createdAtEl.textContent = formatDate(profile.created_at);

  const nameInput = document.getElementById('profile-name');
  if (nameInput) nameInput.value = profile.name || '';
}

function setupAccountProfileForm() {
  const form = document.getElementById('form-account-profile');
  if (!form) return;

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearFormErrors(form);

    const name = form.name.value.trim();

    const res = await apiFetch('/api/v1/account/profile', {
      method: 'PATCH',
      body: { name },
    });

    if (res.ok && res.data?.data) {
      showAlert('success', 'Perfil actualizado correctamente.');
      const updated = res.data.data;
      if (form.name) form.name.value = updated.name ?? '';

      const emailEl = document.getElementById('profile-email');
      if (emailEl) emailEl.textContent = updated.email || '—';

      const createdAtEl = document.getElementById('profile-created-at');
      if (createdAtEl) createdAtEl.textContent = formatDate(updated.created_at);

      if (state.currentUser) {
        state.currentUser.name = updated.name;
        setSessionUser(state.currentUser);
      } else {
        const userText = document.getElementById('header-user-text');
        if (userText) userText.textContent = updated.name;
      }

      await loadAccountDetails();
    } else if (res.status === 422) {
      setFormErrors(form, res.data?.errors);
    }
  });
}

function getSupportedTimezones() {
  try {
    if (typeof Intl !== 'undefined' && typeof Intl.supportedValuesOf === 'function') {
      const list = Intl.supportedValuesOf('timeZone');
      if (Array.isArray(list) && list.length > 0) {
        return list;
      }
    }
  } catch {
    // Manejo seguro si Intl.supportedValuesOf no está disponible
  }
  return null;
}

function updateTimezonePreview() {
  const tzEl = document.getElementById('pref-timezone');
  const previewEl = document.getElementById('pref-timezone-time');
  if (!previewEl) return;

  const tz = tzEl ? tzEl.value.trim() : '';
  if (!tz) {
    previewEl.textContent = 'Hora actual en tu zona: —';
    return;
  }

  try {
    const formatter = new Intl.DateTimeFormat('es-ES', {
      timeZone: tz,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
    });
    previewEl.textContent = `Hora actual en tu zona: ${formatter.format(new Date())}`;
  } catch {
    previewEl.textContent = 'Hora actual en tu zona: (zona horaria no válida)';
  }
}

function renderTimezoneControl(currentTimezone) {
  const container = document.getElementById('pref-timezone-control-container');
  if (!container) return;

  const supported = getSupportedTimezones();
  const tzValue = currentTimezone || 'Europe/Madrid';

  if (supported) {
    let select = container.querySelector('select#pref-timezone');
    if (!select) {
      clearNode(container);
      select = el('select', {
        className: 'form-control',
        attrs: { id: 'pref-timezone', name: 'timezone' },
      });
      container.appendChild(select);
      select.addEventListener('change', updateTimezonePreview);
    }

    const currentOptions = Array.from(select.options).map((opt) => opt.value);
    const needFullRepopulate = select.options.length <= 1;

    if (needFullRepopulate) {
      clearNode(select);
      const zones = supported.slice();
      if (tzValue && !zones.includes(tzValue)) {
        zones.unshift(tzValue);
      }
      const fragment = document.createDocumentFragment();
      for (const tz of zones) {
        fragment.appendChild(el('option', { attrs: { value: tz }, text: tz }));
      }
      select.appendChild(fragment);
    } else if (tzValue && !currentOptions.includes(tzValue)) {
      select.prepend(el('option', { attrs: { value: tzValue }, text: tzValue }));
    }

    select.value = tzValue;
  } else {
    let input = container.querySelector('input#pref-timezone');
    if (!input) {
      clearNode(container);
      input = el('input', {
        className: 'form-control',
        attrs: {
          type: 'text',
          id: 'pref-timezone',
          name: 'timezone',
          placeholder: 'Europe/Madrid',
          autocomplete: 'off',
        },
      });
      container.appendChild(input);
      input.addEventListener('input', updateTimezonePreview);
      input.addEventListener('change', updateTimezonePreview);
    }
    input.value = tzValue;
  }

  updateTimezonePreview();
}

function populatePreferencesForm(prefs) {
  const form = document.getElementById('form-account-preferences');
  if (!form || !prefs) return;

  if (prefs.locale && form.locale) {
    form.locale.value = prefs.locale;
  }

  if (prefs.theme && form.theme) {
    form.theme.value = prefs.theme;
  }

  const tz = prefs.timezone || 'Europe/Madrid';
  renderTimezoneControl(tz);
}

async function loadAccountPreferences() {
  const res = await apiFetch('/api/v1/account/preferences');
  if (!res.ok || !res.data?.data) return;

  populatePreferencesForm(res.data.data);
}

function setupAccountPreferencesForm() {
  const form = document.getElementById('form-account-preferences');
  if (!form) return;

  renderTimezoneControl('Europe/Madrid');

  const tzContainer = document.getElementById('pref-timezone-control-container');
  if (tzContainer) {
    tzContainer.addEventListener('change', (e) => {
      if (e.target && e.target.id === 'pref-timezone') {
        updateTimezonePreview();
      }
    });
    tzContainer.addEventListener('input', (e) => {
      if (e.target && e.target.id === 'pref-timezone') {
        updateTimezonePreview();
      }
    });
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearFormErrors(form);

    const locale = form.locale.value;
    const tzEl = document.getElementById('pref-timezone');
    const timezone = tzEl ? tzEl.value.trim() : '';
    const theme = form.theme.value;

    const payload = {
      locale,
      timezone,
      theme,
    };

    const res = await apiFetch('/api/v1/account/preferences', {
      method: 'PUT',
      body: payload,
    });

    if (res.ok && res.data?.data) {
      showAlert('success', 'Preferencias actualizadas correctamente.');
      populatePreferencesForm(res.data.data);
    } else if (res.status === 422) {
      setFormErrors(form, res.data?.errors);
    }
  });
}

function setupAccountPasswordForm() {
  const form = document.getElementById('form-account-password');
  if (!form) return;

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearFormErrors(form);

    const hasPassword = Boolean(state.currentUser?.has_password);
    const password = form.password.value;
    const password_confirmation = form.password_confirmation.value;

    const payload = {
      password,
      password_confirmation,
    };

    if (hasPassword) {
      payload.current_password = form.current_password.value;
    }

    const res = await apiFetch('/api/v1/account/password', {
      method: 'PUT',
      body: payload,
    });

    if (res.ok) {
      showAlert('success', hasPassword ? 'Contraseña actualizada correctamente.' : 'Contraseña establecida correctamente.');
      form.reset();
      loadAccountDetails();
    } else if (res.status === 422) {
      setFormErrors(form, res.data?.errors);
    }
  });
}

function setupAccountSessionsEvents() {
  const btnRevokeOthers = document.getElementById('btn-revoke-other-sessions');
  if (btnRevokeOthers) {
    btnRevokeOthers.addEventListener('click', async () => {
      if (!confirm('¿Cerrar todas las demás sesiones activas? Se mantendrá abierta únicamente esta sesión actual.')) {
        return;
      }
      const res = await apiFetch('/api/v1/account/sessions/revoke-others', { method: 'POST' });
      if (res.ok) {
        showAlert('success', 'Todas las demás sesiones han sido revocadas correctamente.');
      }
    });
  }
}

async function handleLogout() {
  const res = await apiFetch('/api/v1/auth/logout', { method: 'POST' });
  if (res.ok) {
    showAlert('info', 'Sesión cerrada correctamente.');
    setSessionUser(null);
    navigateTo('auth');
  }
}

// -----------------------------------------------------------------------------
// Pantalla 3: Mis aplicaciones (Fase 3)
// -----------------------------------------------------------------------------

async function loadMyApplications() {
  const grid = document.getElementById('my-apps-grid');
  const empty = document.getElementById('my-apps-empty');
  if (!grid || !empty) return;

  clearNode(grid);
  empty.classList.add('hidden');
  grid.appendChild(el('p', { className: 'text-muted', text: 'Cargando catálogo de aplicaciones...' }));

  const res = await apiFetch('/api/v1/applications');
  clearNode(grid);

  if (res.status === 404) {
    empty.textContent = 'La API de aplicaciones aún no está disponible (404 Not Found). Se está implementando en paralelo.';
    empty.classList.remove('hidden');
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    empty.textContent = 'No se pudo cargar el listado de aplicaciones.';
    empty.classList.remove('hidden');
    return;
  }

  const apps = res.data.data;
  if (apps.length === 0) {
    empty.textContent = 'No tienes aplicaciones asignadas ni disponibles en este momento.';
    empty.classList.remove('hidden');
    return;
  }

  apps.forEach((app) => {
    const card = el('div', { className: 'app-card' });

    // Cabecera de la tarjeta
    const header = el('div', {
      className: 'app-card-header',
      children: [
        el('div', {
          children: [
            el('h3', { className: 'app-card-title', text: app.name }),
            el('span', { className: 'app-card-key', text: `key: ${app.key}` }),
          ],
        }),
        app.is_mandatory ? createBadge('warning', 'Obligatoria') : null,
      ].filter(Boolean),
    });

    // Descripción
    const desc = el('p', {
      className: 'app-card-desc',
      text: app.description || 'Sin descripción disponible.',
    });

    // Metadatos
    const metaList = el('div', {
      className: 'app-card-meta',
      children: [
        el('div', { text: `Versión: ${app.version || '—'}` }),
        el('div', {
          children: [
            el('span', { text: 'Estado: ' }),
            createBadge(app.activated ? 'active' : 'disabled', app.activated ? 'Activada' : 'No activada'),
          ],
        }),
        app.activated_at ? el('div', { text: `Activada el: ${formatDate(app.activated_at)}` }) : null,
        app.frontend_url ? el('div', { text: `Frontend: ${app.frontend_url}` }) : null,
      ].filter(Boolean),
    });

    // Botones de activación
    const actions = el('div', { className: 'app-card-actions' });
    if (app.is_mandatory) {
      actions.appendChild(el('span', { className: 'text-xs text-muted', text: 'Activación automática obligatoria' }));
    } else if (app.activated) {
      const btnDeactivate = el('button', {
        className: 'btn btn-sm btn-outline',
        text: 'Desactivar',
        attrs: { type: 'button' },
      });
      btnDeactivate.addEventListener('click', async () => {
        const r = await apiFetch(`/api/v1/applications/${encodeURIComponent(app.key)}/activation`, { method: 'DELETE' });
        if (r.ok) {
          showAlert('info', `Aplicación ${app.name} desactivada.`);
          loadMyApplications();
        }
      });
      actions.appendChild(btnDeactivate);
    } else {
      const btnActivate = el('button', {
        className: 'btn btn-sm btn-primary',
        text: 'Activar',
        attrs: { type: 'button' },
      });
      btnActivate.addEventListener('click', async () => {
        const r = await apiFetch(`/api/v1/applications/${encodeURIComponent(app.key)}/activation`, { method: 'POST' });
        if (r.ok) {
          showAlert('success', `Aplicación ${app.name} activada.`);
          loadMyApplications();
        }
      });
      actions.appendChild(btnActivate);
    }

    card.appendChild(header);
    card.appendChild(desc);
    card.appendChild(metaList);
    card.appendChild(actions);
    grid.appendChild(card);
  });
}

// -----------------------------------------------------------------------------
// Pantalla 4: Admin · Usuarios
// -----------------------------------------------------------------------------

async function loadUsers(page = 1) {
  state.pagination.users.page = page;
  const tbody = document.getElementById('tbody-users');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '6' }, text: 'Cargando usuarios...' })],
    })
  );

  const status = document.getElementById('filter-user-status')?.value || '';
  const role = document.getElementById('filter-user-role')?.value || '';
  const search = document.getElementById('filter-user-search')?.value.trim() || '';

  const params = new URLSearchParams({ page: String(page), per_page: '25' });
  if (status) params.append('status', status);
  if (role) params.append('role', role);
  if (search) params.append('search', search);

  const res = await apiFetch(`/api/v1/admin/users?${params.toString()}`);
  clearNode(tbody);

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '6' }, text: 'Error al cargar usuarios o permiso insuficiente.' })],
      })
    );
    return;
  }

  const users = res.data.data;
  const meta = res.data.meta || { current_page: 1, last_page: 1, total: users.length };
  state.pagination.users.lastPage = meta.last_page;

  // Actualizar paginador
  const pageInfo = document.getElementById('users-page-info');
  const prevBtn = document.getElementById('users-prev-btn');
  const nextBtn = document.getElementById('users-next-btn');

  if (pageInfo) pageInfo.textContent = `Página ${meta.current_page} de ${meta.last_page} (Total: ${meta.total} usuarios)`;
  if (prevBtn) prevBtn.disabled = meta.current_page <= 1;
  if (nextBtn) nextBtn.disabled = meta.current_page >= meta.last_page;

  if (users.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '6' }, text: 'No se encontraron usuarios con los filtros aplicados.' })],
      })
    );
    return;
  }

  users.forEach((user) => {
    const isDeleted = user.status === 'deleted' || !!user.deleted_at;

    const tr = el('tr');

    // Nombre y correo
    const tdUser = el('td', {
      children: [
        el('div', { text: user.name, attrs: { style: 'font-weight: 600;' } }),
        el('div', { className: 'text-xs text-muted font-mono', text: user.email }),
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${user.id}` }),
      ],
    });

    // Rol
    const tdRole = el('td', { children: [createBadge(user.role, user.role)] });

    // Estado
    const tdStatus = el('td', { children: [createBadge(user.status, user.status)] });

    // Último acceso
    const tdLogin = el('td', { text: formatDate(user.last_login_at) });

    // Creado
    const tdCreated = el('td', { text: formatDate(user.created_at) });

    // Acciones
    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    if (!isDeleted) {
      // Habilitar / Deshabilitar
      if (user.status === 'active') {
        const btnDisable = el('button', {
          className: 'btn btn-xs btn-outline',
          text: 'Deshabilitar',
          attrs: { type: 'button' },
        });
        btnDisable.addEventListener('click', async () => {
          if (!confirm(`¿Deshabilitar la cuenta de ${user.name}? Se cerrarán sus sesiones.`)) return;
          const r = await apiFetch(`/api/v1/admin/users/${user.id}/status`, {
            method: 'PATCH',
            body: { status: 'disabled' },
          });
          if (r.ok) {
            showAlert('success', `Usuario ${user.name} deshabilitado.`);
            loadUsers(state.pagination.users.page);
          }
        });
        actionsWrapper.appendChild(btnDisable);

        // Restablecer contraseña (solo cuentas activas)
        const btnResetPwd = el('button', {
          className: 'btn btn-xs btn-outline',
          text: 'Restablecer contraseña',
          attrs: { type: 'button' },
        });
        btnResetPwd.addEventListener('click', async () => {
          if (!confirm(`¿Generar un token de restablecimiento de contraseña para ${user.name}? Se invalidará cualquier token emitido previamente.`)) {
            return;
          }
          const r = await apiFetch(`/api/v1/admin/users/${user.id}/password-reset`, { method: 'POST' });
          if (r.ok && r.data?.token) {
            openPasswordResetTokenModal(user, r.data.token, r.data.expires_at);
          }
        });
        actionsWrapper.appendChild(btnResetPwd);
      } else {
        const btnEnable = el('button', {
          className: 'btn btn-xs btn-outline',
          text: 'Habilitar',
          attrs: { type: 'button' },
        });
        btnEnable.addEventListener('click', async () => {
          const r = await apiFetch(`/api/v1/admin/users/${user.id}/status`, {
            method: 'PATCH',
            body: { status: 'active' },
          });
          if (r.ok) {
            showAlert('success', `Usuario ${user.name} habilitado.`);
            loadUsers(state.pagination.users.page);
          }
        });
        actionsWrapper.appendChild(btnEnable);
      }

      // Rol admin / user
      if (user.role === 'user') {
        const btnAdmin = el('button', {
          className: 'btn btn-xs btn-outline',
          text: 'Hacer admin',
          attrs: { type: 'button' },
        });
        btnAdmin.addEventListener('click', async () => {
          const r = await apiFetch(`/api/v1/admin/users/${user.id}/role`, {
            method: 'PATCH',
            body: { role: 'admin' },
          });
          if (r.ok) {
            showAlert('success', `Usuario ${user.name} promovido a administrador.`);
            loadUsers(state.pagination.users.page);
          }
        });
        actionsWrapper.appendChild(btnAdmin);
      } else {
        const btnDemote = el('button', {
          className: 'btn btn-xs btn-outline',
          text: 'Quitar admin',
          attrs: { type: 'button' },
        });
        btnDemote.addEventListener('click', async () => {
          if (!confirm(`¿Quitar el rol de administrador a ${user.name}?`)) return;
          const r = await apiFetch(`/api/v1/admin/users/${user.id}/role`, {
            method: 'PATCH',
            body: { role: 'user' },
          });
          if (r.ok) {
            showAlert('info', `Rol de ${user.name} cambiado a usuario normal.`);
            loadUsers(state.pagination.users.page);
          }
        });
        actionsWrapper.appendChild(btnDemote);
      }

      // Eliminar (soft delete)
      const btnDelete = el('button', {
        className: 'btn btn-xs btn-danger-outline',
        text: 'Eliminar',
        attrs: { type: 'button' },
      });
      btnDelete.addEventListener('click', async () => {
        if (!confirm(`¿Eliminar al usuario ${user.name}? Se cerrarán todas sus sesiones.`)) return;
        const r = await apiFetch(`/api/v1/admin/users/${user.id}`, { method: 'DELETE' });
        if (r.ok) {
          showAlert('info', `Usuario ${user.name} marcado como eliminado.`);
          loadUsers(state.pagination.users.page);
        }
      });
      actionsWrapper.appendChild(btnDelete);
    } else {
      // Restaurar
      const btnRestore = el('button', {
        className: 'btn btn-xs btn-success',
        text: 'Restaurar',
        attrs: { type: 'button' },
      });
      btnRestore.addEventListener('click', async () => {
        const r = await apiFetch(`/api/v1/admin/users/${user.id}/restore`, { method: 'POST' });
        if (r.ok) {
          showAlert('success', `Usuario ${user.name} restaurado en estado deshabilitado.`);
          loadUsers(state.pagination.users.page);
        }
      });
      actionsWrapper.appendChild(btnRestore);
    }

    // Ver aplicaciones del usuario
    const btnApps = el('button', {
      className: 'btn btn-xs btn-secondary',
      text: 'Aplicaciones',
      attrs: { type: 'button' },
    });
    btnApps.addEventListener('click', () => {
      openUserApplicationsModal(user);
    });
    actionsWrapper.appendChild(btnApps);

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdUser);
    tr.appendChild(tdRole);
    tr.appendChild(tdStatus);
    tr.appendChild(tdLogin);
    tr.appendChild(tdCreated);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

async function openUserApplicationsModal(user) {
  const modal = document.getElementById('modal-user-apps');
  const title = document.getElementById('modal-user-apps-title');
  const content = document.getElementById('modal-user-apps-content');
  if (!modal || !content) return;

  if (title) title.textContent = `Aplicaciones de: ${user.name} (${user.email})`;
  clearNode(content);
  content.appendChild(el('p', { className: 'text-muted', text: 'Consultando aplicaciones del usuario...' }));
  modal.classList.remove('hidden');

  const res = await apiFetch(`/api/v1/admin/users/${user.id}/applications`);
  clearNode(content);

  if (res.status === 404) {
    content.appendChild(
      el('p', {
        className: 'text-warning',
        text: 'El endpoint de aplicaciones para usuarios aún no está disponible (404 Not Found · Fase 3 en desarrollo).',
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    content.appendChild(el('p', { className: 'text-danger', text: 'No se pudieron consultar las aplicaciones del usuario.' }));
    return;
  }

  const items = res.data.data;
  if (items.length === 0) {
    content.appendChild(el('p', { text: 'No hay aplicaciones en el catálogo.' }));
    return;
  }

  const table = el('table', { className: 'table' });
  const thead = el('thead', {
    children: [
      el('tr', {
        children: [
          el('th', { text: 'Aplicación' }),
          el('th', { text: 'Disponible' }),
          el('th', { text: 'Activada' }),
          el('th', { text: 'Concedido el' }),
          el('th', { text: 'Activado el' }),
        ],
      }),
    ],
  });
  const tbody = el('tbody');

  items.forEach((item) => {
    const app = item.application || {};
    const tr = el('tr', {
      children: [
        el('td', {
          children: [
            el('strong', { text: app.name || '—' }),
            el('div', { className: 'text-xs text-muted font-mono', text: `key: ${app.key || '—'}` }),
          ],
        }),
        el('td', { children: [createBadge(item.available ? 'active' : 'disabled', item.available ? 'Sí' : 'No')] }),
        el('td', { children: [createBadge(item.activated ? 'active' : 'disabled', item.activated ? 'Sí' : 'No')] }),
        el('td', { text: formatDate(item.granted_at) }),
        el('td', { text: formatDate(item.activated_at) }),
      ],
    });
    tbody.appendChild(tr);
  });

  table.appendChild(thead);
  table.appendChild(tbody);
  content.appendChild(table);
}

function openPasswordResetTokenModal(user, token, expiresAt) {
  const modal = document.getElementById('modal-password-reset-token');
  const userEl = document.getElementById('modal-pwd-reset-user-name');
  const tokenInput = document.getElementById('display-pwd-reset-token');
  const expiresEl = document.getElementById('display-pwd-reset-expires');

  if (!modal || !tokenInput) return;

  if (userEl) userEl.textContent = `Usuario: ${user.name} (${user.email})`;
  tokenInput.value = token;
  if (expiresEl) expiresEl.textContent = `Caduca el: ${formatDate(expiresAt)}`;

  modal.classList.remove('hidden');
}

function setupPasswordResetTokenModalEvents() {
  const btnCopy = document.getElementById('btn-copy-pwd-reset-token');
  if (btnCopy) {
    btnCopy.addEventListener('click', async () => {
      const tokenInput = document.getElementById('display-pwd-reset-token');
      if (tokenInput && tokenInput.value) {
        try {
          await navigator.clipboard.writeText(tokenInput.value);
          btnCopy.textContent = '¡Token copiado!';
          setTimeout(() => {
            btnCopy.textContent = 'Copiar token';
          }, 3000);
        } catch {
          tokenInput.select();
          showAlert('info', 'Selecciona el token y presiona Ctrl+C para copiar.');
        }
      }
    });
  }
}

// -----------------------------------------------------------------------------
// Pantalla 5: Admin · Invitaciones
// -----------------------------------------------------------------------------

function setupInvitationForms() {
  const form = document.getElementById('form-create-invitation');
  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(form);

      const email = document.getElementById('inv-email')?.value.trim();
      const daysVal = document.getElementById('inv-days')?.value;
      const expires_in_days = daysVal ? parseInt(daysVal, 10) : 7;

      const res = await apiFetch('/api/v1/admin/invitations', {
        method: 'POST',
        body: { email, expires_in_days },
      });

      if (res.ok && res.data?.token) {
        form.reset();
        document.getElementById('inv-days').value = '7';

        // Mostrar alerta destacada con token único
        const alertBox = document.getElementById('invitation-token-alert');
        const tokenInput = document.getElementById('display-inv-token');
        if (alertBox && tokenInput) {
          tokenInput.value = res.data.token;
          alertBox.classList.remove('hidden');
        }

        showAlert('success', `Invitación creada para ${email}. Copia el token antes de continuar.`);
        loadInvitations(1);
      } else if (res.status === 422) {
        setFormErrors(form, res.data?.errors);
      }
    });
  }

  const btnCopy = document.getElementById('btn-copy-token');
  if (btnCopy) {
    btnCopy.addEventListener('click', async () => {
      const tokenInput = document.getElementById('display-inv-token');
      if (tokenInput && tokenInput.value) {
        try {
          await navigator.clipboard.writeText(tokenInput.value);
          btnCopy.textContent = '¡Token copiado!';
          setTimeout(() => {
            btnCopy.textContent = 'Copiar token';
          }, 3000);
        } catch {
          tokenInput.select();
          showAlert('info', 'Selecciona el token y presiona Ctrl+C para copiar.');
        }
      }
    });
  }

  const btnDismiss = document.getElementById('btn-dismiss-token');
  if (btnDismiss) {
    btnDismiss.addEventListener('click', () => {
      const alertBox = document.getElementById('invitation-token-alert');
      if (alertBox) alertBox.classList.add('hidden');
    });
  }
}

async function loadInvitations(page = 1) {
  state.pagination.invitations.page = page;
  const tbody = document.getElementById('tbody-invitations');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '7' }, text: 'Cargando invitaciones...' })],
    })
  );

  const stateVal = document.getElementById('filter-inv-state')?.value || '';
  const search = document.getElementById('filter-inv-search')?.value.trim() || '';

  const params = new URLSearchParams({ page: String(page), per_page: '25' });
  if (stateVal) params.append('state', stateVal);
  if (search) params.append('search', search);

  const res = await apiFetch(`/api/v1/admin/invitations?${params.toString()}`);
  clearNode(tbody);

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '7' }, text: 'Error al consultar invitaciones o permiso insuficiente.' })],
      })
    );
    return;
  }

  const invitations = res.data.data;
  const meta = res.data.meta || { current_page: 1, last_page: 1, total: invitations.length };
  state.pagination.invitations.lastPage = meta.last_page;

  const pageInfo = document.getElementById('invitations-page-info');
  const prevBtn = document.getElementById('invitations-prev-btn');
  const nextBtn = document.getElementById('invitations-next-btn');

  if (pageInfo) pageInfo.textContent = `Página ${meta.current_page} de ${meta.last_page} (Total: ${meta.total} invitaciones)`;
  if (prevBtn) prevBtn.disabled = meta.current_page <= 1;
  if (nextBtn) nextBtn.disabled = meta.current_page >= meta.last_page;

  if (invitations.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '7' }, text: 'No hay invitaciones registradas con estos filtros.' })],
      })
    );
    return;
  }

  invitations.forEach((inv) => {
    const tr = el('tr');

    const tdEmail = el('td', {
      children: [
        el('strong', { text: inv.email }),
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${inv.id}` }),
      ],
    });

    const tdState = el('td', { children: [createBadge(inv.state, inv.state)] });
    const tdExp = el('td', { text: formatDate(inv.expires_at) });
    const tdAccepted = el('td', { text: formatDate(inv.accepted_at) });
    const tdRevoked = el('td', { text: formatDate(inv.revoked_at) });
    const tdCreated = el('td', { text: formatDate(inv.created_at) });

    const tdAction = el('td', { className: 'text-right' });
    if (inv.state === 'pending') {
      const btnRevoke = el('button', {
        className: 'btn btn-xs btn-danger-outline',
        text: 'Revocar',
        attrs: { type: 'button' },
      });
      btnRevoke.addEventListener('click', async () => {
        if (!confirm(`¿Revocar la invitación para ${inv.email}? Ya no podrá usarse.`)) return;
        const r = await apiFetch(`/api/v1/admin/invitations/${inv.id}`, { method: 'DELETE' });
        if (r.ok) {
          showAlert('info', `Invitación para ${inv.email} revocada.`);
          loadInvitations(state.pagination.invitations.page);
        }
      });
      tdAction.appendChild(btnRevoke);
    } else {
      tdAction.appendChild(el('span', { className: 'text-xs text-muted', text: '—' }));
    }

    tr.appendChild(tdEmail);
    tr.appendChild(tdState);
    tr.appendChild(tdExp);
    tr.appendChild(tdAccepted);
    tr.appendChild(tdRevoked);
    tr.appendChild(tdCreated);
    tr.appendChild(tdAction);
    tbody.appendChild(tr);
  });
}

// -----------------------------------------------------------------------------
// Pantalla 6: Admin · Aplicaciones (Fase 3)
// -----------------------------------------------------------------------------

function setupAdminAppForms() {
  const form = document.getElementById('form-admin-app');
  const btnCancel = document.getElementById('btn-cancel-edit-app');

  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(form);

      const appId = document.getElementById('app-form-id')?.value;
      const isEditing = Boolean(appId);

      const name = document.getElementById('app-form-name')?.value.trim();
      const version = document.getElementById('app-form-version')?.value.trim() || null;
      const status = document.getElementById('app-form-status')?.value;
      const availability = document.getElementById('app-form-availability')?.value;
      const is_mandatory = document.getElementById('app-form-mandatory')?.checked || false;
      const icon_url = document.getElementById('app-form-icon-url')?.value.trim() || null;
      const frontend_url = document.getElementById('app-form-frontend-url')?.value.trim() || null;
      const description = document.getElementById('app-form-desc')?.value.trim() || null;
      const configStr = document.getElementById('app-form-config')?.value.trim() || '{}';

      // Validar JSON en public_config
      let public_config;
      try {
        public_config = JSON.parse(configStr);
        if (typeof public_config !== 'object' || Array.isArray(public_config) || public_config === null) {
          throw new Error('Debe ser un objeto JSON {...}');
        }
      } catch (jsonErr) {
        setFormErrors(form, { public_config: [`JSON no válido: ${jsonErr.message}`] });
        return;
      }

      let payload;
      let endpoint;
      let method;

      if (isEditing) {
        // En PATCH nunca enviamos "key" según contrato
        endpoint = `/api/v1/admin/applications/${appId}`;
        method = 'PATCH';
        payload = {
          name,
          version,
          status,
          availability,
          is_mandatory,
          icon_url,
          frontend_url,
          description,
          public_config,
        };
      } else {
        const key = document.getElementById('app-form-key')?.value.trim();
        endpoint = '/api/v1/admin/applications';
        method = 'POST';
        payload = {
          key,
          name,
          version,
          status,
          availability,
          is_mandatory,
          icon_url,
          frontend_url,
          description,
          public_config,
        };
      }

      const res = await apiFetch(endpoint, {
        method,
        body: payload,
      });

      if (res.ok) {
        showAlert('success', `Aplicación ${name} guardada correctamente.`);
        resetAdminAppForm();
        loadAdminApplications(state.pagination.adminApps.page);
      } else if (res.status === 422) {
        setFormErrors(form, res.data?.errors);
      }
    });
  }

  if (btnCancel) {
    btnCancel.addEventListener('click', () => {
      resetAdminAppForm();
    });
  }
}

function resetAdminAppForm() {
  const form = document.getElementById('form-admin-app');
  if (form) {
    form.reset();
    clearFormErrors(form);
  }
  document.getElementById('app-form-id').value = '';
  const keyInput = document.getElementById('app-form-key');
  if (keyInput) keyInput.disabled = false;
  document.getElementById('title-admin-app-form').textContent = 'Nueva aplicación en catálogo';
  document.getElementById('btn-cancel-edit-app').classList.add('hidden');
  document.getElementById('app-form-config').value = '{}';
}

function editAdminApp(app) {
  document.getElementById('app-form-id').value = app.id;
  const keyInput = document.getElementById('app-form-key');
  if (keyInput) {
    keyInput.value = app.key;
    keyInput.disabled = true; // El contrato prohíbe enviar key en PATCH
  }
  document.getElementById('app-form-name').value = app.name || '';
  document.getElementById('app-form-version').value = app.version || '';
  document.getElementById('app-form-status').value = app.status || 'development';
  document.getElementById('app-form-availability').value = app.availability || 'restricted';
  document.getElementById('app-form-mandatory').checked = Boolean(app.is_mandatory);
  document.getElementById('app-form-icon-url').value = app.icon_url || '';
  document.getElementById('app-form-frontend-url').value = app.frontend_url || '';
  document.getElementById('app-form-desc').value = app.description || '';
  document.getElementById('app-form-config').value = JSON.stringify(app.public_config || {}, null, 2);

  document.getElementById('title-admin-app-form').textContent = `Editar aplicación: ${app.name}`;
  document.getElementById('btn-cancel-edit-app').classList.remove('hidden');

  // Desplazar hacia el formulario
  document.getElementById('card-admin-app-form')?.scrollIntoView({ behavior: 'smooth' });
}

async function loadAdminApplications(page = 1) {
  state.pagination.adminApps.page = page;
  const tbody = document.getElementById('tbody-admin-apps');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '7' }, text: 'Cargando catálogo de aplicaciones...' })],
    })
  );

  const status = document.getElementById('filter-app-status')?.value || '';
  const availability = document.getElementById('filter-app-avail')?.value || '';
  const search = document.getElementById('filter-app-search')?.value.trim() || '';

  const params = new URLSearchParams({ page: String(page), per_page: '25' });
  if (status) params.append('status', status);
  if (availability) params.append('availability', availability);
  if (search) params.append('search', search);

  const res = await apiFetch(`/api/v1/admin/applications?${params.toString()}`);
  clearNode(tbody);

  if (res.status === 404) {
    tbody.appendChild(
      el('tr', {
        children: [
          el('td', {
            attrs: { colspan: '7' },
            text: 'Endpoint de administración de aplicaciones aún no disponible (404 Not Found · Fase 3 en desarrollo).',
          }),
        ],
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '7' }, text: 'Error al consultar aplicaciones o permiso insuficiente.' })],
      })
    );
    return;
  }

  const apps = res.data.data;
  const meta = res.data.meta || { current_page: 1, last_page: 1, total: apps.length };
  state.pagination.adminApps.lastPage = meta.last_page;

  const pageInfo = document.getElementById('admin-apps-page-info');
  const prevBtn = document.getElementById('admin-apps-prev-btn');
  const nextBtn = document.getElementById('admin-apps-next-btn');

  if (pageInfo) pageInfo.textContent = `Página ${meta.current_page} de ${meta.last_page} (Total: ${meta.total} aplicaciones)`;
  if (prevBtn) prevBtn.disabled = meta.current_page <= 1;
  if (nextBtn) nextBtn.disabled = meta.current_page >= meta.last_page;

  if (apps.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '7' }, text: 'No se encontraron aplicaciones en catálogo.' })],
      })
    );
    return;
  }

  apps.forEach((app) => {
    const tr = el('tr');

    const tdKeyName = el('td', {
      children: [
        el('strong', { text: app.name }),
        el('div', { className: 'text-xs text-muted font-mono', text: `key: ${app.key}` }),
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${app.id}` }),
      ],
    });

    const tdVersion = el('td', { text: app.version || '—' });
    const tdAvail = el('td', { children: [createBadge(app.availability, app.availability)] });
    const tdMandatory = el('td', { children: [createBadge(app.is_mandatory ? 'warning' : 'outline', app.is_mandatory ? 'Sí' : 'No')] });

    // Contadores de usuarios
    const tdUsersCount = el('td', {
      children: [
        el('div', { text: `${app.users_granted_count ?? 0} concedidos` }),
        el('div', { className: 'text-xs text-muted', text: `${app.users_activated_count ?? 0} activados` }),
      ],
    });

    // Selector de cambio rápido de estado
    const tdQuickStatus = el('td');
    const selectStatus = el('select', {
      className: 'form-control form-control-sm',
      attrs: { 'aria-label': `Estado de ${app.name}` },
    });
    ['development', 'active', 'disabled'].forEach((st) => {
      const opt = el('option', { text: st, attrs: { value: st } });
      if (app.status === st) opt.selected = true;
      selectStatus.appendChild(opt);
    });
    selectStatus.addEventListener('change', async () => {
      const newStatus = selectStatus.value;
      if (newStatus === 'disabled' && !confirm(`¿Deshabilitar ${app.name}? Dejará de estar disponible para todos sus usuarios.`)) {
        selectStatus.value = app.status;
        return;
      }
      const r = await apiFetch(`/api/v1/admin/applications/${app.id}`, {
        method: 'PATCH',
        body: { status: newStatus },
      });
      if (r.ok) {
        showAlert('success', `Estado de ${app.name} actualizado a ${newStatus}.`);
        loadAdminApplications(state.pagination.adminApps.page);
      } else {
        // Revertir selección
        selectStatus.value = app.status;
      }
    });
    tdQuickStatus.appendChild(selectStatus);

    // Acciones: Editar y Usuarios con acceso
    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    const btnEdit = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Editar',
      attrs: { type: 'button' },
    });
    btnEdit.addEventListener('click', () => editAdminApp(app));
    actionsWrapper.appendChild(btnEdit);

    const btnUsersAccess = el('button', {
      className: 'btn btn-xs btn-secondary',
      text: 'Gestionar acceso',
      attrs: { type: 'button' },
    });
    btnUsersAccess.addEventListener('click', () => openAppUsersModal(app));
    actionsWrapper.appendChild(btnUsersAccess);

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdKeyName);
    tr.appendChild(tdVersion);
    tr.appendChild(tdAvail);
    tr.appendChild(tdMandatory);
    tr.appendChild(tdUsersCount);
    tr.appendChild(tdQuickStatus);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

// -----------------------------------------------------------------------------
// Modal: Usuarios con acceso a una aplicación
// -----------------------------------------------------------------------------

function setupAppUsersAccessEvents() {
  const btnSearch = document.getElementById('btn-search-users-for-grant');
  const searchInput = document.getElementById('grant-user-search');
  const userSelect = document.getElementById('grant-user-select');

  const executeSearch = async () => {
    const query = searchInput?.value.trim() || '';
    if (!query) {
      showAlert('info', 'Escribe parte del nombre o correo para buscar usuarios.');
      return;
    }
    clearNode(userSelect);
    userSelect.appendChild(el('option', { text: 'Buscando usuarios...', attrs: { value: '' } }));

    const res = await apiFetch(`/api/v1/admin/users?search=${encodeURIComponent(query)}&per_page=15`);
    clearNode(userSelect);

    if (!res.ok || !Array.isArray(res.data?.data) || res.data.data.length === 0) {
      userSelect.appendChild(el('option', { text: 'No se encontraron usuarios coincidentes', attrs: { value: '' } }));
      return;
    }

    userSelect.appendChild(el('option', { text: `-- Selecciona un usuario (${res.data.data.length} encontrados) --`, attrs: { value: '' } }));
    res.data.data.forEach((u) => {
      userSelect.appendChild(
        el('option', {
          text: `${u.name} <${u.email}> (${u.status})`,
          attrs: { value: u.id },
        })
      );
    });
  };

  if (btnSearch) btnSearch.addEventListener('click', executeSearch);
  if (searchInput) {
    searchInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        executeSearch();
      }
    });
  }

  const formGrant = document.getElementById('form-grant-user-access');
  if (formGrant) {
    formGrant.addEventListener('submit', async (e) => {
      e.preventDefault();
      const appId = document.getElementById('grant-app-id')?.value;
      const userId = userSelect?.value;

      if (!appId || !userId) {
        showAlert('warning', 'Selecciona un usuario válido antes de conceder acceso.');
        return;
      }

      const res = await apiFetch(`/api/v1/admin/applications/${appId}/users/${userId}`, {
        method: 'PUT',
      });

      if (res.ok) {
        showAlert('success', 'Acceso concedido al usuario.');
        loadAppUsers(appId, 1);
        loadAdminApplications(state.pagination.adminApps.page);
      }
    });
  }
}

async function openAppUsersModal(app) {
  const modal = document.getElementById('modal-app-users');
  const title = document.getElementById('modal-app-users-title');
  const grantAppId = document.getElementById('grant-app-id');
  if (!modal) return;

  if (title) title.textContent = `Usuarios con acceso a: ${app.name} (${app.key})`;
  if (grantAppId) grantAppId.value = app.id;

  modal.classList.remove('hidden');
  loadAppUsers(app.id, 1);
}

async function loadAppUsers(appId, page = 1) {
  state.pagination.appUsers.appId = appId;
  state.pagination.appUsers.page = page;

  const tbody = document.getElementById('tbody-app-users');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '5' }, text: 'Cargando usuarios con acceso...' })],
    })
  );

  const res = await apiFetch(`/api/v1/admin/applications/${appId}/users?page=${page}&per_page=15`);
  clearNode(tbody);

  if (res.status === 404) {
    tbody.appendChild(
      el('tr', {
        children: [
          el('td', {
            attrs: { colspan: '5' },
            text: 'Endpoint de usuarios por aplicación aún no disponible (404 Not Found · Fase 3).',
          }),
        ],
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '5' }, text: 'No se pudo cargar la lista de usuarios con acceso.' })],
      })
    );
    return;
  }

  const items = res.data.data;
  const meta = res.data.meta || { current_page: 1, last_page: 1, total: items.length };
  state.pagination.appUsers.lastPage = meta.last_page;

  const pageInfo = document.getElementById('app-users-page-info');
  const prevBtn = document.getElementById('app-users-prev-btn');
  const nextBtn = document.getElementById('app-users-next-btn');

  if (pageInfo) pageInfo.textContent = `Página ${meta.current_page} de ${meta.last_page} (Total: ${meta.total})`;
  if (prevBtn) prevBtn.disabled = meta.current_page <= 1;
  if (nextBtn) nextBtn.disabled = meta.current_page >= meta.last_page;

  if (items.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '5' }, text: 'Ningún usuario tiene fila de concesión explícita para esta aplicación.' })],
      })
    );
    return;
  }

  items.forEach((item) => {
    const user = item.user || {};
    const tr = el('tr');

    const tdUser = el('td', {
      children: [
        el('strong', { text: user.name || '—' }),
        el('div', { className: 'text-xs text-muted font-mono', text: user.email || '—' }),
      ],
    });

    const tdStatus = el('td', { children: [createBadge(user.status || 'unknown', user.status || '—')] });
    const tdGranted = el('td', { text: formatDate(item.granted_at) });
    const tdActivated = el('td', { text: formatDate(item.activated_at) });

    const tdAction = el('td', { className: 'text-right' });
    const btnRevoke = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Retirar acceso',
      attrs: { type: 'button' },
    });
    btnRevoke.addEventListener('click', async () => {
      if (!confirm(`¿Retirar el acceso a ${user.name}? Se anulará su concesión.`)) return;
      const r = await apiFetch(`/api/v1/admin/applications/${appId}/users/${user.id}`, { method: 'DELETE' });
      if (r.ok) {
        showAlert('info', `Acceso retirado a ${user.name}.`);
        loadAppUsers(appId, state.pagination.appUsers.page);
        loadAdminApplications(state.pagination.adminApps.page);
      }
    });
    tdAction.appendChild(btnRevoke);

    tr.appendChild(tdUser);
    tr.appendChild(tdStatus);
    tr.appendChild(tdGranted);
    tr.appendChild(tdActivated);
    tr.appendChild(tdAction);
    tbody.appendChild(tr);
  });
}

// -----------------------------------------------------------------------------
// Pantalla 7: Admin · Auditoría
// -----------------------------------------------------------------------------

async function loadAuditEntries(page = 1) {
  state.pagination.audit.page = page;
  const tbody = document.getElementById('tbody-audit');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '7' }, text: 'Cargando registros de auditoría...' })],
    })
  );

  const action = document.getElementById('filter-audit-action')?.value.trim() || '';
  const actorType = document.getElementById('filter-audit-actor-type')?.value || '';
  const result = document.getElementById('filter-audit-result')?.value || '';
  const fromLocal = document.getElementById('filter-audit-from')?.value || '';
  const toLocal = document.getElementById('filter-audit-to')?.value || '';

  const params = new URLSearchParams({ page: String(page), per_page: '25' });
  if (action) params.append('action', action);
  if (actorType) params.append('actor_type', actorType);
  if (result) params.append('result', result);

  // Convertir fecha datetime-local a formato estricto ISO con zona horaria
  if (fromLocal) {
    const dFrom = new Date(fromLocal);
    if (!isNaN(dFrom.getTime())) params.append('from', dFrom.toISOString());
  }
  if (toLocal) {
    const dTo = new Date(toLocal);
    if (!isNaN(dTo.getTime())) params.append('to', dTo.toISOString());
  }

  const res = await apiFetch(`/api/v1/admin/audit?${params.toString()}`);
  clearNode(tbody);

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '7' }, text: 'Error al consultar registros de auditoría.' })],
      })
    );
    return;
  }

  const entries = res.data.data;
  const meta = res.data.meta || { current_page: 1, last_page: 1, total: entries.length };
  state.pagination.audit.lastPage = meta.last_page;

  const pageInfo = document.getElementById('audit-page-info');
  const prevBtn = document.getElementById('audit-prev-btn');
  const nextBtn = document.getElementById('audit-next-btn');

  if (pageInfo) pageInfo.textContent = `Página ${meta.current_page} de ${meta.last_page} (Total: ${meta.total} eventos)`;
  if (prevBtn) prevBtn.disabled = meta.current_page <= 1;
  if (nextBtn) nextBtn.disabled = meta.current_page >= meta.last_page;

  if (entries.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '7' }, text: 'No se encontraron eventos de auditoría con los filtros seleccionados.' })],
      })
    );
    return;
  }

  entries.forEach((entry) => {
    const tr = el('tr');

    const tdDate = el('td', { text: formatDate(entry.created_at) });
    const tdAction = el('td', {
      children: [el('span', { className: 'font-mono text-xs', text: entry.action })],
    });
    const tdResult = el('td', {
      children: [createBadge(entry.result === 'success' ? 'active' : 'deleted', entry.result)],
    });

    const actorText = entry.actor ? `${entry.actor.name} <${entry.actor.email}>` : entry.actor_type;
    const tdActor = el('td', { text: actorText });

    const tdTarget = el('td', {
      children: [
        el('div', { text: entry.target_type || '—' }),
        entry.target_id ? el('div', { className: 'text-xs text-muted font-mono', text: entry.target_id }) : null,
      ].filter(Boolean),
    });

    const tdIp = el('td', { text: entry.ip_address || '—' });

    const tdBtn = el('td', { className: 'text-right' });
    const btnDetail = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Detalle',
      attrs: { type: 'button' },
    });
    btnDetail.addEventListener('click', () => openAuditDetailModal(entry.id));
    tdBtn.appendChild(btnDetail);

    tr.appendChild(tdDate);
    tr.appendChild(tdAction);
    tr.appendChild(tdResult);
    tr.appendChild(tdActor);
    tr.appendChild(tdTarget);
    tr.appendChild(tdIp);
    tr.appendChild(tdBtn);
    tbody.appendChild(tr);
  });
}

async function openAuditDetailModal(entryId) {
  const modal = document.getElementById('modal-audit-detail');
  const content = document.getElementById('modal-audit-content');
  const metaPre = document.getElementById('modal-audit-metadata');
  if (!modal || !content || !metaPre) return;

  clearNode(content);
  metaPre.textContent = 'Cargando...';
  content.appendChild(el('p', { className: 'text-muted', text: 'Consultando entrada de auditoría...' }));
  modal.classList.remove('hidden');

  const res = await apiFetch(`/api/v1/admin/audit/${entryId}`);
  clearNode(content);

  if (!res.ok || !res.data?.entry) {
    content.appendChild(el('p', { className: 'text-danger', text: 'No se pudo cargar la entrada de auditoría.' }));
    metaPre.textContent = 'Error';
    return;
  }

  const entry = res.data.entry;
  const fields = [
    { label: 'Identificador (UUID)', value: entry.id },
    { label: 'Acción', value: entry.action },
    { label: 'Resultado', badge: createBadge(entry.result === 'success' ? 'active' : 'deleted', entry.result) },
    { label: 'Tipo de actor', value: entry.actor_type },
    { label: 'Actor', value: entry.actor ? `${entry.actor.name} (${entry.actor.email})` : '—' },
    { label: 'Actor User ID', value: entry.actor_user_id || '—' },
    { label: 'Tipo de objetivo', value: entry.target_type || '—' },
    { label: 'ID de objetivo', value: entry.target_id || '—' },
    { label: 'Dirección IP', value: entry.ip_address || '—' },
    { label: 'Fecha y hora (UTC)', value: entry.created_at },
  ];

  fields.forEach((item) => {
    const row = el('div', {
      className: 'detail-row',
      children: [
        el('div', { className: 'detail-label', text: item.label }),
        el('div', {
          className: 'detail-value',
          children: item.badge ? [item.badge] : [el('span', { text: item.value })],
        }),
      ],
    });
    content.appendChild(row);
  });

  metaPre.textContent = JSON.stringify(entry.metadata || {}, null, 2);
}

// -----------------------------------------------------------------------------
// Pantalla: Notificaciones (Fase 5)
// -----------------------------------------------------------------------------

async function updateUnreadNotificationsCount() {
  if (!state.currentUser) {
    const navBtn = document.getElementById('nav-item-notifications');
    if (navBtn) navBtn.textContent = 'Notificaciones';
    return;
  }

  const res = await apiFetch('/api/v1/notifications/unread-count');
  if (res.ok && res.data?.data) {
    const count = Number(res.data.data.unread_count) || 0;
    const navBtn = document.getElementById('nav-item-notifications');
    if (navBtn) {
      navBtn.textContent = count > 0 ? `Notificaciones (${count})` : 'Notificaciones';
    }
  }
}

async function loadNotifications(page = 1) {
  state.pagination.notifications.page = page;
  const tbody = document.getElementById('tbody-notifications');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '8' }, text: 'Cargando notificaciones...' })],
    })
  );

  const unreadOnly = document.getElementById('filter-notifications-unread')?.checked || false;
  const params = new URLSearchParams({ page: String(page), per_page: '25' });
  if (unreadOnly) {
    params.append('unread', 'true');
  }

  const res = await apiFetch(`/api/v1/notifications?${params.toString()}`);
  clearNode(tbody);

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '8' }, text: 'Error al cargar las notificaciones.' })],
      })
    );
    return;
  }

  const notifications = res.data.data;
  const meta = res.data.meta || { current_page: 1, last_page: 1, total: notifications.length };
  state.pagination.notifications.lastPage = meta.last_page;

  const pageInfo = document.getElementById('notifications-page-info');
  const prevBtn = document.getElementById('notifications-prev-btn');
  const nextBtn = document.getElementById('notifications-next-btn');

  if (pageInfo) pageInfo.textContent = `Página ${meta.current_page} de ${meta.last_page} (Total: ${meta.total} notificaciones)`;
  if (prevBtn) prevBtn.disabled = meta.current_page <= 1;
  if (nextBtn) nextBtn.disabled = meta.current_page >= meta.last_page;

  if (notifications.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '8' }, text: 'No tienes notificaciones.' })],
      })
    );
    return;
  }

  notifications.forEach((item) => {
    const tr = el('tr');

    const tdTitle = el('td', {
      children: [
        el('strong', { text: item.title || '—' }),
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${item.id}` }),
      ],
    });

    const tdBody = el('td', { text: item.body || '—' });

    const appName = item.application ? (item.application.name || 'Aether') : 'Aether';
    const tdApp = el('td', { text: appName });

    const tdType = el('td', { text: item.type || '—' });

    const tdDate = el('td', { text: formatDate(item.created_at) });

    const isRead = Boolean(item.read_at);
    const tdStatus = el('td', {
      children: [createBadge(isRead ? 'accepted' : 'warning', isRead ? 'leída' : 'no leída')],
    });

    const tdActionUrl = el('td', {
      children: [
        item.action_url
          ? el('span', { className: 'font-mono text-xs', text: item.action_url })
          : el('span', { className: 'text-muted', text: '—' }),
      ],
    });

    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    if (!isRead) {
      const btnMarkRead = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Marcar como leída',
        attrs: { type: 'button' },
      });
      btnMarkRead.addEventListener('click', async () => {
        const r = await apiFetch(`/api/v1/notifications/${item.id}/read`, { method: 'POST' });
        if (r.ok) {
          showAlert('success', 'Notificación marcada como leída.');
          await loadNotifications(state.pagination.notifications.page);
          await updateUnreadNotificationsCount();
        }
      });
      actionsWrapper.appendChild(btnMarkRead);
    }

    const btnDelete = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Eliminar',
      attrs: { type: 'button' },
    });
    btnDelete.addEventListener('click', async () => {
      if (!confirm('¿Eliminar esta notificación?')) return;
      const r = await apiFetch(`/api/v1/notifications/${item.id}`, { method: 'DELETE' });
      if (r.ok) {
        showAlert('info', 'Notificación eliminada.');
        await loadNotifications(state.pagination.notifications.page);
        await updateUnreadNotificationsCount();
      }
    });
    actionsWrapper.appendChild(btnDelete);

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdTitle);
    tr.appendChild(tdBody);
    tr.appendChild(tdApp);
    tr.appendChild(tdType);
    tr.appendChild(tdDate);
    tr.appendChild(tdStatus);
    tr.appendChild(tdActionUrl);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

// -----------------------------------------------------------------------------
// Pantalla: Admin · Eventos (Fase 5)
// -----------------------------------------------------------------------------

async function loadAdminEvents() {
  await loadEventsSummary();
  await Promise.all([loadOutbox(1), loadFailedEvents()]);
}

async function loadEventsSummary() {
  const brokerBadge = document.getElementById('events-broker-status');
  const statPending = document.getElementById('outbox-stat-pending');
  const statRetrying = document.getElementById('outbox-stat-retrying');
  const statPublished = document.getElementById('outbox-stat-published');
  const tbodyConsumers = document.getElementById('tbody-events-consumers');
  const consumerSelect = document.getElementById('filter-failed-consumer');

  if (!brokerBadge || !tbodyConsumers) return;

  clearNode(tbodyConsumers);
  tbodyConsumers.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '4' }, text: 'Cargando resumen...' })],
    })
  );

  const res = await apiFetch('/api/v1/admin/events/summary');
  clearNode(tbodyConsumers);

  if (!res.ok || !res.data?.data) {
    brokerBadge.textContent = 'Sin conexión';
    brokerBadge.className = 'badge badge-deleted';
    tbodyConsumers.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '4' }, text: 'No se pudo cargar el resumen de eventos.' })],
      })
    );
    return;
  }

  const summary = res.data.data;
  const isReachable = Boolean(summary.broker?.reachable);

  brokerBadge.textContent = isReachable ? 'Conectado' : 'Sin conexión';
  brokerBadge.className = `badge ${isReachable ? 'badge-active' : 'badge-deleted'}`;

  const outbox = summary.outbox || {};
  if (statPending) statPending.textContent = String(outbox.pending ?? 0);
  if (statRetrying) statRetrying.textContent = String(outbox.retrying ?? 0);
  if (statPublished) statPublished.textContent = String(outbox.published ?? 0);

  const consumers = Array.isArray(summary.consumers) ? summary.consumers : [];

  // Actualizar selector de consumidores para Mensajes fallidos
  if (consumerSelect) {
    const currentVal = consumerSelect.value;
    clearNode(consumerSelect);
    consumerSelect.appendChild(el('option', { text: 'Todos', attrs: { value: '' } }));
    consumers.forEach((c) => {
      const opt = el('option', { text: c.name, attrs: { value: c.name } });
      if (c.name === currentVal) opt.selected = true;
      consumerSelect.appendChild(opt);
    });
  }

  if (consumers.length === 0) {
    tbodyConsumers.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '4' }, text: 'No hay consumidores registrados.' })],
      })
    );
    return;
  }

  consumers.forEach((c) => {
    const tr = el('tr', {
      children: [
        el('td', { children: [el('strong', { text: c.name })] }),
        el('td', { text: Array.isArray(c.events) ? c.events.join(', ') : (c.events || '—') }),
        el('td', { text: c.queued !== null && c.queued !== undefined ? String(c.queued) : '—' }),
        el('td', { text: c.failed !== null && c.failed !== undefined ? String(c.failed) : '—' }),
      ],
    });
    tbodyConsumers.appendChild(tr);
  });
}

function setupTestEventForm() {
  const form = document.getElementById('form-test-event');
  const btnCopy = document.getElementById('btn-copy-test-event-id');

  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const failSecInput = document.getElementById('test-event-fail-seconds');
      const failSec = failSecInput ? parseInt(failSecInput.value, 10) : 0;

      const res = await apiFetch('/api/v1/admin/events/test', {
        method: 'POST',
        body: { fail_for_seconds: isNaN(failSec) ? 0 : failSec },
      });

      if (res.ok && res.data?.data?.event_id) {
        const eventId = res.data.data.event_id;
        const resultAlert = document.getElementById('test-event-result');
        const idInput = document.getElementById('display-test-event-id');

        if (idInput) idInput.value = eventId;
        if (resultAlert) resultAlert.classList.remove('hidden');

        showAlert('success', `Evento de prueba enviado correctamente (ID: ${eventId}).`);

        await loadEventsSummary();
        await loadOutbox(1);
      }
    });
  }

  if (btnCopy) {
    btnCopy.addEventListener('click', async () => {
      const idInput = document.getElementById('display-test-event-id');
      if (idInput && idInput.value) {
        try {
          await navigator.clipboard.writeText(idInput.value);
          btnCopy.textContent = '¡Copiado!';
          setTimeout(() => {
            btnCopy.textContent = 'Copiar ID';
          }, 3000);
        } catch {
          idInput.select();
          showAlert('info', 'Selecciona el ID y presiona Ctrl+C para copiar.');
        }
      }
    });
  }
}

async function loadOutbox(page = 1) {
  state.pagination.outbox.page = page;
  const tbody = document.getElementById('tbody-events-outbox');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '8' }, text: 'Cargando bandeja de salida...' })],
    })
  );

  const status = document.getElementById('filter-outbox-status')?.value || '';
  const eventName = document.getElementById('filter-outbox-event-name')?.value.trim() || '';

  const params = new URLSearchParams({ page: String(page), per_page: '25' });
  if (status) params.append('status', status);
  if (eventName) params.append('event_name', eventName);

  const res = await apiFetch(`/api/v1/admin/events/outbox?${params.toString()}`);
  clearNode(tbody);

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '8' }, text: 'Error al consultar la bandeja de salida.' })],
      })
    );
    return;
  }

  const items = res.data.data;
  const meta = res.data.meta || { current_page: 1, last_page: 1, total: items.length };
  state.pagination.outbox.lastPage = meta.last_page;

  const pageInfo = document.getElementById('outbox-page-info');
  const prevBtn = document.getElementById('outbox-prev-btn');
  const nextBtn = document.getElementById('outbox-next-btn');

  if (pageInfo) pageInfo.textContent = `Página ${meta.current_page} de ${meta.last_page} (Total: ${meta.total} eventos)`;
  if (prevBtn) prevBtn.disabled = meta.current_page <= 1;
  if (nextBtn) nextBtn.disabled = meta.current_page >= meta.last_page;

  if (items.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '8' }, text: 'No hay eventos en la bandeja de salida con estos filtros.' })],
      })
    );
    return;
  }

  items.forEach((item) => {
    const tr = el('tr');

    const tdEvent = el('td', {
      children: [
        el('strong', { text: item.event_name || '—' }),
        el('div', { className: 'text-xs text-muted font-mono', text: `v${item.event_version ?? 1}` }),
      ],
    });

    const tdProducer = el('td', { text: item.producer || '—' });

    let badgeType = 'outline';
    if (item.status === 'published') badgeType = 'published';
    else if (item.status === 'retrying') badgeType = 'retrying';
    else if (item.status === 'pending') badgeType = 'pending';
    const tdStatus = el('td', { children: [createBadge(badgeType, item.status)] });

    const tdAttempts = el('td', { text: String(item.attempts ?? 0) });

    const tdError = el('td', {
      children: [
        item.last_error
          ? el('span', { className: 'text-xs text-danger', text: item.last_error })
          : el('span', { className: 'text-muted', text: '—' }),
      ],
    });

    const tdOccurred = el('td', { text: formatDate(item.occurred_at) });
    const tdPublished = el('td', { text: formatDate(item.published_at) });

    const tdId = el('td', {
      children: [el('span', { className: 'font-mono text-xs', text: item.id || '—' })],
    });

    tr.appendChild(tdEvent);
    tr.appendChild(tdProducer);
    tr.appendChild(tdStatus);
    tr.appendChild(tdAttempts);
    tr.appendChild(tdError);
    tr.appendChild(tdOccurred);
    tr.appendChild(tdPublished);
    tr.appendChild(tdId);
    tbody.appendChild(tr);
  });
}

async function loadFailedEvents() {
  const tbody = document.getElementById('tbody-events-failed');
  const alertTruncated = document.getElementById('alert-failed-truncated');
  if (!tbody) return;

  clearNode(tbody);
  if (alertTruncated) alertTruncated.classList.add('hidden');

  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '8' }, text: 'Cargando mensajes fallidos...' })],
    })
  );

  const consumerVal = document.getElementById('filter-failed-consumer')?.value || '';
  const params = new URLSearchParams();
  if (consumerVal) params.append('consumer', consumerVal);

  const url = params.toString() ? `/api/v1/admin/events/failed?${params.toString()}` : '/api/v1/admin/events/failed';
  const res = await apiFetch(url);
  clearNode(tbody);

  if (res.status === 503) {
    const errorMsg = res.data?.message || 'El broker de mensajes no está disponible.';
    tbody.appendChild(
      el('tr', {
        children: [
          el('td', {
            attrs: { colspan: '8' },
            className: 'text-warning',
            text: errorMsg,
          }),
        ],
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '8' }, text: 'Error al consultar mensajes fallidos.' })],
      })
    );
    return;
  }

  if (res.data.meta?.truncated && alertTruncated) {
    alertTruncated.classList.remove('hidden');
  }

  const items = res.data.data;
  if (items.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '8' }, text: 'No hay mensajes fallidos.' })],
      })
    );
    return;
  }

  items.forEach((msg) => {
    const tr = el('tr');

    const tdConsumer = el('td', { children: [el('strong', { text: msg.consumer || '—' })] });

    const tdEvent = el('td', {
      children: [
        el('strong', { text: msg.event_name || '—' }),
        el('div', { className: 'text-xs text-muted font-mono', text: `v${msg.event_version ?? 1}` }),
      ],
    });

    const tdAttempts = el('td', { text: String(msg.attempts ?? 0) });

    const tdError = el('td', {
      children: [
        msg.error
          ? el('span', { className: 'text-xs text-danger', text: msg.error })
          : el('span', { className: 'text-muted', text: '—' }),
      ],
    });

    const tdFailedAt = el('td', { text: formatDate(msg.failed_at) });
    const tdReprocessed = el('td', { text: String(msg.reprocessed ?? 0) });

    const tdId = el('td', {
      children: [el('span', { className: 'font-mono text-xs', text: msg.message_id || '—' })],
    });

    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    const btnReprocess = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Reprocesar',
      attrs: { type: 'button' },
    });
    btnReprocess.addEventListener('click', async () => {
      const endpoint = `/api/v1/admin/events/failed/${encodeURIComponent(msg.consumer)}/${encodeURIComponent(msg.message_id)}/reprocess`;
      const r = await apiFetch(endpoint, { method: 'POST' });
      if (r.ok) {
        showAlert('success', `Mensaje ${msg.message_id} devuelto a la cola de ${msg.consumer}.`);
        await loadFailedEvents();
        await loadEventsSummary();
        await loadOutbox(1);
      }
    });
    actionsWrapper.appendChild(btnReprocess);

    const btnDiscard = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Descartar',
      attrs: { type: 'button' },
    });
    btnDiscard.addEventListener('click', async () => {
      if (!confirm('¿Descartar este mensaje fallido? Esta acción no se puede deshacer.')) return;
      const endpoint = `/api/v1/admin/events/failed/${encodeURIComponent(msg.consumer)}/${encodeURIComponent(msg.message_id)}`;
      const r = await apiFetch(endpoint, { method: 'DELETE' });
      if (r.ok) {
        showAlert('info', `Mensaje ${msg.message_id} descartado.`);
        await loadFailedEvents();
        await loadEventsSummary();
      }
    });
    actionsWrapper.appendChild(btnDiscard);

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdConsumer);
    tr.appendChild(tdEvent);
    tr.appendChild(tdAttempts);
    tr.appendChild(tdError);
    tr.appendChild(tdFailedAt);
    tr.appendChild(tdReprocessed);
    tr.appendChild(tdId);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

// -----------------------------------------------------------------------------
// Pantalla 8: Estado & Swagger
// -----------------------------------------------------------------------------

async function loadHealthStatus() {
  const container = document.getElementById('health-container');
  if (!container) return;

  clearNode(container);
  container.appendChild(el('p', { className: 'text-muted', text: 'Comprobando conectividad de dependencias...' }));

  const res = await apiFetch('/api/v1/health');
  clearNode(container);

  if (!res.data || typeof res.data !== 'object') {
    container.appendChild(el('p', { className: 'text-danger', text: 'Respuesta de salud no válida.' }));
    return;
  }

  const health = res.data;
  const isOk = health.status === 'ok';

  // Badge general
  const statusBadge = el('div', {
    className: `health-status-badge ${isOk ? 'alert-success' : 'alert-danger'}`,
    children: [
      el('span', { text: `Estado general: ${String(health.status).toUpperCase()}` }),
    ],
  });
  container.appendChild(statusBadge);

  if (health.timestamp) {
    container.appendChild(el('p', { className: 'text-xs text-muted mb-3', text: `Verificado: ${formatDate(health.timestamp)}` }));
  }

  // Tarjetas de servicios
  const servicesGrid = el('div', { className: 'health-services-grid' });
  const services = health.services || {};

  ['database', 'redis', 'rabbitmq'].forEach((svcName) => {
    const svcData = services[svcName];
    const svcStatus = svcData?.status || 'desconocido';
    const isSvcOk = svcStatus === 'ok';

    const card = el('div', {
      className: 'health-service-card',
      children: [
        el('div', { className: 'health-service-name', text: svcName }),
        el('div', {
          className: `health-service-status ${isSvcOk ? 'text-success' : 'text-danger'}`,
          text: svcStatus.toUpperCase(),
        }),
        svcData?.latency_ms !== undefined ? el('div', { className: 'text-xs text-muted', text: `${svcData.latency_ms} ms` }) : null,
      ].filter(Boolean),
    });
    servicesGrid.appendChild(card);
  });

  container.appendChild(servicesGrid);
}

// -----------------------------------------------------------------------------
// Inicialización y eventos globales
// -----------------------------------------------------------------------------

function setupGlobalEvents() {
  // Conmutador de tema de color (sistema -> claro -> oscuro)
  const themeToggleBtn = document.getElementById('theme-toggle');
  if (themeToggleBtn) {
    updateThemeToggleBtn();
    themeToggleBtn.addEventListener('click', cycleTheme);
  }

  // Navegación lateral
  const navButtons = document.querySelectorAll('.sidebar-nav .nav-item');
  navButtons.forEach((btn) => {
    btn.addEventListener('click', () => {
      const targetView = btn.getAttribute('data-view');
      if (targetView) navigateTo(targetView);
    });
  });

  // Botón cerrar sesión en cabecera y en Mi cuenta
  document.getElementById('header-logout-btn')?.addEventListener('click', handleLogout);
  document.getElementById('btn-account-logout')?.addEventListener('click', handleLogout);

  // Refrescar en Mi cuenta
  document.getElementById('btn-refresh-me')?.addEventListener('click', loadAccountDetails);

  // Refrescar en Mis aplicaciones
  document.getElementById('btn-refresh-my-apps')?.addEventListener('click', loadMyApplications);

  // Filtros y paginación en Admin Usuarios
  document.getElementById('form-filter-users')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadUsers(1);
  });
  document.getElementById('btn-reset-users-filter')?.addEventListener('click', () => {
    document.getElementById('form-filter-users')?.reset();
    loadUsers(1);
  });
  document.getElementById('btn-refresh-users')?.addEventListener('click', () => loadUsers(state.pagination.users.page));
  document.getElementById('users-prev-btn')?.addEventListener('click', () => {
    if (state.pagination.users.page > 1) loadUsers(state.pagination.users.page - 1);
  });
  document.getElementById('users-next-btn')?.addEventListener('click', () => {
    if (state.pagination.users.page < state.pagination.users.lastPage) loadUsers(state.pagination.users.page + 1);
  });

  // Filtros y paginación en Admin Invitaciones
  document.getElementById('form-filter-invitations')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadInvitations(1);
  });
  document.getElementById('btn-reset-invitations-filter')?.addEventListener('click', () => {
    document.getElementById('form-filter-invitations')?.reset();
    loadInvitations(1);
  });
  document.getElementById('btn-refresh-invitations')?.addEventListener('click', () => loadInvitations(state.pagination.invitations.page));
  document.getElementById('invitations-prev-btn')?.addEventListener('click', () => {
    if (state.pagination.invitations.page > 1) loadInvitations(state.pagination.invitations.page - 1);
  });
  document.getElementById('invitations-next-btn')?.addEventListener('click', () => {
    if (state.pagination.invitations.page < state.pagination.invitations.lastPage) loadInvitations(state.pagination.invitations.page + 1);
  });

  // Filtros y paginación en Admin Aplicaciones
  document.getElementById('form-filter-admin-apps')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadAdminApplications(1);
  });
  document.getElementById('btn-reset-admin-apps-filter')?.addEventListener('click', () => {
    document.getElementById('form-filter-admin-apps')?.reset();
    loadAdminApplications(1);
  });
  document.getElementById('btn-refresh-admin-apps')?.addEventListener('click', () => loadAdminApplications(state.pagination.adminApps.page));
  document.getElementById('admin-apps-prev-btn')?.addEventListener('click', () => {
    if (state.pagination.adminApps.page > 1) loadAdminApplications(state.pagination.adminApps.page - 1);
  });
  document.getElementById('admin-apps-next-btn')?.addEventListener('click', () => {
    if (state.pagination.adminApps.page < state.pagination.adminApps.lastPage) loadAdminApplications(state.pagination.adminApps.page + 1);
  });

  // Paginación modal usuarios de aplicación
  document.getElementById('app-users-prev-btn')?.addEventListener('click', () => {
    if (state.pagination.appUsers.page > 1) loadAppUsers(state.pagination.appUsers.appId, state.pagination.appUsers.page - 1);
  });
  document.getElementById('app-users-next-btn')?.addEventListener('click', () => {
    if (state.pagination.appUsers.page < state.pagination.appUsers.lastPage) {
      loadAppUsers(state.pagination.appUsers.appId, state.pagination.appUsers.page + 1);
    }
  });

  // Filtros y paginación en Admin Auditoría
  document.getElementById('form-filter-audit')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadAuditEntries(1);
  });
  document.getElementById('btn-reset-audit-filter')?.addEventListener('click', () => {
    document.getElementById('form-filter-audit')?.reset();
    loadAuditEntries(1);
  });
  document.getElementById('btn-refresh-audit')?.addEventListener('click', () => loadAuditEntries(state.pagination.audit.page));
  document.getElementById('audit-prev-btn')?.addEventListener('click', () => {
    if (state.pagination.audit.page > 1) loadAuditEntries(state.pagination.audit.page - 1);
  });
  document.getElementById('audit-next-btn')?.addEventListener('click', () => {
    if (state.pagination.audit.page < state.pagination.audit.lastPage) loadAuditEntries(state.pagination.audit.page + 1);
  });

  // Botón comprobar salud
  document.getElementById('btn-check-health')?.addEventListener('click', loadHealthStatus);

  // Cerrar modales con [data-close-modal]
  document.querySelectorAll('[data-close-modal]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const targetId = btn.getAttribute('data-close-modal');
      const targetModal = document.getElementById(targetId);
      if (targetModal) targetModal.classList.add('hidden');
    });
  });

  // Cerrar modal al hacer clic en el backdrop
  document.querySelectorAll('.modal-backdrop').forEach((backdrop) => {
    backdrop.addEventListener('click', (e) => {
      if (e.target === backdrop) {
        backdrop.classList.add('hidden');
      }
    });
  });

  // Formularios específicos
  setupAuthForms();
  setupInvitationForms();
  setupAdminAppForms();
  setupAppUsersAccessEvents();
  setupAccountProfileForm();
  setupAccountPreferencesForm();
  setupAccountPasswordForm();
  setupAccountSessionsEvents();
  setupPasswordResetTokenModalEvents();
  setupTestEventForm();

  // Filtros y paginación en Notificaciones
  document.getElementById('form-filter-notifications')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadNotifications(1);
  });
  document.getElementById('filter-notifications-unread')?.addEventListener('change', () => {
    loadNotifications(1);
  });
  document.getElementById('btn-reset-notifications-filter')?.addEventListener('click', () => {
    const unreadCheckbox = document.getElementById('filter-notifications-unread');
    if (unreadCheckbox) unreadCheckbox.checked = false;
    loadNotifications(1);
  });
  document.getElementById('btn-refresh-notifications')?.addEventListener('click', async () => {
    await loadNotifications(state.pagination.notifications.page);
    await updateUnreadNotificationsCount();
  });
  document.getElementById('btn-read-all-notifications')?.addEventListener('click', async () => {
    const r = await apiFetch('/api/v1/notifications/read-all', { method: 'POST' });
    if (r.ok) {
      showAlert('success', 'Todas las notificaciones han sido marcadas como leídas.');
      await loadNotifications(1);
      await updateUnreadNotificationsCount();
    }
  });
  document.getElementById('notifications-prev-btn')?.addEventListener('click', () => {
    if (state.pagination.notifications.page > 1) {
      loadNotifications(state.pagination.notifications.page - 1);
    }
  });
  document.getElementById('notifications-next-btn')?.addEventListener('click', () => {
    if (state.pagination.notifications.page < state.pagination.notifications.lastPage) {
      loadNotifications(state.pagination.notifications.page + 1);
    }
  });

  // Admin Eventos: resumen y actualización
  document.getElementById('btn-refresh-events-summary')?.addEventListener('click', loadEventsSummary);

  // Admin Eventos: bandeja de salida (outbox)
  document.getElementById('btn-refresh-outbox')?.addEventListener('click', () => {
    loadOutbox(state.pagination.outbox.page);
  });
  document.getElementById('form-filter-outbox')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadOutbox(1);
  });
  document.getElementById('btn-reset-outbox-filter')?.addEventListener('click', () => {
    document.getElementById('form-filter-outbox')?.reset();
    loadOutbox(1);
  });
  document.getElementById('outbox-prev-btn')?.addEventListener('click', () => {
    if (state.pagination.outbox.page > 1) {
      loadOutbox(state.pagination.outbox.page - 1);
    }
  });
  document.getElementById('outbox-next-btn')?.addEventListener('click', () => {
    if (state.pagination.outbox.page < state.pagination.outbox.lastPage) {
      loadOutbox(state.pagination.outbox.page + 1);
    }
  });

  // Admin Eventos: mensajes fallidos
  document.getElementById('filter-failed-consumer')?.addEventListener('change', loadFailedEvents);
  document.getElementById('form-filter-failed-events')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadFailedEvents();
  });
  document.getElementById('btn-reset-failed-filter')?.addEventListener('click', () => {
    const select = document.getElementById('filter-failed-consumer');
    if (select) select.value = '';
    loadFailedEvents();
  });
  document.getElementById('btn-refresh-failed-events')?.addEventListener('click', loadFailedEvents);

  // Refrescar identidades en Mi cuenta
  document.getElementById('btn-refresh-identities')?.addEventListener('click', loadAccountIdentities);
}

// Arranque de la aplicación
document.addEventListener('DOMContentLoaded', async () => {
  setupGlobalEvents();
  const isGoogleOk = handleGoogleCallbackParams();
  const user = await checkSession();
  if (user) {
    navigateTo('account');
  } else if (isGoogleOk) {
    navigateTo('account');
  } else {
    navigateTo('auth');
  }
});
