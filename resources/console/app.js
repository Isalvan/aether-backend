/**
 * Consola de desarrollo para aether-backend
 * Módulo ES; el panel de tiempo real usa Pusher cargado desde cdnjs.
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
    transactions: { page: 1, lastPage: 1 },
  },
  flowt: {
    wallets: [],
    categories: [],
    subscriptions: [],
    settings: null,
    editingWalletId: null,
    editingSubscriptionId: null,
    upcomingDays: 30,
  },
};

function isValidHexColor(color) {
  return typeof color === 'string' && /^#[0-9a-fA-F]{6}$/.test(color.trim());
}

function formatYmdDate(ymd) {
  if (!ymd) return '—';
  if (/^\d{4}-\d{2}-\d{2}$/.test(ymd)) {
    const parts = ymd.split('-');
    return `${parts[2]}/${parts[1]}/${parts[0]}`;
  }
  return formatDate(ymd);
}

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

const formatIsoDate = formatDate;

function renderEmptyRow(tbody, colspan, message) {
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: String(colspan) }, text: message })],
    })
  );
}

function createBadge(type, label) {
  return el('span', { className: `badge badge-${type}`, text: label || type });
}

// -----------------------------------------------------------------------------
// Funciones monetarias y de cálculo sin coma flotante (Flowt)
// -----------------------------------------------------------------------------

function parseMoneyToCents(text, { allowEmpty = false, fieldName = 'importe' } = {}) {
  if (text === null || text === undefined) {
    if (allowEmpty) return { valid: true, cents: null };
    return { valid: false, error: `El campo ${fieldName} es obligatorio.` };
  }
  let str = String(text).trim().replace(/\s*€$/, '');
  if (str === '') {
    if (allowEmpty) return { valid: true, cents: null };
    return { valid: false, error: `El campo ${fieldName} es obligatorio.` };
  }
  // Formato español con separador de miles: 1.000 o 1.234.567,89. Un punto seguido de
  // exactamente tres cifras nunca es un decimal válido (máximo dos), así que no hay ambigüedad.
  if (/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/.test(str)) {
    str = str.replace(/\./g, '');
  }
  if (!/^\d+([.,]\d{1,2})?$/.test(str)) {
    return { valid: false, error: `Formato de ${fieldName} no válido. Usa números con hasta 2 decimales (ej: 12,50 o 12.50).` };
  }
  const parts = str.split(/[.,]/);
  const integerPart = parts[0];
  const decimalPart = (parts[1] || '').padEnd(2, '0');
  const centsStr = (integerPart + decimalPart).replace(/^0+(?=\d)/, '');
  const cents = parseInt(centsStr || '0', 10);
  if (!Number.isSafeInteger(cents) || cents < 0) {
    return { valid: false, error: `El ${fieldName} excede el rango admitido.` };
  }
  return { valid: true, cents };
}

function formatCurrency(cents, currency = 'EUR') {
  if (cents === null || cents === undefined || isNaN(Number(cents))) return '—';
  const amount = Number(cents) / 100;
  try {
    return new Intl.NumberFormat('es-ES', {
      style: 'currency',
      currency: currency || 'EUR',
    }).format(amount);
  } catch {
    return `${amount.toFixed(2)} ${currency}`;
  }
}

function parsePercentageToBasisPoints(text, { allowEmpty = false } = {}) {
  if (text === null || text === undefined || String(text).trim() === '') {
    if (allowEmpty) return { valid: true, basisPoints: null };
    return { valid: false, error: 'El porcentaje es obligatorio.' };
  }
  const str = String(text).trim();
  if (!/^\d+([.,]\d{1,2})?$/.test(str)) {
    return { valid: false, error: 'Formato de porcentaje no válido. Usa números con hasta 2 decimales (ej: 10,00).' };
  }
  const parts = str.split(/[.,]/);
  const integerPart = parts[0];
  const decimalPart = (parts[1] || '').padEnd(2, '0');
  const bpStr = (integerPart + decimalPart).replace(/^0+(?=\d)/, '');
  const bp = parseInt(bpStr || '0', 10);
  if (!Number.isSafeInteger(bp) || bp < 0 || bp > 10000) {
    return { valid: false, error: 'El porcentaje debe estar comprendido entre 0 y 100 % (0 a 10.000 puntos básicos).' };
  }
  return { valid: true, basisPoints: bp };
}

function formatBasisPoints(basisPoints) {
  if (basisPoints === null || basisPoints === undefined || isNaN(Number(basisPoints))) return '—';
  const val = Number(basisPoints) / 100;
  return `${val.toLocaleString('es-ES', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} %`;
}

function toLocalDatetimeInputValue(date = new Date()) {
  const pad = (n) => String(n).padStart(2, '0');
  const y = date.getFullYear();
  const m = pad(date.getMonth() + 1);
  const d = pad(date.getDate());
  const h = pad(date.getHours());
  const min = pad(date.getMinutes());
  return `${y}-${m}-${d}T${h}:${min}`;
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

function maskSensitiveFields(obj) {
  if (typeof obj === 'string') {
    return obj.replace(/"(pin|current_pin|password|current_password|password_confirmation)"\s*:\s*"[^"]*"/g, '"$1":"********"');
  }
  if (!obj || typeof obj !== 'object') return obj;
  if (Array.isArray(obj)) return obj.map(maskSensitiveFields);
  const sanitized = {};
  for (const [k, v] of Object.entries(obj)) {
    if (k === 'pin' || k === 'current_pin' || k === 'password' || k === 'current_password' || k === 'password_confirmation') {
      sanitized[k] = '********';
    } else if (typeof v === 'object' && v !== null) {
      sanitized[k] = maskSensitiveFields(v);
    } else {
      sanitized[k] = v;
    }
  }
  return sanitized;
}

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
    const safeBody = maskSensitiveFields(body);
    if (safeBody === null || safeBody === undefined || safeBody === '') {
      detailBody.textContent = '(Sin cuerpo de respuesta)';
    } else if (typeof safeBody === 'object') {
      detailBody.textContent = JSON.stringify(safeBody, null, 2);
    } else {
      detailBody.textContent = String(safeBody);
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

  // En localhost el navegador envía Sec-Fetch-Site y el backend lo acepta como prueba de mismo origen.
  // Al abrir la consola por la IP de la red local (por ejemplo desde el móvil) el origen no es seguro y
  // esa cabecera no se envía: hace falta el token CSRF que Laravel deja en la cookie XSRF-TOKEN.
  if (method !== 'GET' && method !== 'HEAD') {
    const xsrf = document.cookie.split('; ').find((cookie) => cookie.startsWith('XSRF-TOKEN='));
    if (xsrf) {
      headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrf.slice('XSRF-TOKEN='.length));
    }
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
      if (url.includes('/api/v1/flowt')) {
        showAlert('warning', 'Tu cuenta no tiene Flowt activado. Actívalo en Mis aplicaciones.');
      } else {
        showAlert('danger', errorMsg || 'Acceso denegado: permiso insuficiente.');
      }
    } else if (response.status === 409) {
      showAlert('warning', errorMsg || 'Conflicto de negocio en la operación.');
    } else if (response.status === 419) {
      showAlert('warning', errorMsg || 'Token CSRF no válido o expirado.');
    } else if (response.status === 423) {
      showAlert('danger', errorMsg || 'PIN bloqueado temporalmente. Inténtalo más tarde.');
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
  if (!user || user.id !== state.currentUser?.id) disconnectRealtime(true);
  state.currentUser = user;
  const userBadge = document.getElementById('user-badge');
  const userText = document.getElementById('header-user-text');
  const logoutBtn = document.getElementById('header-logout-btn');
  const adminNav = document.getElementById('admin-nav-group');
  const navItemNotifications = document.getElementById('nav-item-notifications');
  const flowtNav = document.getElementById('flowt-nav-group');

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
    if (flowtNav) {
      flowtNav.classList.remove('hidden');
    }
    updateUnreadNotificationsCount();
  } else {
    if (userBadge) userBadge.classList.remove('authenticated');
    if (userText) userText.textContent = 'Sin sesión';
    if (logoutBtn) logoutBtn.classList.add('hidden');
    if (adminNav) adminNav.classList.add('hidden');
    if (flowtNav) flowtNav.classList.add('hidden');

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
  if ((viewId === 'realtime' || viewId === 'notifications' || viewId === 'flowt-wallets' || viewId === 'flowt-transactions' || viewId === 'flowt-subscriptions' || viewId === 'flowt-settings') && !state.currentUser) {
    showAlert('warning', 'Inicia sesión para acceder a esta sección.');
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
  if (viewId === 'realtime' && !realtimeClient) connectRealtime();
  if (viewId === 'account') loadAccountDetails();
  if (viewId === 'my-apps') loadMyApplications();
  if (viewId === 'notifications') {
    loadNotifications(1);
    updateUnreadNotificationsCount();
  }
  if (viewId === 'flowt-wallets') {
    loadFlowtWallets();
    loadFlowtCategories();
  }
  if (viewId === 'flowt-transactions') {
    loadFlowtTransactionsView();
  }
  if (viewId === 'flowt-subscriptions') {
    loadFlowtSubscriptionsView();
  }
  if (viewId === 'flowt-settings') {
    loadFlowtSettingsView();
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
// Pantalla Flowt: Carteras (Fase 7.1)
// -----------------------------------------------------------------------------

async function loadFlowtWallets() {
  const totalsContainer = document.getElementById('flowt-wallets-totals');
  const tbody = document.getElementById('tbody-flowt-wallets');
  const showInactive = document.getElementById('filter-wallets-show-inactive')?.checked || false;

  if (totalsContainer) {
    clearNode(totalsContainer);
    totalsContainer.appendChild(el('p', { className: 'text-muted text-sm', text: 'Cargando totales...' }));
  }
  if (tbody) {
    clearNode(tbody);
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '9' }, text: 'Cargando carteras...' })],
      })
    );
  }

  const endpoint = `/api/v1/flowt/wallets?include_inactive=${showInactive ? 'true' : 'false'}`;
  const res = await apiFetch(endpoint);

  if (res.status === 403) {
    const msg = 'Tu cuenta no tiene Flowt activado. Actívalo en Mis aplicaciones.';
    if (totalsContainer) {
      clearNode(totalsContainer);
      totalsContainer.appendChild(el('p', { className: 'text-warning text-sm', text: msg }));
    }
    if (tbody) {
      clearNode(tbody);
      tbody.appendChild(
        el('tr', {
          children: [el('td', { attrs: { colspan: '9' }, className: 'text-warning', text: msg })],
        })
      );
    }
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    if (totalsContainer) {
      clearNode(totalsContainer);
      totalsContainer.appendChild(el('p', { className: 'text-danger text-sm', text: 'No se pudieron consultar los saldos.' }));
    }
    if (tbody) {
      clearNode(tbody);
      tbody.appendChild(
        el('tr', {
          children: [el('td', { attrs: { colspan: '9' }, className: 'text-danger', text: 'Error al consultar las carteras.' })],
        })
      );
    }
    return;
  }

  state.flowt.wallets = res.data.data;
  renderFlowtWalletsTotals(res.data.meta?.totals || []);
  renderFlowtWalletsTable(state.flowt.wallets);
  if (!state.flowt.editingWalletId) {
    const currencySelect = document.getElementById('wallet-form-currency');
    updateTopUpSourceOptions(currencySelect ? currencySelect.value : 'EUR');
  }
}

function renderFlowtWalletsTotals(totals) {
  const container = document.getElementById('flowt-wallets-totals');
  if (!container) return;

  clearNode(container);

  if (!Array.isArray(totals) || totals.length === 0) {
    container.appendChild(el('p', { className: 'text-muted text-sm', text: 'Sin carteras registradas para calcular totales.' }));
    return;
  }

  totals.forEach((item) => {
    const isNegative = Number(item.balance_minor) < 0;
    const card = el('div', {
      className: 'flowt-total-card',
      children: [
        el('span', { className: 'flowt-total-currency', text: `Total ${item.currency}` }),
        el('span', {
          className: `flowt-total-balance ${isNegative ? 'text-danger' : ''}`,
          text: formatCurrency(item.balance_minor, item.currency),
        }),
      ],
    });
    container.appendChild(card);
  });
}

function renderFlowtWalletsTable(wallets) {
  const tbody = document.getElementById('tbody-flowt-wallets');
  if (!tbody) return;

  clearNode(tbody);

  if (!Array.isArray(wallets) || wallets.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '9' }, text: 'No hay carteras registradas.' })],
      })
    );
    return;
  }

  const activeWallets = wallets.filter((w) => w.is_active);

  const walletTypeLabels = {
    standard: 'Normal',
    primary: 'Principal',
    subscriptions: 'Suscripciones',
    cash: 'Metálico',
    internal: 'Interna',
  };

  wallets.forEach((wallet) => {
    const tr = el('tr');

    // 1. Orden
    const tdOrder = el('td', {
      children: [
        el('span', {
          className: 'font-mono text-xs',
          text: wallet.sort_order !== null && wallet.sort_order !== undefined ? String(wallet.sort_order) : '—',
        }),
      ],
    });

    // 2. Nombre
    const tdName = el('td', {
      children: [
        el('strong', { text: wallet.name }),
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${wallet.id}` }),
      ],
    });

    // 3. Tipo (insignia)
    const typeLabel = walletTypeLabels[wallet.wallet_type] || wallet.wallet_type;
    let badgeType = 'user';
    if (wallet.wallet_type === 'primary') badgeType = 'admin';
    else if (wallet.wallet_type === 'subscriptions') badgeType = 'warning';
    else if (wallet.wallet_type === 'cash') badgeType = 'accepted';
    else if (wallet.wallet_type === 'internal') badgeType = 'secondary';
    const tdType = el('td', { children: [createBadge(badgeType, typeLabel)] });

    // 4. Aportación
    let allocationText = 'Sin aportación';
    if (wallet.allocation_type === 'fixed') {
      allocationText = `Fija ${formatCurrency(wallet.fixed_allocation_minor, wallet.currency)}`;
    } else if (wallet.allocation_type === 'percentage') {
      allocationText = formatBasisPoints(wallet.allocation_basis_points);
    } else if (wallet.allocation_type === 'remainder') {
      allocationText = 'Resto';
    }
    const tdAllocation = el('td', { text: allocationText });

    // 5. Objetivo
    let goalText = '—';
    if (wallet.goal_amount_minor !== null && wallet.goal_amount_minor !== undefined) {
      goalText = formatCurrency(wallet.goal_amount_minor, wallet.currency);
      if (wallet.cap_at_goal) {
        goalText += ' (Tope)';
      }
    }
    const tdGoal = el('td', { text: goalText });

    // 6. Saldo (en rojo si es negativo)
    const isNegative = Number(wallet.balance_minor) < 0;
    const tdBalance = el('td', {
      className: isNegative ? 'text-danger' : '',
      children: [el('strong', { text: formatCurrency(wallet.balance_minor, wallet.currency) })],
    });

    // 7. Deuda
    let debtNode;
    if (wallet.debt && wallet.debt.outstanding_minor !== undefined && wallet.debt.outstanding_minor !== null) {
      const debtAmount = formatCurrency(wallet.debt.outstanding_minor, wallet.currency);
      const lenderName = wallet.debt.lender_wallet_name || 'otra cartera';
      debtNode = el('span', {
        className: 'text-warning font-bold',
        text: `Debe ${debtAmount} a ${lenderName}`,
      });
    } else {
      debtNode = el('span', { className: 'text-muted', text: '—' });
    }
    const tdDebt = el('td', { children: [debtNode] });

    // 8. Estado
    const tdStatus = el('td', {
      children: [createBadge(wallet.is_active ? 'active' : 'revoked', wallet.is_active ? 'Activa' : 'Archivada')],
    });

    // 9. Acciones
    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    // Subir / Bajar (solo activas)
    if (wallet.is_active) {
      const activeIdx = activeWallets.findIndex((w) => w.id === wallet.id);

      const btnUp = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Subir',
        attrs: { type: 'button' },
      });
      if (activeIdx <= 0) {
        btnUp.disabled = true;
      } else {
        btnUp.addEventListener('click', async () => {
          const reordered = activeWallets.slice();
          const temp = reordered[activeIdx];
          reordered[activeIdx] = reordered[activeIdx - 1];
          reordered[activeIdx - 1] = temp;
          await reorderActiveWallets(reordered);
        });
      }
      actionsWrapper.appendChild(btnUp);

      const btnDown = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Bajar',
        attrs: { type: 'button' },
      });
      if (activeIdx < 0 || activeIdx >= activeWallets.length - 1) {
        btnDown.disabled = true;
      } else {
        btnDown.addEventListener('click', async () => {
          const reordered = activeWallets.slice();
          const temp = reordered[activeIdx];
          reordered[activeIdx] = reordered[activeIdx + 1];
          reordered[activeIdx + 1] = temp;
          await reorderActiveWallets(reordered);
        });
      }
      actionsWrapper.appendChild(btnDown);
    }

    // Subsanar
    if (wallet.top_up_target_minor !== null && wallet.top_up_target_minor !== undefined && Number(wallet.balance_minor) < Number(wallet.top_up_target_minor)) {
      const diffCents = wallet.top_up_target_minor - wallet.balance_minor;
      const diffFormatted = formatCurrency(diffCents, wallet.currency);
      const btnTopUp = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Subsanar',
        attrs: { type: 'button' },
      });
      btnTopUp.addEventListener('click', async () => {
        if (!confirm(`¿Subsanar la cartera "${wallet.name}"? Se traspasarán ${diffFormatted}.`)) return;
        const res = await apiFetch(`/api/v1/flowt/wallets/${wallet.id}/top-up`, { method: 'POST' });
        if (res.ok) {
          showAlert('success', 'Cartera subsanada correctamente.');
          await loadFlowtWallets();
        } else if (res.status === 422 || res.status === 409) {
          await loadFlowtWallets();
          const msg = res.data?.errors?.wallet?.[0] || res.data?.message || 'No se pudo subsanar la cartera.';
          if (res.status === 422) {
            showAlert('warning', msg);
          }
        }
      });
      actionsWrapper.appendChild(btnTopUp);
    }

    // Saldar deuda
    if (wallet.debt !== null && wallet.debt !== undefined) {
      const debtAmount = formatCurrency(wallet.debt.outstanding_minor, wallet.currency);
      const btnSettle = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Saldar deuda',
        attrs: { type: 'button' },
      });
      btnSettle.addEventListener('click', async () => {
        if (!confirm(`¿Saldar la deuda de "${wallet.name}" por importe de ${debtAmount}?`)) return;
        const res = await apiFetch(`/api/v1/flowt/wallets/${wallet.id}/debt/settle`, { method: 'POST' });
        if (res.ok) {
          showAlert('success', 'Deuda saldada correctamente.');
          await loadFlowtWallets();
        } else if (res.status === 422 || res.status === 409) {
          await loadFlowtWallets();
          const msg = res.data?.errors?.wallet?.[0] || res.data?.message || 'No se pudo saldar la deuda.';
          if (res.status === 422) {
            showAlert('warning', msg);
          }
        }
      });
      actionsWrapper.appendChild(btnSettle);
    }

    // Editar
    const btnEdit = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Editar',
      attrs: { type: 'button' },
    });
    btnEdit.addEventListener('click', () => startEditWallet(wallet));
    actionsWrapper.appendChild(btnEdit);

    // Archivar / Reactivar
    if (wallet.is_active) {
      const btnArchive = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Archivar',
        attrs: { type: 'button' },
      });
      btnArchive.addEventListener('click', async () => {
        if (!confirm(`¿Archivar la cartera "${wallet.name}"?`)) return;
        const r = await apiFetch(`/api/v1/flowt/wallets/${wallet.id}`, {
          method: 'PATCH',
          body: { is_active: false },
        });
        if (r.ok) {
          showAlert('info', `Cartera "${wallet.name}" archivada.`);
          await loadFlowtWallets();
        }
      });
      actionsWrapper.appendChild(btnArchive);
    } else {
      const btnReactivate = el('button', {
        className: 'btn btn-xs btn-success',
        text: 'Reactivar',
        attrs: { type: 'button' },
      });
      btnReactivate.addEventListener('click', async () => {
        const r = await apiFetch(`/api/v1/flowt/wallets/${wallet.id}`, {
          method: 'PATCH',
          body: { is_active: true },
        });
        if (r.ok) {
          showAlert('success', `Cartera "${wallet.name}" reactivada.`);
          await loadFlowtWallets();
        }
      });
      actionsWrapper.appendChild(btnReactivate);
    }

    // Eliminar
    const btnDelete = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Eliminar',
      attrs: { type: 'button' },
    });
    btnDelete.addEventListener('click', async () => {
      if (!confirm(`¿Eliminar definitivamente la cartera "${wallet.name}"? Esta acción no se puede deshacer.`)) {
        return;
      }
      const r = await apiFetch(`/api/v1/flowt/wallets/${wallet.id}`, { method: 'DELETE' });
      if (r.ok) {
        showAlert('info', `Cartera "${wallet.name}" eliminada.`);
        await loadFlowtWallets();
      }
    });
    actionsWrapper.appendChild(btnDelete);

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdOrder);
    tr.appendChild(tdName);
    tr.appendChild(tdType);
    tr.appendChild(tdAllocation);
    tr.appendChild(tdGoal);
    tr.appendChild(tdBalance);
    tr.appendChild(tdDebt);
    tr.appendChild(tdStatus);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

async function reorderActiveWallets(activeWallets) {
  const walletIds = activeWallets.map((w) => w.id);
  const res = await apiFetch('/api/v1/flowt/wallets/order', {
    method: 'PUT',
    body: { wallet_ids: walletIds },
  });
  if (res.ok) {
    showAlert('success', 'Orden de carteras actualizado correctamente.');
    await loadFlowtWallets();
  }
}

function updateTopUpSourceOptions(selectedCurrency, currentSourceWalletId = null, excludeWalletId = null) {
  const select = document.getElementById('wallet-form-top-up-source');
  if (!select) return;

  const currentVal = currentSourceWalletId !== null ? currentSourceWalletId : select.value;
  clearNode(select);
  select.appendChild(el('option', { text: 'Automática', attrs: { value: '' } }));

  const activeWallets = (state.flowt.wallets || []).filter((w) => {
    if (!w.is_active) return false;
    if (excludeWalletId && w.id === excludeWalletId) return false;
    if (selectedCurrency && w.currency !== selectedCurrency) return false;
    return true;
  });

  activeWallets.forEach((w) => {
    const opt = el('option', {
      text: `${w.name} (${formatCurrency(w.balance_minor, w.currency)})`,
      attrs: { value: w.id },
    });
    if (w.id === currentVal) opt.selected = true;
    select.appendChild(opt);
  });
}

function setupFlowtWalletForm() {
  const form = document.getElementById('form-flowt-wallet');
  const allocSelect = document.getElementById('wallet-form-allocation-type');
  const fixedGroup = document.getElementById('group-wallet-fixed-allocation');
  const percentGroup = document.getElementById('group-wallet-percentage-allocation');
  const btnCancel = document.getElementById('btn-cancel-edit-wallet');
  const currencySelect = document.getElementById('wallet-form-currency');

  if (currencySelect) {
    currencySelect.addEventListener('change', () => {
      if (!state.flowt.editingWalletId) {
        updateTopUpSourceOptions(currencySelect.value);
      }
    });
  }

  function updateAllocationFields() {
    const val = allocSelect ? allocSelect.value : 'none';
    if (fixedGroup) {
      if (val === 'fixed') fixedGroup.classList.remove('hidden');
      else fixedGroup.classList.add('hidden');
    }
    if (percentGroup) {
      if (val === 'percentage') percentGroup.classList.remove('hidden');
      else percentGroup.classList.add('hidden');
    }
  }

  if (allocSelect) {
    allocSelect.addEventListener('change', updateAllocationFields);
  }

  if (btnCancel) {
    btnCancel.addEventListener('click', cancelEditWallet);
  }

  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(form);

      const isEditing = Boolean(state.flowt.editingWalletId);
      const name = form.name.value.trim();
      const currency = form.currency.value;
      const wallet_type = form.wallet_type.value;
      const allocation_type = form.allocation_type.value;
      const cap_at_goal = Boolean(form.cap_at_goal.checked);

      let fixed_allocation_minor = null;
      let allocation_basis_points = null;

      if (allocation_type === 'fixed') {
        const fixedText = form.fixed_allocation.value;
        const pRes = parseMoneyToCents(fixedText, { fieldName: 'importe fijo de aportación' });
        if (!pRes.valid) {
          setFormErrors(form, { fixed_allocation_minor: [pRes.error] });
          return;
        }
        fixed_allocation_minor = pRes.cents;
      } else if (allocation_type === 'percentage') {
        const percentText = form.percentage_allocation.value;
        const pRes = parsePercentageToBasisPoints(percentText);
        if (!pRes.valid) {
          setFormErrors(form, { allocation_basis_points: [pRes.error] });
          return;
        }
        allocation_basis_points = pRes.basisPoints;
      }

      let goal_amount_minor = null;
      const goalText = form.goal_amount.value.trim();
      if (goalText) {
        const gRes = parseMoneyToCents(goalText, { fieldName: 'importe objetivo' });
        if (!gRes.valid) {
          setFormErrors(form, { goal_amount_minor: [gRes.error] });
          return;
        }
        goal_amount_minor = gRes.cents;
      }

      let top_up_target_minor = null;
      const topUpTargetText = form.top_up_target?.value?.trim();
      if (topUpTargetText) {
        const tRes = parseMoneyToCents(topUpTargetText, { fieldName: 'saldo mínimo' });
        if (!tRes.valid) {
          setFormErrors(form, { top_up_target_minor: [tRes.error] });
          return;
        }
        top_up_target_minor = tRes.cents;
      }

      const top_up_source_wallet_id = form.top_up_source_wallet_id?.value || null;

      let extra_allocation_minor = null;
      const extraAllocText = form.extra_allocation?.value?.trim();
      if (extraAllocText) {
        const eRes = parseMoneyToCents(extraAllocText, { fieldName: 'aportación extra' });
        if (!eRes.valid) {
          setFormErrors(form, { extra_allocation_minor: [eRes.error] });
          return;
        }
        extra_allocation_minor = eRes.cents;
      }

      const checkedMonths = [];
      const monthCheckboxes = document.querySelectorAll('#wallet-form-extra-months-container input[type="checkbox"]:checked');
      monthCheckboxes.forEach((cb) => {
        const num = parseInt(cb.value, 10);
        if (!isNaN(num) && num >= 1 && num <= 12) {
          checkedMonths.push(num);
        }
      });
      const extra_allocation_months = checkedMonths.length > 0 ? checkedMonths : null;

      let res;
      if (isEditing) {
        const payload = {
          name,
          wallet_type,
          allocation_type,
          fixed_allocation_minor,
          allocation_basis_points,
          goal_amount_minor,
          cap_at_goal,
          top_up_target_minor,
          top_up_source_wallet_id,
          extra_allocation_minor,
          extra_allocation_months,
        };
        res = await apiFetch(`/api/v1/flowt/wallets/${state.flowt.editingWalletId}`, {
          method: 'PATCH',
          body: payload,
        });
      } else {
        const payload = {
          name,
          currency,
          wallet_type,
          allocation_type,
          fixed_allocation_minor,
          allocation_basis_points,
          goal_amount_minor,
          cap_at_goal,
          top_up_target_minor,
          top_up_source_wallet_id,
          extra_allocation_minor,
          extra_allocation_months,
        };
        res = await apiFetch('/api/v1/flowt/wallets', {
          method: 'POST',
          body: payload,
        });
      }

      if (res.ok) {
        showAlert('success', isEditing ? 'Cartera actualizada correctamente.' : 'Cartera creada correctamente.');
        cancelEditWallet();
        await loadFlowtWallets();
      } else if (res.status === 422) {
        setFormErrors(form, res.data?.errors);
      }
    });
  }
}

function startEditWallet(wallet) {
  state.flowt.editingWalletId = wallet.id;
  const form = document.getElementById('form-flowt-wallet');
  if (!form) return;

  clearFormErrors(form);

  const titleEl = document.getElementById('title-flowt-wallet-form');
  const btnCancel = document.getElementById('btn-cancel-edit-wallet');
  const currencySelect = document.getElementById('wallet-form-currency');
  const currencyHint = document.getElementById('wallet-currency-hint');

  if (titleEl) titleEl.textContent = `Editar cartera: ${wallet.name}`;
  if (btnCancel) btnCancel.classList.remove('hidden');

  form.name.value = wallet.name || '';
  if (currencySelect) {
    currencySelect.value = wallet.currency || 'EUR';
    currencySelect.disabled = true;
  }
  if (currencyHint) currencyHint.classList.remove('hidden');

  form.wallet_type.value = wallet.wallet_type || 'standard';
  form.allocation_type.value = wallet.allocation_type || 'none';

  const fixedInput = document.getElementById('wallet-form-fixed-allocation');
  const percentInput = document.getElementById('wallet-form-percentage-allocation');
  const goalInput = document.getElementById('wallet-form-goal-amount');
  const capCheckbox = document.getElementById('wallet-form-cap-at-goal');

  if (fixedInput) {
    fixedInput.value = wallet.fixed_allocation_minor !== null && wallet.fixed_allocation_minor !== undefined
      ? (wallet.fixed_allocation_minor / 100).toFixed(2).replace('.', ',')
      : '';
  }
  if (percentInput) {
    percentInput.value = wallet.allocation_basis_points !== null && wallet.allocation_basis_points !== undefined
      ? (wallet.allocation_basis_points / 100).toFixed(2).replace('.', ',')
      : '';
  }
  if (goalInput) {
    goalInput.value = wallet.goal_amount_minor !== null && wallet.goal_amount_minor !== undefined
      ? (wallet.goal_amount_minor / 100).toFixed(2).replace('.', ',')
      : '';
  }
  if (capCheckbox) {
    capCheckbox.checked = Boolean(wallet.cap_at_goal);
  }

  const topUpTargetInput = document.getElementById('wallet-form-top-up-target');
  if (topUpTargetInput) {
    topUpTargetInput.value = wallet.top_up_target_minor !== null && wallet.top_up_target_minor !== undefined
      ? (wallet.top_up_target_minor / 100).toFixed(2).replace('.', ',')
      : '';
  }

  updateTopUpSourceOptions(wallet.currency, wallet.top_up_source_wallet_id, wallet.id);

  const extraAllocInput = document.getElementById('wallet-form-extra-allocation');
  if (extraAllocInput) {
    extraAllocInput.value = wallet.extra_allocation_minor !== null && wallet.extra_allocation_minor !== undefined
      ? (wallet.extra_allocation_minor / 100).toFixed(2).replace('.', ',')
      : '';
  }

  const months = Array.isArray(wallet.extra_allocation_months) ? wallet.extra_allocation_months : [];
  const monthCheckboxes = document.querySelectorAll('#wallet-form-extra-months-container input[type="checkbox"]');
  monthCheckboxes.forEach((cb) => {
    cb.checked = months.includes(Number(cb.value));
  });

  const allocSelect = document.getElementById('wallet-form-allocation-type');
  if (allocSelect) {
    allocSelect.dispatchEvent(new Event('change'));
  }

  document.getElementById('card-flowt-wallet-form')?.scrollIntoView({ behavior: 'smooth' });
}

function cancelEditWallet() {
  state.flowt.editingWalletId = null;
  const form = document.getElementById('form-flowt-wallet');
  if (form) {
    form.reset();
    clearFormErrors(form);
  }

  const titleEl = document.getElementById('title-flowt-wallet-form');
  const btnCancel = document.getElementById('btn-cancel-edit-wallet');
  const currencySelect = document.getElementById('wallet-form-currency');
  const currencyHint = document.getElementById('wallet-currency-hint');

  if (titleEl) titleEl.textContent = 'Nueva cartera';
  if (btnCancel) btnCancel.classList.add('hidden');
  if (currencySelect) currencySelect.disabled = false;
  if (currencyHint) currencyHint.classList.add('hidden');

  const topUpTargetInput = document.getElementById('wallet-form-top-up-target');
  if (topUpTargetInput) topUpTargetInput.value = '';
  const extraAllocInput = document.getElementById('wallet-form-extra-allocation');
  if (extraAllocInput) extraAllocInput.value = '';
  const monthCheckboxes = document.querySelectorAll('#wallet-form-extra-months-container input[type="checkbox"]');
  monthCheckboxes.forEach((cb) => {
    cb.checked = false;
  });
  updateTopUpSourceOptions(currencySelect ? currencySelect.value : 'EUR', null, null);

  const allocSelect = document.getElementById('wallet-form-allocation-type');
  if (allocSelect) {
    allocSelect.dispatchEvent(new Event('change'));
  }
}

// -----------------------------------------------------------------------------
// Categorías de Flowt (Fase 7.1)
// -----------------------------------------------------------------------------

async function loadFlowtCategories() {
  const tbodySystem = document.getElementById('tbody-categories-system');
  const tbodyCustom = document.getElementById('tbody-categories-custom');

  if (tbodySystem) {
    clearNode(tbodySystem);
    tbodySystem.appendChild(
      el('tr', { children: [el('td', { attrs: { colspan: '3' }, text: 'Cargando categorías...' })] })
    );
  }
  if (tbodyCustom) {
    clearNode(tbodyCustom);
    tbodyCustom.appendChild(
      el('tr', { children: [el('td', { attrs: { colspan: '3' }, text: 'Cargando categorías...' })] })
    );
  }

  const res = await apiFetch('/api/v1/flowt/categories');

  if (res.status === 403) {
    const msg = 'Tu cuenta no tiene Flowt activado. Actívalo en Mis aplicaciones.';
    if (tbodySystem) {
      clearNode(tbodySystem);
      tbodySystem.appendChild(el('tr', { children: [el('td', { attrs: { colspan: '3' }, className: 'text-warning', text: msg })] }));
    }
    if (tbodyCustom) {
      clearNode(tbodyCustom);
      tbodyCustom.appendChild(el('tr', { children: [el('td', { attrs: { colspan: '3' }, className: 'text-warning', text: msg })] }));
    }
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    if (tbodySystem) {
      clearNode(tbodySystem);
      tbodySystem.appendChild(el('tr', { children: [el('td', { attrs: { colspan: '3' }, className: 'text-danger', text: 'Error al consultar categorías.' })] }));
    }
    if (tbodyCustom) {
      clearNode(tbodyCustom);
      tbodyCustom.appendChild(el('tr', { children: [el('td', { attrs: { colspan: '3' }, className: 'text-danger', text: 'Error al consultar categorías.' })] }));
    }
    return;
  }

  state.flowt.categories = res.data.data;
  renderFlowtCategories(state.flowt.categories);
}

function renderFlowtCategories(categories) {
  const tbodySystem = document.getElementById('tbody-categories-system');
  const tbodyCustom = document.getElementById('tbody-categories-custom');

  if (tbodySystem) clearNode(tbodySystem);
  if (tbodyCustom) clearNode(tbodyCustom);

  const kindLabels = {
    expense: 'Gasto',
    income: 'Ingreso',
    both: 'Ambos',
  };

  const kindBadges = {
    expense: 'expense',
    income: 'income',
    both: 'secondary',
  };

  const systemCats = categories.filter((c) => Boolean(c.is_system));
  const customCats = categories.filter((c) => !c.is_system);

  if (tbodySystem) {
    if (systemCats.length === 0) {
      tbodySystem.appendChild(el('tr', { children: [el('td', { attrs: { colspan: '3' }, text: 'No hay categorías del sistema.' })] }));
    } else {
      systemCats.forEach((cat) => {
        const tr = el('tr', {
          children: [
            el('td', { children: [el('strong', { text: cat.label })] }),
            el('td', { children: [createBadge(kindBadges[cat.kind] || 'outline', kindLabels[cat.kind] || cat.kind)] }),
            el('td', { children: [el('span', { className: 'font-mono text-xs text-muted', text: cat.code || '—' })] }),
          ],
        });
        tbodySystem.appendChild(tr);
      });
    }
  }

  if (tbodyCustom) {
    if (customCats.length === 0) {
      tbodyCustom.appendChild(el('tr', { children: [el('td', { attrs: { colspan: '3' }, text: 'No has creado categorías propias.' })] }));
    } else {
      customCats.forEach((cat) => {
        const tr = el('tr');

        const tdLabel = el('td', { children: [el('strong', { text: cat.label })] });
        const tdKind = el('td', { children: [createBadge(kindBadges[cat.kind] || 'outline', kindLabels[cat.kind] || cat.kind)] });

        const tdActions = el('td', { className: 'text-right' });
        const actionsWrapper = el('div', { className: 'table-actions' });

        const btnRename = el('button', {
          className: 'btn btn-xs btn-outline',
          text: 'Renombrar',
          attrs: { type: 'button' },
        });
        btnRename.addEventListener('click', () => openRenameCategoryModal(cat));
        actionsWrapper.appendChild(btnRename);

        const btnDelete = el('button', {
          className: 'btn btn-xs btn-danger-outline',
          text: 'Eliminar',
          attrs: { type: 'button' },
        });
        btnDelete.addEventListener('click', async () => {
          if (!confirm(`¿Eliminar la categoría "${cat.label}"? Los movimientos que la usan la seguirán mostrando.`)) {
            return;
          }
          const r = await apiFetch(`/api/v1/flowt/categories/${cat.id}`, { method: 'DELETE' });
          if (r.ok) {
            showAlert('info', `Categoría "${cat.label}" eliminada.`);
            await loadFlowtCategories();
          }
        });
        actionsWrapper.appendChild(btnDelete);

        tdActions.appendChild(actionsWrapper);

        tr.appendChild(tdLabel);
        tr.appendChild(tdKind);
        tr.appendChild(tdActions);
        tbodyCustom.appendChild(tr);
      });
    }
  }
}

function setupFlowtCategoryForm() {
  const form = document.getElementById('form-flowt-category');
  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(form);

      const label = form.label.value.trim();
      const kind = form.kind.value;

      const res = await apiFetch('/api/v1/flowt/categories', {
        method: 'POST',
        body: { label, kind },
      });

      if (res.ok) {
        showAlert('success', `Categoría "${label}" creada correctamente.`);
        form.reset();
        await loadFlowtCategories();
      } else if (res.status === 422) {
        setFormErrors(form, res.data?.errors);
      }
    });
  }

  const renameForm = document.getElementById('form-rename-category');
  if (renameForm) {
    renameForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(renameForm);

      const catId = document.getElementById('rename-cat-id')?.value;
      const label = document.getElementById('rename-cat-label')?.value.trim();

      if (!catId || !label) return;

      const res = await apiFetch(`/api/v1/flowt/categories/${catId}`, {
        method: 'PATCH',
        body: { label },
      });

      if (res.ok) {
        showAlert('success', 'Categoría renombrada correctamente.');
        document.getElementById('modal-rename-category')?.classList.add('hidden');
        await loadFlowtCategories();
      } else if (res.status === 422) {
        setFormErrors(renameForm, res.data?.errors);
      }
    });
  }
}

function openRenameCategoryModal(cat) {
  const modal = document.getElementById('modal-rename-category');
  const idInput = document.getElementById('rename-cat-id');
  const labelInput = document.getElementById('rename-cat-label');
  const form = document.getElementById('form-rename-category');

  if (!modal || !idInput || !labelInput) return;

  if (form) clearFormErrors(form);
  idInput.value = cat.id;
  labelInput.value = cat.label;

  modal.classList.remove('hidden');
  labelInput.focus();
}

// -----------------------------------------------------------------------------
// Pantalla Flowt: Movimientos (Fase 7.1)
// -----------------------------------------------------------------------------

async function loadFlowtTransactionsView() {
  await Promise.all([
    (async () => {
      const r = await apiFetch('/api/v1/flowt/wallets?include_inactive=false');
      if (r.ok && Array.isArray(r.data?.data)) {
        state.flowt.wallets = r.data.data;
      }
    })(),
    (async () => {
      const r = await apiFetch('/api/v1/flowt/categories');
      if (r.ok && Array.isArray(r.data?.data)) {
        state.flowt.categories = r.data.data;
      }
    })(),
    (async () => {
      const r = await apiFetch('/api/v1/flowt/subscriptions?status=all');
      if (r.ok) {
        state.flowt.subscriptions = Array.isArray(r.data?.data) ? r.data.data : (Array.isArray(r.data) ? r.data : []);
      }
    })(),
  ]);

  initTransactionFormDropdowns();
  initTransactionFilterDropdowns();
  await loadFlowtTransactions(1);
}

function initTransactionFormDropdowns() {
  const kindSelect = document.getElementById('tx-form-kind');
  const singleWalletSelect = document.getElementById('tx-form-wallet');
  const fromWalletSelect = document.getElementById('tx-form-from-wallet');
  const toWalletSelect = document.getElementById('tx-form-to-wallet');
  const occurredAtInput = document.getElementById('tx-form-occurred-at');

  if (occurredAtInput && !occurredAtInput.value) {
    occurredAtInput.value = toLocalDatetimeInputValue();
  }

  const activeWallets = state.flowt.wallets.filter((w) => w.is_active);

  [singleWalletSelect, fromWalletSelect, toWalletSelect].forEach((sel) => {
    if (!sel) return;
    const currentVal = sel.value;
    clearNode(sel);
    // En ingresos y gastos la cartera es opcional: sin ella, el backend aplica las reglas de aportación
    // (ingreso) o usa la cartera principal (gasto). En transferencias hay que elegir las dos.
    const placeholder = sel === singleWalletSelect
      ? 'Automático: reparto según tus reglas (ingreso) o cartera principal (gasto)'
      : '-- Selecciona una cartera activa --';
    sel.appendChild(el('option', { text: placeholder, attrs: { value: '' } }));
    activeWallets.forEach((w) => {
      const opt = el('option', {
        text: `${w.name} (${formatCurrency(w.balance_minor, w.currency)})`,
        attrs: { value: w.id, 'data-currency': w.currency },
      });
      if (w.id === currentVal) opt.selected = true;
      sel.appendChild(opt);
    });
  });

  updateTransactionCategoryOptions();
  updateTransactionSubscriptionOptions();

  const splitSelects = document.querySelectorAll('#tx-split-rows .split-wallet-select');
  splitSelects.forEach((sel) => {
    const cur = sel.value;
    clearNode(sel);
    sel.appendChild(el('option', { text: '-- Selecciona cartera activa --', attrs: { value: '' } }));
    activeWallets.forEach((w) => {
      const opt = el('option', {
        text: `${w.name} (${formatCurrency(w.balance_minor, w.currency)})`,
        attrs: { value: w.id, 'data-currency': w.currency },
      });
      if (w.id === cur) opt.selected = true;
      sel.appendChild(opt);
    });
  });
}

function updateTransactionCategoryOptions() {
  const kindSelect = document.getElementById('tx-form-kind');
  const catSelect = document.getElementById('tx-form-category');
  if (!kindSelect || !catSelect) return;

  const currentVal = catSelect.value;
  const currentKind = kindSelect.value;

  clearNode(catSelect);
  catSelect.appendChild(el('option', { text: 'Sin categoría', attrs: { value: '' } }));

  const categories = state.flowt.categories || [];
  const filtered = categories.filter((c) => {
    if (currentKind === 'expense') return c.kind === 'expense' || c.kind === 'both';
    if (currentKind === 'income') return c.kind === 'income' || c.kind === 'both';
    return false;
  });

  filtered.forEach((c) => {
    const opt = el('option', {
      text: `${c.label}${c.is_system ? ' (sistema)' : ''}`,
      attrs: { value: c.id },
    });
    if (c.id === currentVal) opt.selected = true;
    catSelect.appendChild(opt);
  });
}

function updateTransactionSubscriptionOptions() {
  const kindSelect = document.getElementById('tx-form-kind');
  const subGroup = document.getElementById('group-tx-subscription');
  const subSelect = document.getElementById('tx-form-subscription');
  if (!kindSelect || !subSelect) return;

  const isExpense = kindSelect.value === 'expense';
  if (subGroup) {
    if (isExpense) subGroup.classList.remove('hidden');
    else subGroup.classList.add('hidden');
  }

  const currentVal = subSelect.value;
  clearNode(subSelect);
  subSelect.appendChild(el('option', { text: 'Ninguna suscripción', attrs: { value: '' } }));

  const subs = state.flowt.subscriptions || [];
  subs.forEach((s) => {
    const opt = el('option', {
      text: s.name,
      attrs: { value: s.id },
    });
    if (s.id === currentVal) opt.selected = true;
    subSelect.appendChild(opt);
  });
}

function initTransactionFilterDropdowns() {
  const walletSelect = document.getElementById('filter-tx-wallet');
  const catSelect = document.getElementById('filter-tx-category');

  if (walletSelect) {
    const currentVal = walletSelect.value;
    clearNode(walletSelect);
    walletSelect.appendChild(el('option', { text: 'Todas las carteras', attrs: { value: '' } }));
    state.flowt.wallets.forEach((w) => {
      const opt = el('option', { text: w.name, attrs: { value: w.id } });
      if (w.id === currentVal) opt.selected = true;
      walletSelect.appendChild(opt);
    });
  }

  if (catSelect) {
    const currentVal = catSelect.value;
    clearNode(catSelect);
    catSelect.appendChild(el('option', { text: 'Todas las categorías', attrs: { value: '' } }));
    catSelect.appendChild(el('option', { text: 'Sin categoría', attrs: { value: 'none' } }));
    state.flowt.categories.forEach((c) => {
      const opt = el('option', { text: c.label, attrs: { value: c.id } });
      if (c.id === currentVal) opt.selected = true;
      catSelect.appendChild(opt);
    });
  }
}

function addSplitRow(walletId = '', amountText = '') {
  const container = document.getElementById('tx-split-rows');
  if (!container) return;

  const row = el('div', { className: 'split-row' });

  // Selector de cartera activa
  const walletGroup = el('div', { className: 'form-group flex-grow' });
  const select = el('select', {
    className: 'form-control form-control-sm split-wallet-select',
    attrs: { 'aria-label': 'Cartera de reparto' },
  });
  select.appendChild(el('option', { text: '-- Selecciona cartera activa --', attrs: { value: '' } }));

  const activeWallets = state.flowt.wallets.filter((w) => w.is_active);
  activeWallets.forEach((w) => {
    const opt = el('option', {
      text: `${w.name} (${formatCurrency(w.balance_minor, w.currency)})`,
      attrs: { value: w.id, 'data-currency': w.currency },
    });
    if (w.id === walletId) opt.selected = true;
    select.appendChild(opt);
  });
  select.addEventListener('change', updateSplitStatus);
  walletGroup.appendChild(select);

  // Input de importe
  const amountGroup = el('div', { className: 'form-group w-140' });
  const input = el('input', {
    className: 'form-control form-control-sm split-amount-input',
    attrs: {
      type: 'text',
      placeholder: '0,00',
      'aria-label': 'Importe para esta cartera',
      value: amountText,
    },
  });
  input.addEventListener('input', updateSplitStatus);
  amountGroup.appendChild(input);

  // Botón eliminar fila
  const btnRemove = el('button', {
    className: 'btn btn-xs btn-danger-outline',
    text: '×',
    attrs: { type: 'button', 'aria-label': 'Eliminar fila de reparto' },
  });
  btnRemove.addEventListener('click', () => {
    row.remove();
    updateSplitStatus();
  });

  row.appendChild(walletGroup);
  row.appendChild(amountGroup);
  row.appendChild(btnRemove);

  container.appendChild(row);
  updateSplitStatus();
}

function updateSplitStatus() {
  const statusEl = document.getElementById('tx-split-status');
  const totalInput = document.getElementById('tx-form-amount');
  const rows = document.querySelectorAll('#tx-split-rows .split-row');

  if (!statusEl) return false;

  const totalRaw = totalInput ? totalInput.value : '';
  const targetParse = parseMoneyToCents(totalRaw, { allowEmpty: true, fieldName: 'importe total' });

  if (!targetParse.valid || targetParse.cents === null) {
    statusEl.textContent = 'Introduce primero un importe total válido para verificar el reparto.';
    statusEl.className = 'split-balance-indicator text-muted';
    return false;
  }

  const targetCents = targetParse.cents;

  let sum = 0;
  let hasEmptyAmount = false;
  let hasInvalidAmount = false;
  const selectedCurrencies = new Set();
  const selectedWallets = new Set();
  let duplicateWallet = false;

  rows.forEach((row) => {
    const sel = row.querySelector('.split-wallet-select');
    const inp = row.querySelector('.split-amount-input');

    if (sel && sel.value) {
      if (selectedWallets.has(sel.value)) duplicateWallet = true;
      selectedWallets.add(sel.value);
      const opt = sel.options[sel.selectedIndex];
      const cur = opt?.getAttribute('data-currency');
      if (cur) selectedCurrencies.add(cur);
    }

    const val = inp ? inp.value.trim() : '';
    if (!val) {
      hasEmptyAmount = true;
    } else {
      const p = parseMoneyToCents(val, { allowEmpty: true, fieldName: 'fila' });
      if (p.valid && p.cents !== null) {
        sum += p.cents;
      } else {
        hasInvalidAmount = true;
      }
    }
  });

  const currency = selectedCurrencies.size > 0 ? Array.from(selectedCurrencies)[0] : 'EUR';

  if (selectedCurrencies.size > 1) {
    statusEl.textContent = 'Error: Todas las carteras del reparto deben tener la misma divisa.';
    statusEl.className = 'split-balance-indicator text-danger';
    return false;
  }

  if (duplicateWallet) {
    statusEl.textContent = 'Error: No puedes seleccionar la misma cartera varias veces en el reparto.';
    statusEl.className = 'split-balance-indicator text-danger';
    return false;
  }

  if (hasInvalidAmount) {
    statusEl.textContent = 'Error: Hay filas con importes no válidos.';
    statusEl.className = 'split-balance-indicator text-danger';
    return false;
  }

  if (sum < targetCents) {
    const diff = targetCents - sum;
    statusEl.textContent = `Faltan ${formatCurrency(diff, currency)} por repartir (${formatCurrency(sum, currency)} de ${formatCurrency(targetCents, currency)}).`;
    statusEl.className = 'split-balance-indicator text-warning';
    return false;
  } else if (sum > targetCents) {
    const diff = sum - targetCents;
    statusEl.textContent = `Sobran ${formatCurrency(diff, currency)} respecto al total (${formatCurrency(sum, currency)} de ${formatCurrency(targetCents, currency)}).`;
    statusEl.className = 'split-balance-indicator text-danger';
    return false;
  } else if (targetCents > 0 && sum === targetCents) {
    statusEl.textContent = `Reparto exacto (${formatCurrency(sum, currency)} cuadra con el total).`;
    statusEl.className = 'split-balance-indicator text-success';
    return true;
  } else {
    statusEl.textContent = 'Introduce los importes de cada cartera.';
    statusEl.className = 'split-balance-indicator text-muted';
    return false;
  }
}

function setupFlowtTransactionForm() {
  const form = document.getElementById('form-flowt-transaction');
  const kindSelect = document.getElementById('tx-form-kind');
  const groupIncomeExpense = document.getElementById('tx-group-income-expense');
  const groupTransfer = document.getElementById('tx-group-transfer');
  const splitCheckbox = document.getElementById('tx-form-split');
  const splitContainer = document.getElementById('tx-split-container');
  const singleWalletGroup = document.getElementById('group-tx-single-wallet');
  const btnAddSplit = document.getElementById('btn-add-split-row');
  const totalAmountInput = document.getElementById('tx-form-amount');

  if (kindSelect) {
    kindSelect.addEventListener('change', () => {
      const k = kindSelect.value;
      if (k === 'transfer') {
        if (groupIncomeExpense) groupIncomeExpense.classList.add('hidden');
        if (groupTransfer) groupTransfer.classList.remove('hidden');
      } else {
        if (groupIncomeExpense) groupIncomeExpense.classList.remove('hidden');
        if (groupTransfer) groupTransfer.classList.add('hidden');
        updateTransactionCategoryOptions();
        updateTransactionSubscriptionOptions();
      }
    });
  }

  if (splitCheckbox) {
    splitCheckbox.addEventListener('change', () => {
      if (splitCheckbox.checked) {
        if (singleWalletGroup) singleWalletGroup.classList.add('hidden');
        if (splitContainer) splitContainer.classList.remove('hidden');
        const rows = document.querySelectorAll('#tx-split-rows .split-row');
        if (rows.length === 0) {
          addSplitRow();
          addSplitRow();
        }
        updateSplitStatus();
      } else {
        if (singleWalletGroup) singleWalletGroup.classList.remove('hidden');
        if (splitContainer) splitContainer.classList.add('hidden');
      }
    });
  }

  if (btnAddSplit) {
    btnAddSplit.addEventListener('click', () => addSplitRow());
  }

  if (totalAmountInput) {
    totalAmountInput.addEventListener('input', () => {
      if (splitCheckbox && splitCheckbox.checked) {
        updateSplitStatus();
      }
    });
  }

  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(form);

      const kind = form.kind.value;
      const concept = form.concept.value.trim();
      const amountVal = form.amount.value.trim();
      const occurredVal = form.occurred_at.value;
      const notes = form.notes.value.trim() || null;

      const pAmount = parseMoneyToCents(amountVal, { fieldName: 'importe total' });
      if (!pAmount.valid) {
        setFormErrors(form, { amount_minor: [pAmount.error] });
        return;
      }
      const amount_minor = pAmount.cents;
      if (amount_minor <= 0) {
        setFormErrors(form, { amount_minor: ['El importe debe ser superior a cero.'] });
        return;
      }

      if (!occurredVal) {
        setFormErrors(form, { occurred_at: ['La fecha y hora son obligatorias.'] });
        return;
      }
      const occurred_at = new Date(occurredVal).toISOString();

      let payload = { kind, concept, amount_minor, occurred_at, notes };

      if (kind === 'transfer') {
        const from_wallet_id = form.from_wallet_id.value;
        const to_wallet_id = form.to_wallet_id.value;

        if (!from_wallet_id) {
          setFormErrors(form, { from_wallet_id: ['Selecciona la cartera de origen.'] });
          return;
        }
        if (!to_wallet_id) {
          setFormErrors(form, { to_wallet_id: ['Selecciona la cartera de destino.'] });
          return;
        }
        if (from_wallet_id === to_wallet_id) {
          setFormErrors(form, { to_wallet_id: ['La cartera de origen y destino deben ser distintas.'] });
          return;
        }

        const fromW = state.flowt.wallets.find((w) => w.id === from_wallet_id);
        const toW = state.flowt.wallets.find((w) => w.id === to_wallet_id);
        if (fromW && toW && fromW.currency !== toW.currency) {
          setFormErrors(form, { to_wallet_id: ['Ambas carteras deben tener la misma divisa para una transferencia.'] });
          return;
        }

        payload.from_wallet_id = from_wallet_id;
        payload.to_wallet_id = to_wallet_id;
      } else {
        const category_id = form.category_id.value || null;
        payload.category_id = category_id;

        if (kind === 'expense') {
          const subscription_id = form.subscription_id?.value || null;
          if (subscription_id) {
            payload.subscription_id = subscription_id;
          }
        }

        const isSplit = Boolean(splitCheckbox && splitCheckbox.checked);
        if (isSplit) {
          const isBalanced = updateSplitStatus();
          if (!isBalanced) {
            showAlert('warning', 'El reparto entre carteras debe cuadrar exactamente con el importe total.');
            return;
          }

          const rows = document.querySelectorAll('#tx-split-rows .split-row');
          if (rows.length === 0) {
            setFormErrors(form, { entries: ['Debes añadir al menos una cartera de reparto.'] });
            return;
          }

          const entries = [];
          const seen = new Set();
          for (const row of rows) {
            const sel = row.querySelector('.split-wallet-select');
            const inp = row.querySelector('.split-amount-input');
            const wId = sel ? sel.value : '';
            if (!wId) {
              setFormErrors(form, { entries: ['Selecciona una cartera en cada fila de reparto.'] });
              return;
            }
            if (seen.has(wId)) {
              setFormErrors(form, { entries: ['No puedes repetir la misma cartera en el reparto.'] });
              return;
            }
            seen.add(wId);

            const rowP = parseMoneyToCents(inp ? inp.value : '', { fieldName: 'fila' });
            if (!rowP.valid || rowP.cents <= 0) {
              setFormErrors(form, { entries: ['Cada fila debe tener un importe mayor que cero.'] });
              return;
            }
            entries.push({ wallet_id: wId, amount_minor: rowP.cents });
          }

          payload.entries = entries;
        } else {
          // Sin cartera elegida no se envía wallet_id: el backend asigna el movimiento automáticamente.
          const wallet_id = form.wallet_id.value;
          if (wallet_id) {
            payload.wallet_id = wallet_id;
          }
        }
      }

      const res = await apiFetch('/api/v1/flowt/transactions', {
        method: 'POST',
        body: payload,
      });

      if (res.ok) {
        showAlert('success', 'Movimiento contabilizado correctamente.');
        form.reset();
        if (groupIncomeExpense) groupIncomeExpense.classList.remove('hidden');
        if (groupTransfer) groupTransfer.classList.add('hidden');
        const occurredInput = document.getElementById('tx-form-occurred-at');
        if (occurredInput) occurredInput.value = toLocalDatetimeInputValue();
        if (splitCheckbox) splitCheckbox.checked = false;
        if (singleWalletGroup) singleWalletGroup.classList.remove('hidden');
        if (splitContainer) splitContainer.classList.add('hidden');
        clearNode(document.getElementById('tx-split-rows'));

        await loadFlowtTransactions(1);
        await loadFlowtWallets();
        initTransactionFormDropdowns();
      } else if (res.status === 422) {
        setFormErrors(form, res.data?.errors);
      }
    });
  }

  // Configurar modal de edición de movimiento
  const editForm = document.getElementById('form-edit-transaction');
  if (editForm) {
    editForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(editForm);

      const txId = document.getElementById('edit-tx-id')?.value;
      const kind = document.getElementById('edit-tx-kind')?.value;
      const concept = editForm.concept.value.trim();
      const occurredVal = editForm.occurred_at.value;
      const notes = editForm.notes.value.trim() || null;

      if (!txId) return;

      if (!occurredVal) {
        setFormErrors(editForm, { occurred_at: ['La fecha y hora son obligatorias.'] });
        return;
      }
      const occurred_at = new Date(occurredVal).toISOString();

      const payload = { concept, occurred_at, notes };
      if (kind !== 'transfer') {
        payload.category_id = editForm.category_id.value || null;
        if (kind === 'expense') {
          payload.subscription_id = editForm.subscription_id?.value || null;
        }
      }
      const res = await apiFetch(`/api/v1/flowt/transactions/${txId}`, {
        method: 'PATCH',
        body: payload,
      });

      if (res.ok) {
        showAlert('success', 'Movimiento actualizado correctamente.');
        document.getElementById('modal-edit-transaction')?.classList.add('hidden');
        await loadFlowtTransactions(state.pagination.transactions.page);
        await loadFlowtWallets();
        initTransactionFormDropdowns();
      } else if (res.status === 409) {
        showAlert('warning', res.data?.message || 'El movimiento está anulado y no se puede modificar.');
      } else if (res.status === 422) {
        setFormErrors(editForm, res.data?.errors);
      }
    });
  }

  // Configurar modal de anular movimiento
  const btnConfirmVoid = document.getElementById('btn-confirm-void-tx');
  if (btnConfirmVoid) {
    btnConfirmVoid.addEventListener('click', async () => {
      const txId = document.getElementById('void-tx-id')?.value;
      if (!txId) return;

      const res = await apiFetch(`/api/v1/flowt/transactions/${txId}/void`, {
        method: 'POST',
      });

      if (res.ok) {
        showAlert('info', 'Movimiento anulado correctamente.');
        document.getElementById('modal-void-transaction')?.classList.add('hidden');
        await loadFlowtTransactions(state.pagination.transactions.page);
        await loadFlowtWallets();
        initTransactionFormDropdowns();
      }
    });
  }
}

async function loadFlowtTransactions(page = 1) {
  state.pagination.transactions.page = page;
  const tbody = document.getElementById('tbody-flowt-transactions');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '8' }, text: 'Cargando movimientos...' })],
    })
  );

  const kind = document.getElementById('filter-tx-kind')?.value || '';
  const status = document.getElementById('filter-tx-status')?.value || 'posted';
  const wallet_id = document.getElementById('filter-tx-wallet')?.value || '';
  const category_id = document.getElementById('filter-tx-category')?.value || '';
  const from = document.getElementById('filter-tx-from')?.value || '';
  const to = document.getElementById('filter-tx-to')?.value || '';
  const search = document.getElementById('filter-tx-search')?.value.trim() || '';

  const params = new URLSearchParams({ page: String(page), per_page: '25' });
  if (kind) params.append('kind', kind);
  if (status) params.append('status', status);
  if (wallet_id) params.append('wallet_id', wallet_id);
  if (category_id) params.append('category_id', category_id);
  if (from) params.append('from', from);
  if (to) params.append('to', to);
  if (search) params.append('search', search);

  const res = await apiFetch(`/api/v1/flowt/transactions?${params.toString()}`);
  clearNode(tbody);

  if (res.status === 403) {
    const msg = 'Tu cuenta no tiene Flowt activado. Actívalo en Mis aplicaciones.';
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '8' }, className: 'text-warning', text: msg })],
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '8' }, className: 'text-danger', text: 'Error al consultar movimientos.' })],
      })
    );
    return;
  }

  const txs = res.data.data;
  const meta = res.data.meta || { current_page: 1, last_page: 1, total: txs.length };
  state.pagination.transactions.lastPage = meta.last_page;

  const pageInfo = document.getElementById('transactions-page-info');
  const prevBtn = document.getElementById('transactions-prev-btn');
  const nextBtn = document.getElementById('transactions-next-btn');

  if (pageInfo) pageInfo.textContent = `Página ${meta.current_page} de ${meta.last_page} (Total: ${meta.total} movimientos)`;
  if (prevBtn) prevBtn.disabled = meta.current_page <= 1;
  if (nextBtn) nextBtn.disabled = meta.current_page >= meta.last_page;

  if (txs.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '8' }, text: 'No se encontraron movimientos con los filtros seleccionados.' })],
      })
    );
    return;
  }

  const kindBadges = {
    income: { type: 'income', label: 'Ingreso' },
    expense: { type: 'expense', label: 'Gasto' },
    transfer: { type: 'transfer', label: 'Transferencia' },
  };

  txs.forEach((tx) => {
    const isVoided = tx.status === 'voided';
    const tr = el('tr', { className: isVoided ? 'tr-voided' : '' });

    // 1. Fecha (en la zona horaria del navegador)
    const tdDate = el('td', { text: formatDate(tx.occurred_at) });

    // 2. Tipo (insignia)
    const kInfo = kindBadges[tx.kind] || { type: 'outline', label: tx.kind };
    const tdKind = el('td', { children: [createBadge(kInfo.type, kInfo.label)] });

    // 3. Concepto
    const tdConcept = el('td', {
      children: [
        el('strong', { text: tx.concept }),
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${tx.id}` }),
        tx.notes ? el('div', { className: 'text-xs text-muted', text: tx.notes }) : null,
      ].filter(Boolean),
    });

    // 4. Categoría
    const catLabel = tx.category ? tx.category.label : 'Sin categoría';
    const tdCatChildren = [
      tx.category
        ? el('span', { text: catLabel })
        : el('span', { className: 'text-muted', text: catLabel }),
    ];
    if (tx.subscription) {
      tdCatChildren.push(
        el('div', { className: 'text-xs text-muted', text: `Suscripción: ${tx.subscription.name}` })
      );
    }
    const tdCat = el('td', { children: tdCatChildren });

    // 5. Importe (verde ingreso, rojo gasto, neutro transferencia)
    let amountText = formatCurrency(tx.amount_minor, tx.currency);
    let amountClass = '';
    if (tx.kind === 'income') {
      amountText = `+${amountText}`;
      amountClass = 'text-success';
    } else if (tx.kind === 'expense') {
      amountText = `-${amountText}`;
      amountClass = 'text-danger';
    }
    const tdAmount = el('td', {
      className: amountClass,
      children: [el('strong', { text: amountText })],
    });
    if (tx.compensated_minor && Number(tx.compensated_minor) > 0) {
      const compStr = `Compensado ${formatCurrency(tx.compensated_minor, tx.currency)} · neto ${formatCurrency(tx.net_amount_minor, tx.currency)}`;
      tdAmount.appendChild(el('div', { className: 'text-xs text-muted', text: compStr }));
    }

    // 6. Carteras afectadas (con signo)
    const tdEntries = el('td');
    const entriesList = el('div', { className: 'text-xs' });
    const entries = Array.isArray(tx.entries) ? tx.entries : [];
    entries.forEach((e) => {
      const isPositive = Number(e.amount_minor) > 0;
      const formattedEntryAmt = formatCurrency(Math.abs(e.amount_minor), tx.currency);
      const signStr = isPositive ? `+${formattedEntryAmt}` : `-${formattedEntryAmt}`;
      const row = el('div', {
        children: [
          el('span', { text: `${e.wallet_name}: ` }),
          el('strong', { className: isPositive ? 'text-success' : 'text-danger', text: signStr }),
        ],
      });
      entriesList.appendChild(row);
    });
    tdEntries.appendChild(entriesList);

    // 7. Estado
    const tdStatus = el('td', {
      children: [createBadge(isVoided ? 'voided' : 'active', isVoided ? 'Anulado' : 'Contabilizado')],
    });

    // 8. Acciones
    const tdActions = el('td', { className: 'text-right' });
    if (isVoided) {
      tdActions.appendChild(el('span', { className: 'text-xs text-muted', text: '—' }));
    } else {
      const actionsWrapper = el('div', { className: 'table-actions' });

      if (tx.kind === 'income' || tx.kind === 'expense') {
        const btnCompensate = el('button', {
          className: 'btn btn-xs btn-outline',
          text: 'Compensar',
          attrs: { type: 'button' },
        });
        btnCompensate.addEventListener('click', () => openCompensateModal(tx));
        actionsWrapper.appendChild(btnCompensate);
      }

      const btnEdit = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Editar',
        attrs: { type: 'button' },
      });
      btnEdit.addEventListener('click', () => openEditTransactionModal(tx));
      actionsWrapper.appendChild(btnEdit);

      const btnVoid = el('button', {
        className: 'btn btn-xs btn-danger-outline',
        text: 'Anular',
        attrs: { type: 'button' },
      });
      btnVoid.addEventListener('click', () => openVoidTransactionModal(tx));
      actionsWrapper.appendChild(btnVoid);

      tdActions.appendChild(actionsWrapper);
    }

    tr.appendChild(tdDate);
    tr.appendChild(tdKind);
    tr.appendChild(tdConcept);
    tr.appendChild(tdCat);
    tr.appendChild(tdAmount);
    tr.appendChild(tdEntries);
    tr.appendChild(tdStatus);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

function openEditTransactionModal(tx) {
  const modal = document.getElementById('modal-edit-transaction');
  const form = document.getElementById('form-edit-transaction');
  const idInput = document.getElementById('edit-tx-id');
  const conceptInput = document.getElementById('edit-tx-concept');
  const catSelect = document.getElementById('edit-tx-category');
  const dateInput = document.getElementById('edit-tx-occurred-at');
  const kindInput = document.getElementById('edit-tx-kind');
  const catGroup = document.getElementById('group-edit-tx-category');
  const notesInput = document.getElementById('edit-tx-notes');

  if (!modal || !form) return;

  clearFormErrors(form);

  if (idInput) idInput.value = tx.id;
  if (kindInput) kindInput.value = tx.kind || '';
  if (conceptInput) conceptInput.value = tx.concept || '';
  if (notesInput) notesInput.value = tx.notes || '';
  if (dateInput) {
    dateInput.value = tx.occurred_at ? toLocalDatetimeInputValue(new Date(tx.occurred_at)) : toLocalDatetimeInputValue();
  }

  if (catGroup) {
    if (tx.kind === 'transfer') {
      catGroup.classList.add('hidden');
    } else {
      catGroup.classList.remove('hidden');
    }
  }

  if (catSelect) {
    const currentVal = tx.category ? tx.category.id : '';
    clearNode(catSelect);
    catSelect.appendChild(el('option', { text: 'Sin categoría', attrs: { value: '' } }));

    const categories = state.flowt.categories || [];
    const filtered = categories.filter((c) => {
      if (tx.kind === 'expense') return c.kind === 'expense' || c.kind === 'both';
      if (tx.kind === 'income') return c.kind === 'income' || c.kind === 'both';
      return false;
    });

    filtered.forEach((c) => {
      const opt = el('option', { text: c.label, attrs: { value: c.id } });
      if (c.id === currentVal) opt.selected = true;
      catSelect.appendChild(opt);
    });
  }

  const subGroup = document.getElementById('group-edit-tx-subscription');
  const subSelect = document.getElementById('edit-tx-subscription');

  if (subGroup) {
    if (tx.kind === 'expense') {
      subGroup.classList.remove('hidden');
    } else {
      subGroup.classList.add('hidden');
    }
  }

  if (subSelect) {
    const currentSubId = tx.subscription ? tx.subscription.id : '';
    clearNode(subSelect);
    subSelect.appendChild(el('option', { text: 'Ninguna suscripción', attrs: { value: '' } }));

    const subs = state.flowt.subscriptions || [];
    subs.forEach((s) => {
      const opt = el('option', { text: s.name, attrs: { value: s.id } });
      if (s.id === currentSubId) opt.selected = true;
      subSelect.appendChild(opt);
    });
  }

  modal.classList.remove('hidden');
}

function openVoidTransactionModal(tx) {
  const modal = document.getElementById('modal-void-transaction');
  const idInput = document.getElementById('void-tx-id');
  const summary = document.getElementById('void-tx-summary');

  if (!modal || !idInput || !summary) return;

  idInput.value = tx.id;
  clearNode(summary);

  const kindLabels = {
    income: 'Ingreso',
    expense: 'Gasto',
    transfer: 'Transferencia',
  };

  const fields = [
    { label: 'Concepto', value: tx.concept },
    { label: 'Tipo', value: kindLabels[tx.kind] || tx.kind },
    { label: 'Importe', value: formatCurrency(tx.amount_minor, tx.currency) },
    { label: 'Fecha', value: formatDate(tx.occurred_at) },
  ];

  fields.forEach((item) => {
    summary.appendChild(
      el('div', {
        className: 'detail-row',
        children: [
          el('div', { className: 'detail-label', text: item.label }),
          el('div', { className: 'detail-value', text: item.value }),
        ],
      })
    );
  });

  modal.classList.remove('hidden');
}

// -----------------------------------------------------------------------------
// Modal de Compensaciones (Fase 7.3)
// -----------------------------------------------------------------------------

let currentCompensatingTx = null;
let currentCompensatingCandidateRows = [];

async function openCompensateModal(tx) {
  currentCompensatingTx = tx;
  currentCompensatingCandidateRows = [];

  const modal = document.getElementById('modal-compensate-transaction');
  const baseSummary = document.getElementById('compensate-base-summary');
  const currentList = document.getElementById('compensate-current-list');
  const candContainer = document.getElementById('compensate-candidates-container');
  const errorEl = document.getElementById('compensate-modal-error');

  if (!modal || !baseSummary || !currentList || !candContainer) return;

  if (errorEl) errorEl.textContent = '';

  // 1. Movimiento base
  clearNode(baseSummary);
  const kindLabels = {
    income: 'Ingreso',
    expense: 'Gasto',
    transfer: 'Transferencia',
  };
  const baseFields = [
    { label: 'Concepto', value: tx.concept },
    { label: 'Tipo', value: kindLabels[tx.kind] || tx.kind },
    { label: 'Importe', value: formatCurrency(tx.amount_minor, tx.currency) },
    { label: 'Disponible', value: formatCurrency(tx.net_amount_minor, tx.currency), isBold: true },
  ];
  baseFields.forEach((item) => {
    baseSummary.appendChild(
      el('div', {
        className: 'detail-row',
        children: [
          el('div', { className: 'detail-label', text: item.label }),
          el('div', {
            className: 'detail-value',
            children: item.isBold
              ? [el('strong', { className: 'text-success', text: item.value })]
              : [el('span', { text: item.value })],
          }),
        ],
      })
    );
  });

  // 2. Compensaciones actuales
  clearNode(currentList);
  const compensations = Array.isArray(tx.compensations) ? tx.compensations : [];
  if (compensations.length === 0) {
    currentList.appendChild(el('p', { className: 'text-xs text-muted', text: 'No tiene compensaciones aplicadas.' }));
  } else {
    const compTable = el('table', { className: 'table' });
    const compThead = el('thead', {
      children: [
        el('tr', {
          children: [
            el('th', { text: 'Movimiento' }),
            el('th', { text: 'Importe compensado' }),
            el('th', { className: 'text-right', text: 'Acción' }),
          ],
        }),
      ],
    });
    const compTbody = el('tbody');
    compensations.forEach((c) => {
      const tr = el('tr');
      const tdConcept = el('td', {
        children: [
          el('strong', { text: c.concept }),
          el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${c.transaction_id}` }),
        ],
      });
      const tdAmount = el('td', {
        children: [el('strong', { text: formatCurrency(c.amount_minor, tx.currency) })],
      });
      const tdAction = el('td', { className: 'text-right' });
      const btnRemove = el('button', {
        className: 'btn btn-xs btn-danger-outline',
        text: 'Quitar',
        attrs: { type: 'button' },
      });
      btnRemove.addEventListener('click', async () => {
        if (!confirm(`¿Quitar la compensación con "${c.concept}"?`)) return;
        const res = await apiFetch(`/api/v1/flowt/transactions/${tx.id}/compensations/${c.transaction_id}`, {
          method: 'DELETE',
        });
        if (res.ok) {
          showAlert('info', 'Compensación eliminada.');
          const updatedTx = res.data?.data || res.data;
          await loadFlowtTransactions(state.pagination.transactions.page);
          await loadFlowtWallets();
          openCompensateModal(updatedTx);
        }
      });
      tdAction.appendChild(btnRemove);
      tr.appendChild(tdConcept);
      tr.appendChild(tdAmount);
      tr.appendChild(tdAction);
      compTbody.appendChild(tr);
    });
    compTable.appendChild(compThead);
    compTable.appendChild(compTbody);

    const compWrapper = el('div', { className: 'table-responsive' });
    compWrapper.appendChild(compTable);
    currentList.appendChild(compWrapper);
  }

  // 3. Movimientos candidatos
  clearNode(candContainer);
  candContainer.appendChild(el('p', { className: 'text-xs text-muted', text: 'Cargando movimientos candidatos...' }));

  modal.classList.remove('hidden');

  const candRes = await apiFetch(`/api/v1/flowt/transactions?compensable_with=${tx.id}&per_page=50`);
  clearNode(candContainer);

  if (!candRes.ok || !Array.isArray(candRes.data?.data)) {
    candContainer.appendChild(el('p', { className: 'text-xs text-danger', text: 'Error al consultar movimientos candidatos.' }));
    return;
  }

  const candidates = candRes.data.data;
  if (candidates.length === 0) {
    candContainer.appendChild(el('p', { className: 'text-xs text-muted', text: 'No hay movimientos candidatos disponibles para compensar.' }));
    return;
  }

  const candTable = el('table', { className: 'table' });
  const candThead = el('thead', {
    children: [
      el('tr', {
        children: [
          el('th', { text: 'Fecha' }),
          el('th', { text: 'Concepto' }),
          el('th', { text: 'Disponible' }),
          el('th', { text: 'Importe' }),
          el('th', { className: 'text-right', text: 'Acción' }),
        ],
      }),
    ],
  });
  const candTbody = el('tbody');

  candidates.forEach((cand) => {
    const tr = el('tr');
    const tdDate = el('td', { text: formatDate(cand.occurred_at) });
    const tdConcept = el('td', {
      children: [
        el('strong', { text: cand.concept }),
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${cand.id}` }),
      ],
    });
    const tdDisp = el('td', {
      children: [el('strong', { text: formatCurrency(cand.net_amount_minor, cand.currency) })],
    });

    const tdInput = el('td');
    const inputAmount = el('input', {
      className: 'form-control form-control-sm w-140',
      attrs: {
        type: 'text',
        placeholder: '0,00',
        'aria-label': `Importe a compensar para ${cand.concept}`,
      },
    });
    tdInput.appendChild(inputAmount);

    const tdAction = el('td', { className: 'text-right' });
    const btnFill = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Rellenar',
      attrs: { type: 'button' },
    });

    const rowObj = { cand, input: inputAmount };
    currentCompensatingCandidateRows.push(rowObj);

    btnFill.addEventListener('click', () => {
      let otherAllocatedCents = 0;
      currentCompensatingCandidateRows.forEach((r) => {
        if (r.cand.id !== cand.id) {
          const val = r.input.value.trim();
          if (val) {
            const p = parseMoneyToCents(val, { allowEmpty: true, fieldName: 'importe' });
            if (p.valid && p.cents > 0) {
              otherAllocatedCents += p.cents;
            }
          }
        }
      });

      const remainingBaseCents = Math.max(0, currentCompensatingTx.net_amount_minor - otherAllocatedCents);
      const fillCents = Math.min(cand.net_amount_minor, remainingBaseCents);
      inputAmount.value = (fillCents / 100).toFixed(2).replace('.', ',');
      if (errorEl) errorEl.textContent = '';
    });

    inputAmount.addEventListener('input', () => {
      if (errorEl) errorEl.textContent = '';
    });

    tdAction.appendChild(btnFill);

    tr.appendChild(tdDate);
    tr.appendChild(tdConcept);
    tr.appendChild(tdDisp);
    tr.appendChild(tdInput);
    tr.appendChild(tdAction);
    candTbody.appendChild(tr);
  });

  candTable.appendChild(candThead);
  candTable.appendChild(candTbody);

  const candWrapper = el('div', { className: 'table-responsive' });
  candWrapper.appendChild(candTable);
  candContainer.appendChild(candWrapper);
}

function setupCompensateModalEvents() {
  const btnSubmit = document.getElementById('btn-submit-compensate');
  if (!btnSubmit) return;

  btnSubmit.addEventListener('click', async () => {
    const errorEl = document.getElementById('compensate-modal-error');
    if (errorEl) errorEl.textContent = '';

    if (!currentCompensatingTx) return;

    const allocations = [];
    let totalAllocatedCents = 0;

    for (const r of currentCompensatingCandidateRows) {
      const val = r.input.value.trim();
      if (!val) continue;

      const pRes = parseMoneyToCents(val, { allowEmpty: false, fieldName: 'importe' });
      if (!pRes.valid || pRes.cents <= 0) {
        if (errorEl) {
          errorEl.textContent = `El importe para "${r.cand.concept}" no es válido o debe ser mayor que cero.`;
        }
        return;
      }

      const cents = pRes.cents;
      if (cents > r.cand.net_amount_minor) {
        const enteredFmt = formatCurrency(cents, currentCompensatingTx.currency);
        const dispFmt = formatCurrency(r.cand.net_amount_minor, r.cand.currency);
        if (errorEl) {
          errorEl.textContent = `El importe para "${r.cand.concept}" (${enteredFmt}) supera su disponible (${dispFmt}).`;
        }
        return;
      }

      totalAllocatedCents += cents;
      allocations.push({
        transaction_id: r.cand.id,
        amount_minor: cents,
      });
    }

    if (allocations.length === 0) {
      if (errorEl) {
        errorEl.textContent = 'Introduce un importe en al menos un movimiento candidato para compensar.';
      }
      return;
    }

    if (totalAllocatedCents > currentCompensatingTx.net_amount_minor) {
      const totalFmt = formatCurrency(totalAllocatedCents, currentCompensatingTx.currency);
      const baseDispFmt = formatCurrency(currentCompensatingTx.net_amount_minor, currentCompensatingTx.currency);
      if (errorEl) {
        errorEl.textContent = `La suma de las compensaciones (${totalFmt}) supera el disponible del movimiento base (${baseDispFmt}).`;
      }
      return;
    }

    const res = await apiFetch(`/api/v1/flowt/transactions/${currentCompensatingTx.id}/compensations`, {
      method: 'POST',
      body: { allocations },
    });

    if (res.ok) {
      showAlert('success', 'Compensación guardada correctamente.');
      const updatedTx = res.data?.data || res.data;
      await loadFlowtTransactions(state.pagination.transactions.page);
      await loadFlowtWallets();
      openCompensateModal(updatedTx);
    } else if (res.status === 422) {
      const errorMsg = res.data?.message || (res.data?.errors ? Object.values(res.data.errors).flat().join(' ') : 'Error de validación al guardar la compensación.');
      if (errorEl) errorEl.textContent = errorMsg;
    }
  });
}

// -----------------------------------------------------------------------------
// Flowt: Suscripciones
// -----------------------------------------------------------------------------

async function loadFlowtSubscriptionsView() {
  await loadFlowtWallets();
  if (!state.flowt.settings) {
    await loadFlowtSettings();
  }

  const currencySelect = document.getElementById('sub-form-currency');
  if (currencySelect && !state.flowt.editingSubscriptionId && state.flowt.settings?.base_currency) {
    currencySelect.value = state.flowt.settings.base_currency;
  }
  updateSubscriptionWalletOptions(currencySelect?.value || 'EUR');

  const statusFilter = document.getElementById('filter-sub-status')?.value || 'all';
  await loadFlowtSubscriptions(statusFilter);
  await loadFlowtUpcomingCharges(state.flowt.upcomingDays || 30);
}

async function loadFlowtSubscriptions(status = 'all') {
  const res = await apiFetch(`/api/v1/flowt/subscriptions?status=${encodeURIComponent(status)}`);
  if (res.status === 403) {
    const msg = 'Tu cuenta no tiene Flowt activado. Actívalo en Mis aplicaciones.';
    const tbody = document.getElementById('tbody-flowt-subscriptions');
    if (tbody) {
      clearNode(tbody);
      tbody.appendChild(
        el('tr', {
          children: [el('td', { attrs: { colspan: '11' }, className: 'text-warning', text: msg })],
        })
      );
    }
    return;
  }
  if (!res.ok) {
    showAlert('danger', 'Error al cargar suscripciones.');
    return;
  }

  const subs = Array.isArray(res.data?.data) ? res.data.data : (Array.isArray(res.data) ? res.data : []);
  const meta = res.data?.meta || {};
  state.flowt.subscriptions = subs;

  renderFlowtSubscriptionsSummary(meta);
  renderFlowtSubscriptionsTable(subs);
}

function renderFlowtSubscriptionsSummary(meta) {
  const monthlyEl = document.getElementById('sub-stat-monthly');
  const yearlyEl = document.getElementById('sub-stat-yearly');
  const countEl = document.getElementById('sub-stat-count');
  const baseCurrency = state.flowt.settings?.base_currency || 'EUR';

  if (monthlyEl) {
    monthlyEl.textContent = meta?.monthly_total_minor != null
      ? formatCurrency(meta.monthly_total_minor, baseCurrency)
      : '—';
  }
  if (yearlyEl) {
    yearlyEl.textContent = meta?.yearly_total_minor != null
      ? formatCurrency(meta.yearly_total_minor, baseCurrency)
      : '—';
  }
  if (countEl) {
    countEl.textContent = meta?.count_active != null
      ? String(meta.count_active)
      : '—';
  }
}

function renderFlowtSubscriptionsTable(subscriptions) {
  const tbody = document.getElementById('tbody-flowt-subscriptions');
  if (!tbody) return;
  clearNode(tbody);

  if (!subscriptions || subscriptions.length === 0) {
    renderEmptyRow(tbody, 11, 'No hay suscripciones registradas.');
    return;
  }

  const categoryLabels = {
    streaming: 'Streaming',
    musica: 'Música',
    software: 'Software',
    gaming: 'Gaming',
    fitness: 'Fitness',
    noticias: 'Noticias',
    otros: 'Otros',
  };

  const frequencyLabels = {
    monthly: 'Mensual',
    quarterly: 'Trimestral',
    semiannual: 'Semestral',
    annual: 'Anual',
  };

  subscriptions.forEach((sub) => {
    const tr = el('tr');

    // 1. Color (punto del color de la suscripción)
    const dot = el('span', { className: 'sub-color-dot' });
    if (isValidHexColor(sub.color)) {
      dot.style.backgroundColor = sub.color.toLowerCase();
    }
    const tdColor = el('td', { children: [dot] });

    // 2. Nombre
    const tdName = el('td', { children: [el('strong', { text: sub.name })] });

    // 3. Categoría
    const catText = categoryLabels[sub.category] || sub.category || '—';
    const tdCategory = el('td', { text: catText });

    // 4. Importe total
    const tdTotalAmount = el('td', { text: formatCurrency(sub.total_amount_minor, sub.currency) });

    // 5. Tu parte (si se comparte)
    const isShared = sub.user_amount_minor != null;
    const tdUserAmount = el('td', {
      text: isShared ? formatCurrency(sub.user_amount_minor, sub.currency) : '—',
      className: isShared ? '' : 'text-muted',
    });

    // 6. Frecuencia
    const freqText = frequencyLabels[sub.frequency] || sub.frequency || '—';
    const tdFrequency = el('td', { text: freqText });

    // 7. Equivalente mensual
    const tdMonthlyEq = el('td', { text: formatCurrency(sub.monthly_equivalent_minor, sub.currency) });

    // 8. Próximo cobro
    const tdNextCharge = el('td', {
      text: sub.next_charge_date ? formatYmdDate(sub.next_charge_date) : '—',
      className: sub.next_charge_date ? '' : 'text-muted',
    });

    // 9. Cartera
    const tdWallet = el('td', {
      text: sub.wallet_name || 'Automática',
      className: sub.wallet_name ? '' : 'text-muted',
    });

    // 10. Estado: Activa, Inactiva, o "Baja el {fecha}" si tiene baja programada
    let statusBadge;
    if (sub.cancel_effective_date) {
      statusBadge = createBadge('warning', `Baja el ${formatYmdDate(sub.cancel_effective_date)}`);
    } else if (sub.is_active) {
      statusBadge = createBadge('active', 'Activa');
    } else {
      statusBadge = createBadge('disabled', 'Inactiva');
    }
    const tdStatus = el('td', { children: [statusBadge] });

    // 11. Acciones: "Editar", "Programar baja" / "Quitar baja", "Eliminar"
    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    const btnEdit = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Editar',
      attrs: { type: 'button' },
    });
    btnEdit.addEventListener('click', () => startEditSubscription(sub));
    actionsWrapper.appendChild(btnEdit);

    if (sub.cancel_effective_date) {
      const btnRemoveCancel = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Quitar baja',
        attrs: { type: 'button' },
      });
      btnRemoveCancel.addEventListener('click', async () => {
        if (!confirm(`¿Deseas quitar la baja programada de la suscripción "${sub.name}"?`)) {
          return;
        }
        await handleUpdateCancelEffectiveDate(sub.id, null);
      });
      actionsWrapper.appendChild(btnRemoveCancel);
    } else {
      const btnScheduleCancel = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Programar baja',
        attrs: { type: 'button' },
      });
      btnScheduleCancel.addEventListener('click', () => openCancelSubscriptionModal(sub));
      actionsWrapper.appendChild(btnScheduleCancel);
    }

    const btnDelete = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Eliminar',
      attrs: { type: 'button' },
    });
    btnDelete.addEventListener('click', async () => {
      if (!confirm(`¿Seguro que deseas eliminar la suscripción "${sub.name}"?`)) {
        return;
      }
      await handleDeleteSubscription(sub.id);
    });
    actionsWrapper.appendChild(btnDelete);

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdColor);
    tr.appendChild(tdName);
    tr.appendChild(tdCategory);
    tr.appendChild(tdTotalAmount);
    tr.appendChild(tdUserAmount);
    tr.appendChild(tdFrequency);
    tr.appendChild(tdMonthlyEq);
    tr.appendChild(tdNextCharge);
    tr.appendChild(tdWallet);
    tr.appendChild(tdStatus);
    tr.appendChild(tdActions);

    tbody.appendChild(tr);
  });
}

function updateSubscriptionWalletOptions(selectedCurrency, currentWalletId = '') {
  const walletSelect = document.getElementById('sub-form-wallet');
  if (!walletSelect) return;
  clearNode(walletSelect);

  const defaultOpt = el('option', {
    text: 'Automática (cartera de suscripciones)',
    attrs: { value: '' },
  });
  walletSelect.appendChild(defaultOpt);

  const wallets = state.flowt.wallets || [];
  wallets
    .filter((w) => w.currency === selectedCurrency && w.is_active !== false)
    .forEach((w) => {
      const opt = el('option', { text: `${w.name} (${w.currency})`, attrs: { value: w.id } });
      if (w.id === currentWalletId) opt.selected = true;
      walletSelect.appendChild(opt);
    });
}

function startEditSubscription(sub) {
  state.flowt.editingSubscriptionId = sub.id;

  const titleEl = document.getElementById('title-flowt-subscription-form');
  const descEl = document.getElementById('desc-flowt-subscription-form');
  const cancelBtn = document.getElementById('btn-cancel-edit-subscription');
  const form = document.getElementById('form-flowt-subscription');

  if (titleEl) titleEl.textContent = 'Editar suscripción';
  if (descEl) descEl.textContent = 'Modificando suscripción existente.';
  if (cancelBtn) cancelBtn.classList.remove('hidden');

  const idInput = document.getElementById('sub-form-id');
  const nameInput = document.getElementById('sub-form-name');
  const totalAmountInput = document.getElementById('sub-form-total-amount');
  const currencySelect = document.getElementById('sub-form-currency');
  const currencyHint = document.getElementById('sub-currency-hint');
  const sharedCheckbox = document.getElementById('sub-form-shared');
  const userAmountGroup = document.getElementById('group-sub-user-amount');
  const userAmountInput = document.getElementById('sub-form-user-amount');
  const frequencySelect = document.getElementById('sub-form-frequency');
  const startDateInput = document.getElementById('sub-form-start-date');
  const paymentDayInput = document.getElementById('sub-form-payment-day');
  const categorySelect = document.getElementById('sub-form-category');
  const colorInput = document.getElementById('sub-form-color');
  const isActiveCheckbox = document.getElementById('sub-form-is-active');

  if (idInput) idInput.value = sub.id;
  if (nameInput) nameInput.value = sub.name || '';
  if (totalAmountInput) {
    totalAmountInput.value = (Number(sub.total_amount_minor) / 100).toFixed(2).replace('.', ',');
  }
  if (currencySelect) {
    currencySelect.value = sub.currency || 'EUR';
    currencySelect.disabled = true;
  }
  if (currencyHint) currencyHint.classList.remove('hidden');

  const isShared = sub.user_amount_minor != null;
  if (sharedCheckbox) sharedCheckbox.checked = isShared;
  if (userAmountGroup) {
    if (isShared) {
      userAmountGroup.classList.remove('hidden');
    } else {
      userAmountGroup.classList.add('hidden');
    }
  }
  if (userAmountInput) {
    userAmountInput.value = isShared
      ? (Number(sub.user_amount_minor) / 100).toFixed(2).replace('.', ',')
      : '';
  }

  if (frequencySelect) frequencySelect.value = sub.frequency || 'monthly';
  if (startDateInput) startDateInput.value = sub.start_date || '';
  if (paymentDayInput) paymentDayInput.value = sub.payment_day != null ? sub.payment_day : 1;
  if (categorySelect) categorySelect.value = sub.category || 'streaming';
  if (colorInput) {
    colorInput.value = isValidHexColor(sub.color) ? sub.color.toLowerCase() : '#8b5cf6';
  }

  updateSubscriptionWalletOptions(sub.currency || 'EUR', sub.wallet_id || '');

  if (isActiveCheckbox) isActiveCheckbox.checked = sub.is_active !== false;

  if (form) clearFormErrors(form);

  form?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function cancelEditSubscription() {
  state.flowt.editingSubscriptionId = null;

  const titleEl = document.getElementById('title-flowt-subscription-form');
  const descEl = document.getElementById('desc-flowt-subscription-form');
  const cancelBtn = document.getElementById('btn-cancel-edit-subscription');
  const form = document.getElementById('form-flowt-subscription');

  if (titleEl) titleEl.textContent = 'Nueva suscripción';
  if (descEl) descEl.textContent = 'Alta o modificación de suscripciones de la cuenta.';
  if (cancelBtn) cancelBtn.classList.add('hidden');

  if (form) {
    form.reset();
    clearFormErrors(form);
  }

  const idInput = document.getElementById('sub-form-id');
  if (idInput) idInput.value = '';

  const currencySelect = document.getElementById('sub-form-currency');
  const currencyHint = document.getElementById('sub-currency-hint');
  if (currencySelect) {
    currencySelect.disabled = false;
    if (state.flowt.settings?.base_currency) {
      currencySelect.value = state.flowt.settings.base_currency;
    }
  }
  if (currencyHint) currencyHint.classList.add('hidden');

  const userAmountGroup = document.getElementById('group-sub-user-amount');
  if (userAmountGroup) userAmountGroup.classList.add('hidden');

  const colorInput = document.getElementById('sub-form-color');
  if (colorInput) colorInput.value = '#8b5cf6';

  const isActiveCheckbox = document.getElementById('sub-form-is-active');
  if (isActiveCheckbox) isActiveCheckbox.checked = true;

  updateSubscriptionWalletOptions(currencySelect?.value || 'EUR');
}

function setupFlowtSubscriptionForm() {
  const form = document.getElementById('form-flowt-subscription');
  if (!form) return;

  const sharedCheckbox = document.getElementById('sub-form-shared');
  const userAmountGroup = document.getElementById('group-sub-user-amount');
  const userAmountInput = document.getElementById('sub-form-user-amount');
  const currencySelect = document.getElementById('sub-form-currency');
  const cancelEditBtn = document.getElementById('btn-cancel-edit-subscription');

  if (sharedCheckbox && userAmountGroup) {
    sharedCheckbox.addEventListener('change', () => {
      if (sharedCheckbox.checked) {
        userAmountGroup.classList.remove('hidden');
      } else {
        userAmountGroup.classList.add('hidden');
        if (userAmountInput) userAmountInput.value = '';
      }
    });
  }

  if (currencySelect) {
    currencySelect.addEventListener('change', () => {
      updateSubscriptionWalletOptions(currencySelect.value);
    });
  }

    if (cancelEditBtn) {
    cancelEditBtn.addEventListener('click', cancelEditSubscription);
  }

  const startDateInput = document.getElementById('sub-form-start-date');
  const paymentDayInput = document.getElementById('sub-form-payment-day');
  if (startDateInput && paymentDayInput) {
    startDateInput.addEventListener('change', () => {
      if (!state.flowt.editingSubscriptionId && startDateInput.value) {
        const parts = startDateInput.value.split('-');
        if (parts.length === 3) {
          const day = parseInt(parts[2], 10);
          if (!isNaN(day) && day >= 1 && day <= 31) {
            paymentDayInput.value = day;
          }
        }
      }
    });
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearFormErrors(form);

    const isEditing = Boolean(state.flowt.editingSubscriptionId);
    const subId = state.flowt.editingSubscriptionId;

    const name = document.getElementById('sub-form-name')?.value.trim();
    const totalAmountStr = document.getElementById('sub-form-total-amount')?.value.trim();
    const parsedTotal = parseMoneyToCents(totalAmountStr, { fieldName: 'importe total' });

    if (!parsedTotal.valid) {
      setFormErrors(form, { total_amount_minor: [parsedTotal.error] });
      return;
    }
    const total_amount_minor = parsedTotal.cents;

    const isShared = Boolean(document.getElementById('sub-form-shared')?.checked);
    let user_amount_minor = null;
    if (isShared) {
      const userAmountStr = document.getElementById('sub-form-user-amount')?.value.trim();
      const parsedUser = parseMoneyToCents(userAmountStr, { fieldName: 'tu parte' });
      if (!parsedUser.valid) {
        setFormErrors(form, { user_amount_minor: [parsedUser.error] });
        return;
      }
      user_amount_minor = parsedUser.cents;
      if (user_amount_minor > total_amount_minor) {
        setFormErrors(form, { user_amount_minor: ['Tu parte no puede ser superior al importe total.'] });
        return;
      }
    }

    const frequency = document.getElementById('sub-form-frequency')?.value;
    const startDateVal = document.getElementById('sub-form-start-date')?.value.trim();
    const paymentDayVal = parseInt(document.getElementById('sub-form-payment-day')?.value, 10);
    const category = document.getElementById('sub-form-category')?.value;
    const rawColor = document.getElementById('sub-form-color')?.value.trim();
    const color = isValidHexColor(rawColor) ? rawColor.toLowerCase() : '#8b5cf6';
    const walletVal = document.getElementById('sub-form-wallet')?.value;
    const is_active = Boolean(document.getElementById('sub-form-is-active')?.checked);

    const payload = {
      name,
      total_amount_minor,
      user_amount_minor: isShared ? user_amount_minor : null,
      frequency,
      payment_day: isNaN(paymentDayVal) ? 1 : paymentDayVal,
      category,
      color,
      is_active,
    };

    if (walletVal) {
      payload.wallet_id = walletVal;
    } else if (isEditing) {
      payload.wallet_id = null;
    }

    if (startDateVal) {
      payload.start_date = startDateVal;
    }

    if (!isEditing) {
      payload.currency = document.getElementById('sub-form-currency')?.value || 'EUR';
    }

    const endpoint = isEditing
      ? `/api/v1/flowt/subscriptions/${subId}`
      : '/api/v1/flowt/subscriptions';
    const method = isEditing ? 'PATCH' : 'POST';

    const res = await apiFetch(endpoint, {
      method,
      body: payload,
    });

    if (res.ok) {
      showAlert('success', isEditing ? 'Suscripción actualizada correctamente.' : 'Suscripción creada correctamente.');
      cancelEditSubscription();
      const statusFilter = document.getElementById('filter-sub-status')?.value || 'all';
      await loadFlowtSubscriptions(statusFilter);
      await loadFlowtUpcomingCharges(state.flowt.upcomingDays || 30);
      await loadFlowtWallets();
    } else if (res.status === 422) {
      setFormErrors(form, res.data?.errors);
    } else if (res.status === 403) {
      showAlert('warning', 'Flowt no está activo en esta cuenta.');
    } else {
      showAlert('danger', res.data?.message || 'Error al guardar la suscripción.');
    }
  });
}

function openCancelSubscriptionModal(sub) {
  const modal = document.getElementById('modal-cancel-subscription');
  const idInput = document.getElementById('cancel-sub-id');
  const dateInput = document.getElementById('cancel-sub-date');
  const descEl = document.getElementById('cancel-sub-description');
  const form = document.getElementById('form-cancel-subscription');

  if (!modal || !idInput || !dateInput) return;

  if (form) clearFormErrors(form);
  idInput.value = sub.id;
  dateInput.value = '';
  if (descEl) {
    descEl.textContent = `Indica la fecha efectiva a partir de la cual se dará de baja la suscripción "${sub.name}". Hasta esa fecha seguirá activa.`;
  }

  modal.classList.remove('hidden');
}

function setupCancelSubscriptionModal() {
  const form = document.getElementById('form-cancel-subscription');
  if (!form) return;

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearFormErrors(form);

    const subId = document.getElementById('cancel-sub-id')?.value;
    const cancelDate = document.getElementById('cancel-sub-date')?.value;

    if (!subId || !cancelDate) {
      setFormErrors(form, { cancel_effective_date: ['Selecciona una fecha válida de baja.'] });
      return;
    }

    const ok = await handleUpdateCancelEffectiveDate(subId, cancelDate);
    if (ok) {
      document.getElementById('modal-cancel-subscription')?.classList.add('hidden');
    }
  });
}

async function handleUpdateCancelEffectiveDate(subId, cancelEffectiveDate) {
  const res = await apiFetch(`/api/v1/flowt/subscriptions/${subId}`, {
    method: 'PATCH',
    body: { cancel_effective_date: cancelEffectiveDate },
  });

  if (res.ok) {
    showAlert('success', cancelEffectiveDate ? 'Baja programada correctamente.' : 'Baja programada retirada.');
    const statusFilter = document.getElementById('filter-sub-status')?.value || 'all';
    await loadFlowtSubscriptions(statusFilter);
    await loadFlowtUpcomingCharges(state.flowt.upcomingDays || 30);
    await loadFlowtWallets();
    return true;
  } else if (res.status === 422) {
    showAlert('danger', res.data?.message || 'Error al actualizar la baja de la suscripción.');
    return false;
  } else {
    showAlert('danger', res.data?.message || 'Error al procesar la solicitud.');
    return false;
  }
}

async function handleDeleteSubscription(subId) {
  const res = await apiFetch(`/api/v1/flowt/subscriptions/${subId}`, {
    method: 'DELETE',
  });

  if (res.ok) {
    showAlert('success', 'Suscripción eliminada correctamente.');
    if (state.flowt.editingSubscriptionId === subId) {
      cancelEditSubscription();
    }
    const statusFilter = document.getElementById('filter-sub-status')?.value || 'all';
    await loadFlowtSubscriptions(statusFilter);
    await loadFlowtUpcomingCharges(state.flowt.upcomingDays || 30);
    await loadFlowtWallets();
  } else {
    showAlert('danger', res.data?.message || 'Error al eliminar la suscripción.');
  }
}

async function loadFlowtUpcomingCharges(days = 30) {
  state.flowt.upcomingDays = days;

  document.querySelectorAll('.sub-upcoming-days-btn').forEach((btn) => {
    const d = parseInt(btn.getAttribute('data-days'), 10);
    if (d === days) {
      btn.classList.add('btn-primary');
      btn.classList.remove('btn-outline');
    } else {
      btn.classList.remove('btn-primary');
      btn.classList.add('btn-outline');
    }
  });

  const res = await apiFetch(`/api/v1/flowt/subscriptions/upcoming?days=${days}`);
  const tbody = document.getElementById('tbody-flowt-upcoming-charges');
  if (!tbody) return;
  clearNode(tbody);

  if (res.status === 403) {
    renderEmptyRow(tbody, 3, 'Tu cuenta no tiene Flowt activado. Actívalo en Mis aplicaciones.');
    return;
  }

  if (!res.ok) {
    renderEmptyRow(tbody, 3, 'Error al cargar próximos cobros.');
    return;
  }

  const items = Array.isArray(res.data?.data) ? res.data.data : (Array.isArray(res.data) ? res.data : []);
  if (items.length === 0) {
    renderEmptyRow(tbody, 3, `No hay cobros previstos en los próximos ${days} días.`);
    return;
  }

  items.forEach((item) => {
    const tr = el('tr');

    const tdDate = el('td', { text: formatYmdDate(item.date) });

    const tdNameChildren = [];
    const sub = state.flowt.subscriptions.find((s) => s.id === item.subscription_id);
    const colorHex = isValidHexColor(item.color) ? item.color : (sub && isValidHexColor(sub.color) ? sub.color : null);
    if (colorHex) {
      const dot = el('span', { className: 'sub-color-dot' });
      dot.style.backgroundColor = colorHex.toLowerCase();
      tdNameChildren.push(dot);
    }
    tdNameChildren.push(el('strong', { text: item.name || item.subscription_name || '—' }));
    const tdName = el('td', { children: tdNameChildren });

    const chargeAmount = item.user_amount_minor != null ? item.user_amount_minor : item.amount_minor;
    const tdAmount = el('td', { text: formatCurrency(chargeAmount, item.currency) });

    tr.appendChild(tdDate);
    tr.appendChild(tdName);
    tr.appendChild(tdAmount);
    tbody.appendChild(tr);
  });
}

function setupUpcomingDaysButtons() {
  document.querySelectorAll('.sub-upcoming-days-btn').forEach((btn) => {
    btn.addEventListener('click', () => {
      const days = parseInt(btn.getAttribute('data-days'), 10);
      if (!isNaN(days)) {
        loadFlowtUpcomingCharges(days);
      }
    });
  });
}

// -----------------------------------------------------------------------------
// Flowt: Ajustes
// -----------------------------------------------------------------------------

async function loadFlowtSettingsView() {
  await loadFlowtSettings();
}

async function loadFlowtSettings() {
  const res = await apiFetch('/api/v1/flowt/settings');
  if (res.status === 403) {
    showAlert('warning', 'Flowt no está activo en esta cuenta.');
    return;
  }
  if (!res.ok) {
    showAlert('danger', 'Error al cargar los ajustes de Flowt.');
    return;
  }

  const settings = res.data?.data || res.data || {};
  state.flowt.settings = settings;

  const baseCurrencySelect = document.getElementById('settings-base-currency');
  if (baseCurrencySelect && settings.base_currency) {
    baseCurrencySelect.value = settings.base_currency;
  }

  const periodTypeSelect = document.getElementById('settings-period-start-type');
  const fixedDayGroup = document.getElementById('group-settings-fixed-day');
  const fixedDayInput = document.getElementById('settings-period-start-day');

  if (settings.period_start === 'payroll') {
    if (periodTypeSelect) periodTypeSelect.value = 'payroll';
    if (fixedDayGroup) fixedDayGroup.classList.add('hidden');
  } else {
    if (periodTypeSelect) periodTypeSelect.value = 'fixed';
    if (fixedDayGroup) fixedDayGroup.classList.remove('hidden');
    if (fixedDayInput && settings.period_start != null) {
      fixedDayInput.value = settings.period_start;
    }
  }

  const weeklyHoursInput = document.getElementById('settings-weekly-hours');
  if (weeklyHoursInput) {
    weeklyHoursInput.value = settings.weekly_hours != null ? settings.weekly_hours : '';
  }

  const thresholdInput = document.getElementById('settings-small-purchase-threshold');
  if (thresholdInput) {
    thresholdInput.value = settings.small_purchase_threshold_minor != null
      ? (Number(settings.small_purchase_threshold_minor) / 100).toFixed(2).replace('.', ',')
      : '10,00';
  }

  const highlightedFigureInput = document.getElementById('settings-highlighted-figure');
  if (highlightedFigureInput) {
    highlightedFigureInput.value = settings.highlighted_figure || '';
  }

  renderFlowtPinStatus(settings);
}

function renderFlowtPinStatus(settings) {
  const statusBadge = document.getElementById('pin-status-badge');
  const lockedRow = document.getElementById('pin-locked-row');
  const lockedUntilText = document.getElementById('pin-locked-until-text');
  const pinTitle = document.getElementById('title-pin-form');
  const currentPinGroup = document.getElementById('group-pin-current');
  const removeCard = document.getElementById('card-pin-remove');
  const verifyResult = document.getElementById('pin-verify-result');

  if (verifyResult) verifyResult.textContent = '';

  const hasPin = Boolean(settings?.has_pin);
  const lockedUntil = settings?.pin_locked_until;
  const isLocked = lockedUntil && new Date(lockedUntil).getTime() > Date.now();

  if (statusBadge) {
    clearNode(statusBadge);
    if (isLocked) {
      statusBadge.className = 'badge badge-danger';
      statusBadge.textContent = 'Bloqueado';
    } else if (hasPin) {
      statusBadge.className = 'badge badge-success';
      statusBadge.textContent = 'Configurado';
    } else {
      statusBadge.className = 'badge badge-secondary';
      statusBadge.textContent = 'No establecido';
    }
  }

  if (lockedRow && lockedUntilText) {
    if (isLocked) {
      lockedRow.classList.remove('hidden');
      lockedUntilText.textContent = `Hasta ${formatIsoDate(lockedUntil)}`;
    } else {
      lockedRow.classList.add('hidden');
      lockedUntilText.textContent = '—';
    }
  }

  if (pinTitle) {
    pinTitle.textContent = hasPin ? 'Cambiar PIN' : 'Establecer PIN';
  }

  if (currentPinGroup) {
    if (hasPin) {
      currentPinGroup.classList.remove('hidden');
    } else {
      currentPinGroup.classList.add('hidden');
    }
  }

  if (removeCard) {
    if (hasPin) {
      removeCard.classList.remove('hidden');
    } else {
      removeCard.classList.add('hidden');
    }
  }
}

function setupFlowtSettingsForm() {
  const form = document.getElementById('form-flowt-settings');
  if (!form) return;

  const periodTypeSelect = document.getElementById('settings-period-start-type');
  const fixedDayGroup = document.getElementById('group-settings-fixed-day');

  if (periodTypeSelect && fixedDayGroup) {
    periodTypeSelect.addEventListener('change', () => {
      if (periodTypeSelect.value === 'fixed') {
        fixedDayGroup.classList.remove('hidden');
      } else {
        fixedDayGroup.classList.add('hidden');
      }
    });
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearFormErrors(form);

    const base_currency = document.getElementById('settings-base-currency')?.value;
    const periodType = document.getElementById('settings-period-start-type')?.value;
    let period_start = 'payroll';
    if (periodType === 'fixed') {
      const dayVal = parseInt(document.getElementById('settings-period-start-day')?.value, 10);
      period_start = isNaN(dayVal) ? 1 : dayVal;
    }

    const weeklyHoursVal = document.getElementById('settings-weekly-hours')?.value.trim();
    let weekly_hours = null;
    if (weeklyHoursVal) {
      weekly_hours = parseInt(weeklyHoursVal, 10);
      if (isNaN(weekly_hours) || weekly_hours < 1 || weekly_hours > 80) {
        setFormErrors(form, { weekly_hours: ['Las horas semanales deben estar comprendidas entre 1 y 80.'] });
        return;
      }
    }

    const thresholdStr = document.getElementById('settings-small-purchase-threshold')?.value.trim();
    const parsedThreshold = parseMoneyToCents(thresholdStr, { fieldName: 'umbral de compra pequeña' });
    if (!parsedThreshold.valid) {
      setFormErrors(form, { small_purchase_threshold_minor: [parsedThreshold.error] });
      return;
    }
    const small_purchase_threshold_minor = parsedThreshold.cents;
    if (small_purchase_threshold_minor < 100 || small_purchase_threshold_minor > 10000) {
      setFormErrors(form, { small_purchase_threshold_minor: ['El umbral debe estar comprendido entre 1 y 100 unidades de la divisa (1,00 a 100,00).'] });
      return;
    }

    const highlightedFigureVal = document.getElementById('settings-highlighted-figure')?.value.trim();
    const highlighted_figure = highlightedFigureVal ? highlightedFigureVal.slice(0, 128) : null;

    const body = {
      base_currency,
      period_start,
      weekly_hours,
      small_purchase_threshold_minor,
      highlighted_figure,
    };

    const res = await apiFetch('/api/v1/flowt/settings', {
      method: 'PUT',
      body,
    });

    if (res.ok) {
      showAlert('success', 'Ajustes guardados correctamente.');
      await loadFlowtSettings();
    } else if (res.status === 422) {
      setFormErrors(form, res.data?.errors);
    } else if (res.status === 403) {
      showAlert('warning', 'Flowt no está activo en esta cuenta.');
    } else {
      showAlert('danger', res.data?.message || 'Error al guardar los ajustes.');
    }
  });
}

function setupFlowtPinForms() {
  // 1. Establecer / Cambiar PIN
  const setForm = document.getElementById('form-flowt-pin-set');
  if (setForm) {
    setForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(setForm);

      const pinInput = document.getElementById('pin-input-new');
      const currentPinInput = document.getElementById('pin-input-current');
      const pin = pinInput?.value || '';
      const current_pin = currentPinInput?.value || '';

      // Vaciar campos inmediatamente tras enviar
      if (pinInput) pinInput.value = '';
      if (currentPinInput) currentPinInput.value = '';

      const body = { pin };
      if (state.flowt.settings?.has_pin && current_pin) {
        body.current_pin = current_pin;
      }

      const res = await apiFetch('/api/v1/flowt/settings/pin', {
        method: 'PUT',
        body,
      });

      if (res.ok) {
        showAlert('success', 'PIN guardado correctamente.');
        await loadFlowtSettings();
      } else if (res.status === 423) {
        showAlert('danger', res.data?.message || 'El PIN está bloqueado temporalmente.');
        await loadFlowtSettings();
      } else if (res.status === 422) {
        setFormErrors(setForm, res.data?.errors);
      } else {
        showAlert('danger', res.data?.message || 'Error al guardar el PIN.');
      }
    });
  }

  // 2. Probar PIN
  const verifyForm = document.getElementById('form-flowt-pin-verify');
  if (verifyForm) {
    verifyForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(verifyForm);

      const verifyInput = document.getElementById('pin-input-verify');
      const pin = verifyInput?.value || '';
      if (verifyInput) verifyInput.value = '';

      const resultEl = document.getElementById('pin-verify-result');
      if (resultEl) {
        resultEl.className = 'text-xs mt-2 font-bold';
        resultEl.textContent = 'Verificando...';
      }

      const res = await apiFetch('/api/v1/flowt/settings/pin/verify', {
        method: 'POST',
        body: { pin },
      });

      if (res.status === 423) {
        if (resultEl) {
          resultEl.className = 'text-xs mt-2 font-bold text-danger';
          resultEl.textContent = res.data?.message || 'El PIN está bloqueado temporalmente.';
        }
        await loadFlowtSettings();
      } else if (res.ok) {
        const data = res.data?.data || res.data || {};
        if (data.valid === true) {
          if (resultEl) {
            resultEl.className = 'text-xs mt-2 font-bold text-success';
            resultEl.textContent = 'El PIN es correcto.';
          }
        } else {
          if (resultEl) {
            resultEl.className = 'text-xs mt-2 font-bold text-danger';
            let msg = 'El PIN es incorrecto.';
            if (data.remaining_attempts != null) {
              msg += ` Intentos restantes: ${data.remaining_attempts}.`;
            }
            if (data.locked_until) {
              msg += ` Bloqueado hasta: ${formatIsoDate(data.locked_until)}.`;
            }
            resultEl.textContent = msg;
          }
          await loadFlowtSettings();
        }
      } else if (res.status === 422) {
        setFormErrors(verifyForm, res.data?.errors);
        if (resultEl) {
          resultEl.className = 'text-xs mt-2 font-bold text-danger';
          resultEl.textContent = res.data?.errors?.pin?.[0] || 'El PIN no es correcto.';
        }
        await loadFlowtSettings();
      } else if (res.status === 409) {
        if (resultEl) {
          resultEl.className = 'text-xs mt-2 font-bold text-warning';
          resultEl.textContent = res.data?.message || 'No hay ningún PIN configurado.';
        }
      } else {
        if (resultEl) {
          resultEl.className = 'text-xs mt-2 font-bold text-danger';
          resultEl.textContent = res.data?.message || 'Error al verificar el PIN.';
        }
      }
    });
  }

  // 3. Quitar PIN
  const removeForm = document.getElementById('form-flowt-pin-remove');
  if (removeForm) {
    removeForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(removeForm);

      const removeInput = document.getElementById('pin-input-remove-current');
      const current_pin = removeInput?.value || '';
      if (removeInput) removeInput.value = '';

      if (!confirm('¿Seguro que deseas eliminar el PIN de privacidad?')) {
        return;
      }

      const res = await apiFetch('/api/v1/flowt/settings/pin', {
        method: 'DELETE',
        body: { current_pin },
      });

      if (res.ok) {
        showAlert('success', 'PIN eliminado correctamente.');
        await loadFlowtSettings();
      } else if (res.status === 423) {
        showAlert('danger', res.data?.message || 'El PIN está bloqueado temporalmente.');
        await loadFlowtSettings();
      } else if (res.status === 422) {
        setFormErrors(removeForm, res.data?.errors);
      } else {
        showAlert('danger', res.data?.message || 'Error al eliminar el PIN.');
      }
    });
  }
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
  setupFlowtWalletForm();
  setupFlowtCategoryForm();
  setupFlowtTransactionForm();
  setupCompensateModalEvents();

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

  // Flowt: Carteras y categorías
  document.getElementById('btn-refresh-wallets')?.addEventListener('click', loadFlowtWallets);
  document.getElementById('filter-wallets-show-inactive')?.addEventListener('change', loadFlowtWallets);
  document.getElementById('btn-refresh-categories')?.addEventListener('click', loadFlowtCategories);

  // Flowt: Movimientos
  document.getElementById('btn-refresh-transactions')?.addEventListener('click', () => {
    loadFlowtTransactions(state.pagination.transactions.page);
  });
  document.getElementById('form-filter-transactions')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadFlowtTransactions(1);
  });
  document.getElementById('btn-reset-transactions-filter')?.addEventListener('click', () => {
    document.getElementById('form-filter-transactions')?.reset();
    loadFlowtTransactions(1);
  });
  document.getElementById('transactions-prev-btn')?.addEventListener('click', () => {
    if (state.pagination.transactions.page > 1) {
      loadFlowtTransactions(state.pagination.transactions.page - 1);
    }
  });
  document.getElementById('transactions-next-btn')?.addEventListener('click', () => {
    if (state.pagination.transactions.page < state.pagination.transactions.lastPage) {
      loadFlowtTransactions(state.pagination.transactions.page + 1);
    }
  });

  // Flowt: Suscripciones
  setupFlowtSubscriptionForm();
  setupCancelSubscriptionModal();
  setupUpcomingDaysButtons();
  document.getElementById('btn-refresh-subscriptions')?.addEventListener('click', () => {
    const statusFilter = document.getElementById('filter-sub-status')?.value || 'all';
    loadFlowtSubscriptions(statusFilter);
    loadFlowtUpcomingCharges(state.flowt.upcomingDays || 30);
  });
  document.getElementById('form-filter-subscriptions')?.addEventListener('submit', (e) => {
    e.preventDefault();
    const statusFilter = document.getElementById('filter-sub-status')?.value || 'all';
    loadFlowtSubscriptions(statusFilter);
  });
  document.getElementById('filter-sub-status')?.addEventListener('change', (e) => {
    loadFlowtSubscriptions(e.target.value);
  });

  // Flowt: Ajustes
  setupFlowtSettingsForm();
  setupFlowtPinForms();
  document.getElementById('btn-refresh-flowt-settings')?.addEventListener('click', loadFlowtSettings);
}

// Arranque de la aplicación
// -----------------------------------------------------------------------------
// Tiempo real: solo avisos mínimos; todos los datos se dibujan como texto.
// -----------------------------------------------------------------------------

let realtimeClient = null;
let realtimeGeneration = 0;

function realtimeStatus(message) {
  const status = document.getElementById('realtime-status');
  if (status) status.textContent = message;
}

function disconnectRealtime(clearEvents = false) {
  realtimeGeneration++;
  if (realtimeClient) {
    const client = realtimeClient;
    realtimeClient = null;
    client.disconnect();
  }
  realtimeStatus('Sin conexión');
  if (clearEvents) {
    const list = document.getElementById('realtime-events');
    if (list) clearNode(list);
  }
}

async function connectRealtime() {
  disconnectRealtime();
  const generation = realtimeGeneration;
  const userId = state.currentUser?.id;
  if (!userId) {
    realtimeStatus('Inicia sesión para conectar.');
    return;
  }
  if (!window.Pusher) {
    realtimeStatus('No se pudo cargar Pusher desde cdnjs.');
    return;
  }
  realtimeStatus('Preparando conexión…');
  try {
    await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const res = await apiFetch('/console/realtime-config');
    if (generation !== realtimeGeneration || state.currentUser?.id !== userId) return;
    if (!res.ok || typeof res.data?.key !== 'string' || !res.data.key) {
      realtimeStatus('No hay clave pública de Reverb disponible.');
      return;
    }
    const client = new window.Pusher(res.data.key, {
      cluster: 'mt1', wsHost: 'localhost', wsPort: 8080, forceTLS: false,
      enabledTransports: ['ws'], disableStats: true,
      authEndpoint: '/broadcasting/auth',
      // Se lee la cookie en cada autorización, también tras una reconexión.
      authorizer: (channel) => ({
        authorize: async (socketId, callback) => {
          try {
            const cookie = document.cookie.split('; ').find((item) => item.startsWith('XSRF-TOKEN='));
            const response = await fetch('/broadcasting/auth', {
              method: 'POST', credentials: 'same-origin',
              headers: {
                Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded',
                'X-XSRF-TOKEN': cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : '',
              },
              body: new URLSearchParams({ socket_id: socketId, channel_name: channel.name }),
            });
            if (!response.ok) throw new Error('No se pudo autorizar el canal privado.');
            callback(null, await response.json());
          } catch (error) {
            callback(error, null);
          }
        },
      }),
    });
    realtimeClient = client;
    client.connection.bind('state_change', ({ current }) => {
      if (realtimeClient === client) realtimeStatus(`Websocket: ${current}`);
    });
    client.connection.bind('error', () => {
      if (realtimeClient === client) realtimeStatus('Error de conexión con el websocket.');
    });
    const channel = client.subscribe(`private-users.${userId}`);
    channel.bind('pusher:subscription_succeeded', () => {
      if (realtimeClient === client) realtimeStatus('Conectado al canal privado de tu cuenta.');
    });
    channel.bind('pusher:subscription_error', () => {
      if (realtimeClient === client) realtimeStatus('No se pudo autorizar el canal privado. Comprueba la sesión.');
    });
    channel.bind('resource.changed', (data) => {
      if (realtimeClient !== client || state.currentUser?.id !== userId) return;
      const list = document.getElementById('realtime-events');
      if (!list) return;
      list.prepend(el('li', { text: `${new Date().toLocaleTimeString('es-ES')} · ${JSON.stringify(data)}` }));
      while (list.childElementCount > 50) list.lastElementChild.remove();
    });
  } catch {
    if (generation === realtimeGeneration) realtimeStatus('No se pudo preparar la conexión.');
  }
}

document.addEventListener('DOMContentLoaded', async () => {
  document.getElementById('btn-realtime-connect')?.addEventListener('click', connectRealtime);
  document.getElementById('btn-realtime-disconnect')?.addEventListener('click', () => disconnectRealtime());
  document.getElementById('btn-realtime-clear')?.addEventListener('click', () => {
    const list = document.getElementById('realtime-events');
    if (list) clearNode(list);
  });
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
