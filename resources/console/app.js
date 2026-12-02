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
    zenithBodyWeight: { page: 1, lastPage: 1 },
    zenithHistory: { page: 1, lastPage: 1 },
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
      } else if (url.includes('/api/v1/zenith')) {
        showAlert('warning', 'Esta cuenta no tiene Zenith activado. Actívalo en Aplicaciones.');
      } else {
        showAlert('danger', errorMsg || 'Acceso denegado: permiso insuficiente.');
      }
    } else if (response.status === 409) {
      if (url.includes('/api/v1/zenith/routines')) {
        showAlert('warning', 'La rutina ha cambiado en otro sitio. Vuelve a cargarla.');
      } else if (url.includes('/api/v1/zenith/workouts') && (options.method === 'PUT' || (options.method === 'POST' && url.includes('/complete')))) {
        showAlert('warning', 'El entrenamiento ha cambiado en otro sitio. Vuelve a cargarlo.');
      } else {
        showAlert('warning', errorMsg || 'Conflicto de negocio en la operación.');
      }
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
  if (!user || user.id !== state.currentUser?.id) resetBankMail();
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
  if ((viewId === 'realtime' || viewId === 'notifications' || viewId === 'flowt-wallets' || viewId === 'flowt-transactions' || viewId === 'flowt-subscriptions' || viewId === 'flowt-settings' || viewId === 'flowt-mail') && !state.currentUser) {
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
  if (viewId === 'flowt-mail') loadBankMailView();
  if (viewId === 'admin-users') loadUsers();
  if (viewId === 'admin-invitations') loadInvitations();
  if (viewId === 'admin-apps') loadAdminApplications();
  if (viewId === 'admin-audit') loadAuditEntries();
  if (viewId === 'admin-events') loadAdminEvents();
  if (viewId === 'zenith-exercises') loadZenithExercises();
  if (viewId === 'zenith-routines') loadZenithRoutines();
  if (viewId === 'zenith-plan') loadZenithPlan();
  if (viewId === 'zenith-streak') loadZenithStreak();
  if (viewId === 'zenith-achievements') loadZenithAchievements();
  if (viewId === 'zenith-workout') loadZenithWorkout();
  if (viewId === 'zenith-history') loadZenithHistory();
  if (viewId === 'zenith-stats') loadZenithStats();
  if (viewId === 'zenith-body-weight') loadZenithBodyWeight();
  if (viewId === 'zenith-settings') loadZenithSettings();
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
// Zenith: Constantes, etiquetas y utilidades de peso y fechas
// -----------------------------------------------------------------------------

const ZENITH_MUSCLE_LABELS = {
  chest: 'Pecho',
  back: 'Espalda',
  legs: 'Piernas',
  shoulders: 'Hombros',
  arms: 'Brazos',
  core: 'Core',
  other: 'Otro',
};

const ZENITH_EQUIPMENT_LABELS = {
  barbell: 'Barra',
  dumbbell: 'Mancuerna',
  cable: 'Polea',
  machine: 'Máquina',
  bodyweight: 'Peso corporal',
  other: 'Otro',
};

function getMuscleLabel(code) {
  return ZENITH_MUSCLE_LABELS[code] || code || '—';
}

function getEquipmentLabel(code) {
  return ZENITH_EQUIPMENT_LABELS[code] || code || '—';
}

function formatWeight(val) {
  if (val === null || val === undefined || val === '') return '—';
  const num = Number(val);
  if (isNaN(num)) return '—';
  return num.toFixed(2).replace('.', ',') + ' kg';
}

function formatWeightValue(val) {
  if (val === null || val === undefined || val === '') return '';
  const num = Number(val);
  if (isNaN(num)) return '';
  return num.toFixed(2).replace('.', ',');
}

function parseWeight(str) {
  if (str === null || str === undefined) return null;
  const trimmed = String(str).trim();
  if (trimmed === '') return null;
  const normalized = trimmed.replace(',', '.');
  const num = Number(normalized);
  if (isNaN(num) || num < 0) return null;
  return Math.round(num * 100) / 100;
}

function formatDeltaWeight(val) {
  if (val === null || val === undefined || val === '') return '—';
  const num = Number(val);
  if (isNaN(num)) return '—';
  const sign = num > 0 ? '+' : '';
  return sign + num.toFixed(2).replace('.', ',') + ' kg';
}

function getLocalDateString() {
  const now = new Date();
  const year = now.getFullYear();
  const month = String(now.getMonth() + 1).padStart(2, '0');
  const day = String(now.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

const ZENITH_CARDIO_ACTIVITIES = {
  treadmill: 'Cinta',
  running: 'Correr',
  cycling: 'Ciclismo',
  stationary_bike: 'Bici estática',
  rowing: 'Remo',
  elliptical: 'Elíptica',
  walking: 'Caminar',
  other: 'Otro',
};

function getCardioActivityLabel(code) {
  return ZENITH_CARDIO_ACTIVITIES[code] || code || '—';
}

function formatDurationHMM(seconds) {
  if (seconds === null || seconds === undefined || isNaN(seconds)) return '—';
  const totalSecs = Math.max(0, Math.floor(Number(seconds)));
  const hours = Math.floor(totalSecs / 3600);
  const minutes = Math.floor((totalSecs % 3600) / 60);
  return `${hours}:${String(minutes).padStart(2, '0')}`;
}

function formatDateTimeForInput(dateOrIso) {
  if (!dateOrIso) return '';
  try {
    const d = new Date(dateOrIso);
    if (isNaN(d.getTime())) return '';
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
  } catch {
    return '';
  }
}

function toIsoWithTimezone(inputVal) {
  if (!inputVal) return null;
  const d = new Date(inputVal);
  if (isNaN(d.getTime())) return null;
  const tzo = -d.getTimezoneOffset();
  const dif = tzo >= 0 ? '+' : '-';
  const pad = (n) => String(Math.floor(Math.abs(n))).padStart(2, '0');
  return d.getFullYear() +
    '-' + pad(d.getMonth() + 1) +
    '-' + pad(d.getDate()) +
    'T' + pad(d.getHours()) +
    ':' + pad(d.getMinutes()) +
    ':' + pad(d.getSeconds()) +
    dif + pad(tzo / 60) +
    ':' + pad(tzo % 60);
}

function getNowDateTimeLocalString() {
  return formatDateTimeForInput(new Date());
}

function getDefaultStatsRange() {
  const to = getLocalDateString();
  const d = new Date();
  d.setDate(d.getDate() - 28);
  const year = d.getFullYear();
  const month = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  const from = `${year}-${month}-${day}`;
  return { from, to };
}

// -----------------------------------------------------------------------------
// Zenith: Pantalla 1 · Ejercicios
// -----------------------------------------------------------------------------

let zenithExercisesCatalog = [];

async function loadZenithExercises() {
  const tbody = document.getElementById('tbody-zenith-exercises');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '6' }, text: 'Cargando ejercicios...' })],
    })
  );

  const scope = document.getElementById('filter-zenith-exercise-scope')?.value || 'all';
  const muscle = document.getElementById('filter-zenith-exercise-muscle')?.value || '';
  const equipment = document.getElementById('filter-zenith-exercise-equipment')?.value || '';
  const status = document.getElementById('filter-zenith-exercise-status')?.value || 'active';
  const search = document.getElementById('filter-zenith-exercise-search')?.value.trim() || '';

  const params = new URLSearchParams();
  if (scope) params.append('scope', scope);
  if (muscle) params.append('muscle', muscle);
  if (equipment) params.append('equipment', equipment);
  if (status) params.append('status', status);
  if (search) params.append('search', search);

  const res = await apiFetch(`/api/v1/zenith/exercises?${params.toString()}`);
  clearNode(tbody);

  if (res.status === 403) {
    tbody.appendChild(
      el('tr', {
        children: [
          el('td', {
            attrs: { colspan: '6' },
            className: 'text-warning',
            text: 'Esta cuenta no tiene Zenith activado. Actívalo en Aplicaciones.',
          }),
        ],
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '6' }, text: 'Error al consultar el catálogo de ejercicios.' })],
      })
    );
    return;
  }

  zenithExercisesCatalog = res.data.data;

  if (zenithExercisesCatalog.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '6' }, text: 'No se encontraron ejercicios con los filtros seleccionados.' })],
      })
    );
    return;
  }

  zenithExercisesCatalog.forEach((ex) => {
    const tr = el('tr');

    const tdName = el('td', {
      children: [
        el('strong', { text: ex.name }),
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${ex.id}` }),
      ],
    });

    const tdMuscle = el('td', { text: getMuscleLabel(ex.muscle_code) });
    const tdEquip = el('td', { text: getEquipmentLabel(ex.equipment_code) });

    const tdOrigin = el('td', {
      children: [
        ex.is_system
          ? createBadge('admin', 'Sistema')
          : createBadge('user', 'Propio'),
      ],
    });

    const tdStatus = el('td', {
      children: [
        createBadge(ex.is_active ? 'active' : 'disabled', ex.is_active ? 'Activo' : 'Archivado'),
      ],
    });

    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    if (!ex.is_system) {
      // Editar
      const btnEdit = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Editar',
        attrs: { type: 'button' },
      });
      btnEdit.addEventListener('click', () => {
        const idInput = document.getElementById('zenith-exercise-id');
        const nameInput = document.getElementById('zenith-exercise-name');
        const muscleSelect = document.getElementById('zenith-exercise-muscle');
        const equipSelect = document.getElementById('zenith-exercise-equipment');
        const titleEl = document.getElementById('title-zenith-exercise-form');
        const submitBtn = document.getElementById('btn-submit-zenith-exercise');
        const cancelBtn = document.getElementById('btn-cancel-zenith-exercise');

        if (idInput) idInput.value = ex.id;
        if (nameInput) nameInput.value = ex.name;
        if (muscleSelect) muscleSelect.value = ex.muscle_code;
        if (equipSelect) equipSelect.value = ex.equipment_code;
        if (titleEl) titleEl.textContent = `Editar ejercicio: ${ex.name}`;
        if (submitBtn) submitBtn.textContent = 'Guardar cambios';
        if (cancelBtn) cancelBtn.classList.remove('hidden');

        document.getElementById('card-zenith-exercise-form')?.scrollIntoView({ behavior: 'smooth' });
      });
      actionsWrapper.appendChild(btnEdit);

      // Archivar / Recuperar
      if (ex.is_active) {
        const btnArchive = el('button', {
          className: 'btn btn-xs btn-outline',
          text: 'Archivar',
          attrs: { type: 'button' },
        });
        btnArchive.addEventListener('click', async () => {
          const r = await apiFetch(`/api/v1/zenith/exercises/${ex.id}`, {
            method: 'PATCH',
            body: { is_active: false },
          });
          if (r.ok) {
            showAlert('info', `Ejercicio "${ex.name}" archivado.`);
            loadZenithExercises();
          }
        });
        actionsWrapper.appendChild(btnArchive);
      } else {
        const btnRecover = el('button', {
          className: 'btn btn-xs btn-outline',
          text: 'Recuperar',
          attrs: { type: 'button' },
        });
        btnRecover.addEventListener('click', async () => {
          const r = await apiFetch(`/api/v1/zenith/exercises/${ex.id}`, {
            method: 'PATCH',
            body: { is_active: true },
          });
          if (r.ok) {
            showAlert('success', `Ejercicio "${ex.name}" recuperado.`);
            loadZenithExercises();
          }
        });
        actionsWrapper.appendChild(btnRecover);
      }

      // Eliminar
      const btnDelete = el('button', {
        className: 'btn btn-xs btn-danger-outline',
        text: 'Eliminar',
        attrs: { type: 'button' },
      });
      btnDelete.addEventListener('click', async () => {
        if (!confirm(`¿Eliminar el ejercicio "${ex.name}"?`)) return;
        const r = await apiFetch(`/api/v1/zenith/exercises/${ex.id}`, { method: 'DELETE' });
        if (r.status === 200) {
          showAlert('info', `El ejercicio "${ex.name}" está en uso en rutinas y ha sido archivado en lugar de eliminarse.`);
          loadZenithExercises();
        } else if (r.status === 204 || r.ok) {
          showAlert('info', `Ejercicio "${ex.name}" eliminado correctamente.`);
          loadZenithExercises();
        }
      });
      actionsWrapper.appendChild(btnDelete);
    } else {
      actionsWrapper.appendChild(el('span', { className: 'text-xs text-muted', text: '—' }));
    }

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdName);
    tr.appendChild(tdMuscle);
    tr.appendChild(tdEquip);
    tr.appendChild(tdOrigin);
    tr.appendChild(tdStatus);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

function resetZenithExerciseForm() {
  const form = document.getElementById('form-zenith-exercise');
  if (form) {
    form.reset();
    clearFormErrors(form);
  }
  const idInput = document.getElementById('zenith-exercise-id');
  if (idInput) idInput.value = '';
  const titleEl = document.getElementById('title-zenith-exercise-form');
  if (titleEl) titleEl.textContent = 'Nuevo ejercicio propio';
  const submitBtn = document.getElementById('btn-submit-zenith-exercise');
  if (submitBtn) submitBtn.textContent = 'Crear ejercicio';
  const cancelBtn = document.getElementById('btn-cancel-zenith-exercise');
  if (cancelBtn) cancelBtn.classList.add('hidden');
}

function setupZenithExerciseForms() {
  const form = document.getElementById('form-zenith-exercise');
  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(form);

      const id = document.getElementById('zenith-exercise-id')?.value;
      const name = document.getElementById('zenith-exercise-name')?.value.trim();
      const muscle_code = document.getElementById('zenith-exercise-muscle')?.value;
      const equipment_code = document.getElementById('zenith-exercise-equipment')?.value;

      const isEditing = Boolean(id);
      const endpoint = isEditing ? `/api/v1/zenith/exercises/${id}` : '/api/v1/zenith/exercises';
      const method = isEditing ? 'PATCH' : 'POST';

      const res = await apiFetch(endpoint, {
        method,
        body: { name, muscle_code, equipment_code },
      });

      if (res.ok) {
        showAlert('success', isEditing ? `Ejercicio "${name}" actualizado.` : `Ejercicio "${name}" creado.`);
        resetZenithExerciseForm();
        loadZenithExercises();
      } else if (res.status === 422) {
        setFormErrors(form, res.data?.errors);
      }
    });
  }

  document.getElementById('btn-cancel-zenith-exercise')?.addEventListener('click', resetZenithExerciseForm);
}

// -----------------------------------------------------------------------------
// Zenith: Pantalla 2 · Rutinas
// -----------------------------------------------------------------------------

let zenithRoutineDraft = {
  id: null,
  version: null,
  name: '',
  notes: '',
  slots: [],
};

let zenithAllExercisesCache = [];

async function loadZenithExercisesCache() {
  const res = await apiFetch('/api/v1/zenith/exercises?status=all');
  if (res.ok && Array.isArray(res.data?.data)) {
    zenithAllExercisesCache = res.data.data;
  }
}

async function loadZenithRoutines() {
  const tbody = document.getElementById('tbody-zenith-routines');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '6' }, text: 'Cargando rutinas...' })],
    })
  );

  const status = document.getElementById('filter-zenith-routine-status')?.value || 'active';
  const res = await apiFetch(`/api/v1/zenith/routines?status=${encodeURIComponent(status)}`);
  clearNode(tbody);

  if (res.status === 403) {
    tbody.appendChild(
      el('tr', {
        children: [
          el('td', {
            attrs: { colspan: '6' },
            className: 'text-warning',
            text: 'Esta cuenta no tiene Zenith activado. Actívalo en Aplicaciones.',
          }),
        ],
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '6' }, text: 'Error al cargar las rutinas.' })],
      })
    );
    return;
  }

  const routines = res.data.data;

  // El editor necesita el catálogo completo y al día, no la lista filtrada de la vista de ejercicios.
  await loadZenithExercisesCache();

  if (routines.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '6' }, text: 'No se encontraron rutinas.' })],
      })
    );
    return;
  }

  routines.forEach((rt) => {
    const tr = el('tr');

    const tdName = el('td', {
      children: [
        el('strong', { text: rt.name }),
        rt.notes ? el('div', { className: 'text-xs text-muted', text: rt.notes }) : null,
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${rt.id}` }),
      ].filter(Boolean),
    });

    const tdSlots = el('td', { text: String(rt.slots_count ?? 0) });
    const tdSets = el('td', { text: String(rt.sets_count ?? 0) });
    const tdStatus = el('td', {
      children: [createBadge(rt.is_active ? 'active' : 'disabled', rt.is_active ? 'Activa' : 'Archivada')],
    });
    const tdVersion = el('td', {
      children: [el('span', { className: 'font-mono text-xs', text: `v${rt.version ?? 1}` })],
    });

    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    // Editar
    const btnEdit = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Editar',
      attrs: { type: 'button' },
    });
    btnEdit.addEventListener('click', async () => {
      const r = await apiFetch(`/api/v1/zenith/routines/${rt.id}`);
      if (r.ok && r.data?.data) {
        const full = r.data.data;
        zenithRoutineDraft = {
          id: full.id,
          version: full.version,
          name: full.name || '',
          notes: full.notes || '',
          slots: (full.slots || []).map((slot) => ({
            id: slot.id,
            notes: slot.notes || '',
            options: (slot.options || []).map((opt) => opt.exercise?.id || opt.exercise_id || opt),
            sets: (slot.sets || []).map((s) => ({
              id: s.id,
              set_type: s.set_type || 'R',
              set_kind: s.set_kind || 'normal',
              planned_drops: s.planned_drops || 0,
              target_weight_kg: s.target_weight_kg,
              target_reps: s.target_reps,
              target_rpe: s.target_rpe,
              rest_seconds: s.rest_seconds,
            })),
          })),
        };
        renderZenithRoutineEditor();
        document.getElementById('card-zenith-routine-editor')?.scrollIntoView({ behavior: 'smooth' });
      }
    });
    actionsWrapper.appendChild(btnEdit);

    // Duplicar
    const btnDuplicate = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Duplicar',
      attrs: { type: 'button' },
    });
    btnDuplicate.addEventListener('click', async () => {
      const r = await apiFetch(`/api/v1/zenith/routines/${rt.id}/duplicate`, { method: 'POST' });
      if (r.ok) {
        showAlert('success', `Rutina "${rt.name}" duplicada correctamente.`);
        loadZenithRoutines();
      }
    });
    actionsWrapper.appendChild(btnDuplicate);

    // Archivar / Recuperar
    if (rt.is_active) {
      const btnArchive = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Archivar',
        attrs: { type: 'button' },
      });
      btnArchive.addEventListener('click', async () => {
        const r = await apiFetch(`/api/v1/zenith/routines/${rt.id}`, {
          method: 'PATCH',
          body: { is_active: false },
        });
        if (r.ok) {
          showAlert('info', `Rutina "${rt.name}" archivada.`);
          loadZenithRoutines();
        }
      });
      actionsWrapper.appendChild(btnArchive);
    } else {
      const btnRecover = el('button', {
        className: 'btn btn-xs btn-outline',
        text: 'Recuperar',
        attrs: { type: 'button' },
      });
      btnRecover.addEventListener('click', async () => {
        const r = await apiFetch(`/api/v1/zenith/routines/${rt.id}`, {
          method: 'PATCH',
          body: { is_active: true },
        });
        if (r.ok) {
          showAlert('success', `Rutina "${rt.name}" recuperada.`);
          loadZenithRoutines();
        }
      });
      actionsWrapper.appendChild(btnRecover);
    }

    // Eliminar
    const btnDelete = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Eliminar',
      attrs: { type: 'button' },
    });
    btnDelete.addEventListener('click', async () => {
      if (!confirm(`¿Eliminar la rutina "${rt.name}"?`)) return;
      const r = await apiFetch(`/api/v1/zenith/routines/${rt.id}`, { method: 'DELETE' });
      if (r.ok || r.status === 204) {
        showAlert('info', `Rutina "${rt.name}" eliminada.`);
        loadZenithRoutines();
      }
    });
    actionsWrapper.appendChild(btnDelete);

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdName);
    tr.appendChild(tdSlots);
    tr.appendChild(tdSets);
    tr.appendChild(tdStatus);
    tr.appendChild(tdVersion);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

function syncZenithRoutineDraftFromDOM() {
  const form = document.getElementById('form-zenith-routine');
  if (!form) return;

  zenithRoutineDraft.name = document.getElementById('zenith-routine-name')?.value || '';
  zenithRoutineDraft.notes = document.getElementById('zenith-routine-notes')?.value || '';

  const slotsContainer = document.getElementById('zenith-routine-slots-container');
  if (!slotsContainer) return;

  const slotCards = slotsContainer.querySelectorAll('.slot-card');
  const slots = [];

  slotCards.forEach((slotCard) => {
    const slotId = slotCard.getAttribute('data-slot-id') || null;
    const notesInput = slotCard.querySelector('.slot-notes-input');
    const slotNotes = notesInput ? notesInput.value : '';

    // Opciones
    const optionSelects = slotCard.querySelectorAll('.slot-exercise-select');
    const options = [];
    optionSelects.forEach((sel) => {
      if (sel.value) options.push(sel.value);
    });

    // Series
    const setRows = slotCard.querySelectorAll('.set-row');
    const sets = [];
    setRows.forEach((row) => {
      const setId = row.getAttribute('data-set-id') || null;
      const typeSel = row.querySelector('.set-type-select');
      const kindSel = row.querySelector('.set-kind-select');
      const dropsInput = row.querySelector('.set-drops-input');
      const weightInput = row.querySelector('.set-weight-input');
      const repsInput = row.querySelector('.set-reps-input');
      const rpeInput = row.querySelector('.set-rpe-input');
      const restInput = row.querySelector('.set-rest-input');

      const setKind = kindSel?.value || 'normal';
      const plannedDrops = setKind === 'dropset' ? (parseInt(dropsInput?.value, 10) || 0) : 0;

      sets.push({
        id: setId,
        set_type: typeSel?.value || 'R',
        set_kind: setKind,
        planned_drops: plannedDrops,
        target_weight_kg: weightInput?.value ?? '',
        target_reps: repsInput?.value !== '' && repsInput?.value !== null ? parseInt(repsInput.value, 10) : null,
        target_rpe: rpeInput?.value !== '' && rpeInput?.value !== null ? parseFloat(String(rpeInput.value).replace(',', '.')) : null,
        rest_seconds: restInput?.value !== '' && restInput?.value !== null ? parseInt(restInput.value, 10) : null,
      });
    });

    slots.push({
      id: slotId,
      notes: slotNotes,
      options: options.length > 0 ? options : [''],
      sets,
    });
  });

  zenithRoutineDraft.slots = slots;
}

function renderZenithRoutineEditor() {
  const titleEl = document.getElementById('zenith-routine-editor-title');
  const nameInput = document.getElementById('zenith-routine-name');
  const notesInput = document.getElementById('zenith-routine-notes');
  const idInput = document.getElementById('zenith-routine-id');
  const versionInput = document.getElementById('zenith-routine-version');
  const slotsContainer = document.getElementById('zenith-routine-slots-container');

  if (titleEl) {
    titleEl.textContent = zenithRoutineDraft.id
      ? `Editar rutina: ${zenithRoutineDraft.name || 'Sin nombre'}`
      : 'Nueva rutina';
  }
  if (nameInput) nameInput.value = zenithRoutineDraft.name;
  if (notesInput) notesInput.value = zenithRoutineDraft.notes;
  if (idInput) idInput.value = zenithRoutineDraft.id || '';
  if (versionInput) versionInput.value = zenithRoutineDraft.version !== null && zenithRoutineDraft.version !== undefined ? zenithRoutineDraft.version : '';

  if (!slotsContainer) return;
  clearNode(slotsContainer);

  if (zenithRoutineDraft.slots.length === 0) {
    slotsContainer.appendChild(
      el('p', {
        className: 'text-sm text-muted p-3 border-subtle',
        text: 'Esta rutina no tiene huecos. Pulsa «Añadir hueco» para comenzar.',
      })
    );
    return;
  }

  zenithRoutineDraft.slots.forEach((slot, slotIdx) => {
    const slotCard = el('div', {
      className: 'slot-card',
      attrs: { 'data-slot-id': slot.id || '' },
    });

    // Cabecera del hueco
    const header = el('div', { className: 'slot-header' });
    header.appendChild(el('div', { className: 'slot-title', text: `Hueco ${slotIdx + 1}` }));

    const slotControls = el('div', { className: 'table-actions' });

    // Subir hueco
    const btnMoveUp = el('button', {
      className: 'btn btn-xs btn-outline',
      text: '↑ Subir',
      attrs: { type: 'button' },
    });
    if (slotIdx === 0) btnMoveUp.disabled = true;
    btnMoveUp.addEventListener('click', () => {
      syncZenithRoutineDraftFromDOM();
      const tmp = zenithRoutineDraft.slots[slotIdx];
      zenithRoutineDraft.slots[slotIdx] = zenithRoutineDraft.slots[slotIdx - 1];
      zenithRoutineDraft.slots[slotIdx - 1] = tmp;
      renderZenithRoutineEditor();
    });
    slotControls.appendChild(btnMoveUp);

    // Bajar hueco
    const btnMoveDown = el('button', {
      className: 'btn btn-xs btn-outline',
      text: '↓ Bajar',
      attrs: { type: 'button' },
    });
    if (slotIdx === zenithRoutineDraft.slots.length - 1) btnMoveDown.disabled = true;
    btnMoveDown.addEventListener('click', () => {
      syncZenithRoutineDraftFromDOM();
      const tmp = zenithRoutineDraft.slots[slotIdx];
      zenithRoutineDraft.slots[slotIdx] = zenithRoutineDraft.slots[slotIdx + 1];
      zenithRoutineDraft.slots[slotIdx + 1] = tmp;
      renderZenithRoutineEditor();
    });
    slotControls.appendChild(btnMoveDown);

    // Eliminar hueco
    const btnRemoveSlot = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Quitar hueco',
      attrs: { type: 'button' },
    });
    btnRemoveSlot.addEventListener('click', () => {
      syncZenithRoutineDraftFromDOM();
      zenithRoutineDraft.slots.splice(slotIdx, 1);
      renderZenithRoutineEditor();
    });
    slotControls.appendChild(btnRemoveSlot);

    header.appendChild(slotControls);
    slotCard.appendChild(header);

    // Notas del hueco
    const notesGroup = el('div', { className: 'form-group mb-3' });
    notesGroup.appendChild(el('label', { text: 'Notas del hueco (opcional)' }));
    const slotNotesInput = el('input', {
      className: 'form-control form-control-sm slot-notes-input',
      attrs: {
        type: 'text',
        placeholder: 'Instrucciones o sustituciones para este hueco...',
        maxlength: '1000',
        value: slot.notes || '',
      },
    });
    notesGroup.appendChild(slotNotesInput);
    slotCard.appendChild(notesGroup);

    // Opciones de ejercicio (máx 5)
    const optionsBlock = el('div', { className: 'slot-options-container mb-3' });
    optionsBlock.appendChild(el('label', { text: 'Opciones de ejercicio (la primera es el principal, las demás alternativas)' }));

    const optionsList = el('div', { className: 'slot-options-list' });
    const slotOptions = (slot.options && slot.options.length > 0) ? slot.options : [''];

    slotOptions.forEach((selectedExId, optIdx) => {
      const optRow = el('div', { className: 'slot-option-row' });
      const optLabel = el('span', {
        className: 'text-xs text-muted font-mono',
        attrs: { style: 'width: 90px; flex-shrink: 0;' },
        text: optIdx === 0 ? 'Principal:' : `Alt. ${optIdx}:`,
      });
      optRow.appendChild(optLabel);

      const select = el('select', {
        className: 'form-control form-control-sm slot-exercise-select flex-grow',
      });
      select.appendChild(el('option', { attrs: { value: '' }, text: '-- Selecciona un ejercicio --' }));

      zenithAllExercisesCache.forEach((ex) => {
        const option = el('option', {
          attrs: { value: ex.id },
          text: `${ex.name} (${getMuscleLabel(ex.muscle_code)} · ${getEquipmentLabel(ex.equipment_code)})${ex.is_active ? '' : ' [Archivado]'}`,
        });
        if (ex.id === selectedExId) {
          option.selected = true;
        }
        select.appendChild(option);
      });

      if (selectedExId && !zenithAllExercisesCache.some((e) => e.id === selectedExId)) {
        const fallbackOpt = el('option', {
          attrs: { value: selectedExId },
          text: `Ejercicio (${selectedExId})`,
        });
        fallbackOpt.selected = true;
        select.appendChild(fallbackOpt);
      }

      optRow.appendChild(select);

      if (slotOptions.length > 1) {
        const btnRemoveOpt = el('button', {
          className: 'btn btn-xs btn-outline',
          text: 'Quitar',
          attrs: { type: 'button' },
        });
        btnRemoveOpt.addEventListener('click', () => {
          syncZenithRoutineDraftFromDOM();
          zenithRoutineDraft.slots[slotIdx].options.splice(optIdx, 1);
          renderZenithRoutineEditor();
        });
        optRow.appendChild(btnRemoveOpt);
      }

      optionsList.appendChild(optRow);
    });

    optionsBlock.appendChild(optionsList);

    if (slotOptions.length < 5) {
      const btnAddOpt = el('button', {
        className: 'btn btn-xs btn-outline mt-1',
        text: '+ Añadir alternativa',
        attrs: { type: 'button' },
      });
      btnAddOpt.addEventListener('click', () => {
        syncZenithRoutineDraftFromDOM();
        if (zenithRoutineDraft.slots[slotIdx].options.length < 5) {
          zenithRoutineDraft.slots[slotIdx].options.push('');
          renderZenithRoutineEditor();
        }
      });
      optionsBlock.appendChild(btnAddOpt);
    }
    slotCard.appendChild(optionsBlock);

    // Lista de series
    const setsBlock = el('div', { className: 'slot-sets-container' });
    const setsHeader = el('div', { className: 'flex-between mb-1' });
    setsHeader.appendChild(el('label', { text: 'Series planificadas' }));

    const btnAddSet = el('button', {
      className: 'btn btn-xs btn-outline',
      text: '+ Añadir serie',
      attrs: { type: 'button' },
    });
    btnAddSet.addEventListener('click', () => {
      syncZenithRoutineDraftFromDOM();
      zenithRoutineDraft.slots[slotIdx].sets.push({
        id: null,
        set_type: 'R',
        set_kind: 'normal',
        planned_drops: 0,
        target_weight_kg: '',
        target_reps: null,
        target_rpe: null,
        rest_seconds: null,
      });
      renderZenithRoutineEditor();
    });
    setsHeader.appendChild(btnAddSet);
    setsBlock.appendChild(setsHeader);

    // Tabla de series
    const tableResp = el('div', { className: 'table-responsive mt-1 mb-2' });
    const setsTable = el('table', { className: 'table' });
    const thead = el('thead', {
      children: [
        el('tr', {
          children: [
            el('th', { text: 'Nº' }),
            el('th', { text: 'Tipo' }),
            el('th', { text: 'Clase' }),
            el('th', { text: 'Descensos' }),
            el('th', { text: 'Peso (kg)' }),
            el('th', { text: 'Reps' }),
            el('th', { text: 'RPE' }),
            el('th', { text: 'Descanso (s)' }),
            el('th', { className: 'text-right', text: 'Acciones' }),
          ],
        }),
      ],
    });
    const tbody = el('tbody');

    const setsList = slot.sets || [];
    if (setsList.length === 0) {
      tbody.appendChild(
        el('tr', {
          children: [el('td', { attrs: { colspan: '9' }, className: 'text-muted text-xs', text: 'Sin series planificadas en este hueco.' })],
        })
      );
    } else {
      setsList.forEach((set, setIdx) => {
        const row = el('tr', {
          className: 'set-row',
          attrs: { 'data-set-id': set.id || '' },
        });

        // Nº
        row.appendChild(el('td', { text: String(setIdx + 1) }));

        // Tipo (W, R, F)
        const tdType = el('td');
        const selType = el('select', { className: 'form-control form-control-sm set-type-select' });
        [
          { val: 'W', label: 'W (Calentamiento)' },
          { val: 'R', label: 'R (Trabajo)' },
          { val: 'F', label: 'F (Al fallo)' },
        ].forEach((item) => {
          const opt = el('option', { attrs: { value: item.val }, text: item.label });
          if (item.val === (set.set_type || 'R')) opt.selected = true;
          selType.appendChild(opt);
        });
        tdType.appendChild(selType);
        row.appendChild(tdType);

        // Clase (normal, dropset)
        const tdKind = el('td');
        const selKind = el('select', { className: 'form-control form-control-sm set-kind-select' });
        [
          { val: 'normal', label: 'Normal' },
          { val: 'dropset', label: 'Descendente' },
        ].forEach((item) => {
          const opt = el('option', { attrs: { value: item.val }, text: item.label });
          if (item.val === (set.set_kind || 'normal')) opt.selected = true;
          selKind.appendChild(opt);
        });
        tdKind.appendChild(selKind);
        row.appendChild(tdKind);

        // Descensos planificados
        const tdDrops = el('td');
        const dropsInput = el('input', {
          className: 'form-control form-control-sm set-drops-input font-mono',
          attrs: {
            type: 'number',
            min: '0',
            max: '14',
            value: set.planned_drops !== null && set.planned_drops !== undefined ? set.planned_drops : '0',
            style: 'width: 65px;',
          },
        });
        if (set.set_kind !== 'dropset') {
          dropsInput.disabled = true;
        }
        selKind.addEventListener('change', () => {
          if (selKind.value === 'dropset') {
            dropsInput.disabled = false;
            if (!dropsInput.value || dropsInput.value === '0') dropsInput.value = '1';
          } else {
            dropsInput.disabled = true;
            dropsInput.value = '0';
          }
        });
        tdDrops.appendChild(dropsInput);
        row.appendChild(tdDrops);

        // Peso objetivo (kg)
        const tdWeight = el('td');
        const weightVal = typeof set.target_weight_kg === 'number'
          ? formatWeightValue(set.target_weight_kg)
          : (set.target_weight_kg || '');
        const weightInput = el('input', {
          className: 'form-control form-control-sm set-weight-input font-mono',
          attrs: {
            type: 'text',
            placeholder: 'kg',
            value: weightVal,
            style: 'width: 80px;',
          },
        });
        tdWeight.appendChild(weightInput);
        row.appendChild(tdWeight);

        // Repeticiones objetivo
        const tdReps = el('td');
        const repsInput = el('input', {
          className: 'form-control form-control-sm set-reps-input font-mono',
          attrs: {
            type: 'number',
            min: '1',
            placeholder: 'Reps',
            value: set.target_reps !== null && set.target_reps !== undefined ? set.target_reps : '',
            style: 'width: 65px;',
          },
        });
        tdReps.appendChild(repsInput);
        row.appendChild(tdReps);

        // RPE objetivo
        const tdRpe = el('td');
        const rpeInput = el('input', {
          className: 'form-control form-control-sm set-rpe-input font-mono',
          attrs: {
            type: 'number',
            step: '0.1',
            min: '1',
            max: '10',
            placeholder: 'RPE',
            value: set.target_rpe !== null && set.target_rpe !== undefined ? set.target_rpe : '',
            style: 'width: 65px;',
          },
        });
        tdRpe.appendChild(rpeInput);
        row.appendChild(tdRpe);

        // Descanso en segundos
        const tdRest = el('td');
        const restInput = el('input', {
          className: 'form-control form-control-sm set-rest-input font-mono',
          attrs: {
            type: 'number',
            min: '0',
            max: '3600',
            placeholder: 'Seg',
            value: set.rest_seconds !== null && set.rest_seconds !== undefined ? set.rest_seconds : '',
            style: 'width: 70px;',
          },
        });
        tdRest.appendChild(restInput);
        row.appendChild(tdRest);

        // Acciones de serie
        const tdSetActions = el('td', { className: 'text-right' });
        const setActionsWrapper = el('div', { className: 'table-actions' });

        const btnSetUp = el('button', {
          className: 'btn btn-xs btn-outline',
          text: '↑',
          attrs: { type: 'button', title: 'Subir serie' },
        });
        if (setIdx === 0) btnSetUp.disabled = true;
        btnSetUp.addEventListener('click', () => {
          syncZenithRoutineDraftFromDOM();
          const tmp = zenithRoutineDraft.slots[slotIdx].sets[setIdx];
          zenithRoutineDraft.slots[slotIdx].sets[setIdx] = zenithRoutineDraft.slots[slotIdx].sets[setIdx - 1];
          zenithRoutineDraft.slots[slotIdx].sets[setIdx - 1] = tmp;
          renderZenithRoutineEditor();
        });
        setActionsWrapper.appendChild(btnSetUp);

        const btnSetDown = el('button', {
          className: 'btn btn-xs btn-outline',
          text: '↓',
          attrs: { type: 'button', title: 'Bajar serie' },
        });
        if (setIdx === setsList.length - 1) btnSetDown.disabled = true;
        btnSetDown.addEventListener('click', () => {
          syncZenithRoutineDraftFromDOM();
          const tmp = zenithRoutineDraft.slots[slotIdx].sets[setIdx];
          zenithRoutineDraft.slots[slotIdx].sets[setIdx] = zenithRoutineDraft.slots[slotIdx].sets[setIdx + 1];
          zenithRoutineDraft.slots[slotIdx].sets[setIdx + 1] = tmp;
          renderZenithRoutineEditor();
        });
        setActionsWrapper.appendChild(btnSetDown);

        const btnRemoveSet = el('button', {
          className: 'btn btn-xs btn-danger-outline',
          text: '×',
          attrs: { type: 'button', title: 'Quitar serie' },
        });
        btnRemoveSet.addEventListener('click', () => {
          syncZenithRoutineDraftFromDOM();
          zenithRoutineDraft.slots[slotIdx].sets.splice(setIdx, 1);
          renderZenithRoutineEditor();
        });
        setActionsWrapper.appendChild(btnRemoveSet);

        tdSetActions.appendChild(setActionsWrapper);
        row.appendChild(tdSetActions);
        tbody.appendChild(row);
      });
    }

    setsTable.appendChild(thead);
    setsTable.appendChild(tbody);
    tableResp.appendChild(setsTable);
    setsBlock.appendChild(tableResp);
    slotCard.appendChild(setsBlock);

    slotsContainer.appendChild(slotCard);
  });
}

function resetZenithRoutineEditor() {
  zenithRoutineDraft = {
    id: null,
    version: null,
    name: '',
    notes: '',
    slots: [],
  };
  clearFormErrors(document.getElementById('form-zenith-routine'));
  renderZenithRoutineEditor();
}

function setupZenithRoutineForms() {
  const form = document.getElementById('form-zenith-routine');
  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(form);

      syncZenithRoutineDraftFromDOM();

      const name = zenithRoutineDraft.name.trim();
      const notes = zenithRoutineDraft.notes.trim() || null;

      const slots = zenithRoutineDraft.slots.map((slot) => {
        const slotPayload = {
          notes: slot.notes ? slot.notes.trim() : null,
          options: (slot.options || []).filter(Boolean),
          sets: (slot.sets || []).map((s) => ({
            set_type: s.set_type || 'R',
            set_kind: s.set_kind || 'normal',
            planned_drops: s.set_kind === 'dropset' ? (parseInt(s.planned_drops, 10) || 0) : 0,
            target_weight_kg: parseWeight(s.target_weight_kg),
            target_reps: s.target_reps !== null && s.target_reps !== undefined && s.target_reps !== '' ? parseInt(s.target_reps, 10) : null,
            target_rpe: s.target_rpe !== null && s.target_rpe !== undefined && s.target_rpe !== '' ? parseFloat(String(s.target_rpe).replace(',', '.')) : null,
            rest_seconds: s.rest_seconds !== null && s.rest_seconds !== undefined && s.rest_seconds !== '' ? parseInt(s.rest_seconds, 10) : null,
          })),
        };

        if (zenithRoutineDraft.id && slot.id) {
          slotPayload.id = slot.id;
        }

        if (zenithRoutineDraft.id) {
          slotPayload.sets = slotPayload.sets.map((s, idx) => {
            if (slot.sets[idx]?.id) {
              s.id = slot.sets[idx].id;
            }
            return s;
          });
        }

        return slotPayload;
      });

      const payload = {
        name,
        notes,
        slots,
      };

      if (zenithRoutineDraft.id) {
        payload.version = zenithRoutineDraft.version;
        const res = await apiFetch(`/api/v1/zenith/routines/${zenithRoutineDraft.id}`, {
          method: 'PUT',
          body: payload,
        });

        if (res.ok) {
          showAlert('success', `Rutina "${name}" guardada correctamente.`);
          resetZenithRoutineEditor();
          loadZenithRoutines();
        } else if (res.status === 409) {
          // La rutina ha cambiado en otro sitio. Vuelve a cargarla. (apiFetch ya mostró el aviso claro)
          // No se pierde lo escrito
        } else if (res.status === 422) {
          setFormErrors(form, res.data?.errors);
        }
      } else {
        const res = await apiFetch('/api/v1/zenith/routines', {
          method: 'POST',
          body: payload,
        });

        if (res.ok) {
          showAlert('success', `Rutina "${name}" creada correctamente.`);
          resetZenithRoutineEditor();
          loadZenithRoutines();
        } else if (res.status === 422) {
          setFormErrors(form, res.data?.errors);
        }
      }
    });
  }

  document.getElementById('btn-zenith-routine-add-slot')?.addEventListener('click', () => {
    syncZenithRoutineDraftFromDOM();
    const firstExId = zenithAllExercisesCache.length > 0 ? zenithAllExercisesCache[0].id : '';
    zenithRoutineDraft.slots.push({
      id: null,
      notes: '',
      options: [firstExId],
      sets: [
        {
          id: null,
          set_type: 'R',
          set_kind: 'normal',
          planned_drops: 0,
          target_weight_kg: '',
          target_reps: null,
          target_rpe: null,
          rest_seconds: null,
        },
      ],
    });
    renderZenithRoutineEditor();
  });

  document.getElementById('btn-cancel-zenith-routine')?.addEventListener('click', resetZenithRoutineEditor);
}

// -----------------------------------------------------------------------------
// Zenith: Pantalla · Entrenar
// -----------------------------------------------------------------------------

let zenithCurrentWorkout = null;

async function loadZenithWorkout() {
  await loadZenithExercisesCache();

  const res = await apiFetch('/api/v1/zenith/workouts/current');
  if (res.status === 403) {
    return;
  }

  if (res.ok && res.data?.data) {
    zenithCurrentWorkout = res.data.data;
    if (!Array.isArray(zenithCurrentWorkout.exercises)) {
      zenithCurrentWorkout.exercises = [];
    }
    renderZenithWorkoutEditor();
  } else {
    zenithCurrentWorkout = null;
    await loadRoutinesForWorkoutStart();
    renderZenithWorkoutStartForm();
  }
}

async function loadRoutinesForWorkoutStart() {
  const select = document.getElementById('zenith-workout-start-routine');
  if (!select) return;

  clearNode(select);
  select.appendChild(el('option', { attrs: { value: '' }, text: '-- Sin rutina (sesión libre) --' }));

  const res = await apiFetch('/api/v1/zenith/routines?status=active');
  if (res.ok && Array.isArray(res.data?.data)) {
    res.data.data.forEach((rt) => {
      select.appendChild(el('option', { attrs: { value: rt.id }, text: rt.name }));
    });
  }
}

function renderZenithWorkoutStartForm() {
  const cardStart = document.getElementById('card-zenith-workout-start');
  const cardEditor = document.getElementById('card-zenith-workout-editor');
  if (cardStart) cardStart.classList.remove('hidden');
  if (cardEditor) cardEditor.classList.add('hidden');

  const form = document.getElementById('form-zenith-workout-start');
  if (form) {
    form.reset();
    clearFormErrors(form);
  }
}

function populateWorkoutAddExerciseSelect() {
  const select = document.getElementById('zenith-workout-add-exercise-select');
  if (!select) return;

  clearNode(select);
  select.appendChild(el('option', { attrs: { value: '' }, text: '-- Seleccionar ejercicio para añadir --' }));

  zenithAllExercisesCache.forEach((ex) => {
    select.appendChild(el('option', {
      attrs: { value: ex.id },
      text: `${ex.name} (${getMuscleLabel(ex.muscle_code)})`,
    }));
  });
}

function renderZenithWorkoutEditor() {
  if (!zenithCurrentWorkout) {
    renderZenithWorkoutStartForm();
    return;
  }

  const cardStart = document.getElementById('card-zenith-workout-start');
  const cardEditor = document.getElementById('card-zenith-workout-editor');
  if (cardStart) cardStart.classList.add('hidden');
  if (cardEditor) cardEditor.classList.remove('hidden');

  const idInput = document.getElementById('zenith-workout-id');
  const versionInput = document.getElementById('zenith-workout-version');
  const nameInput = document.getElementById('zenith-workout-name');
  const startedAtInput = document.getElementById('zenith-workout-started-at');
  const versionDisplay = document.getElementById('zenith-workout-version-display');
  const notesArea = document.getElementById('zenith-workout-notes');

  if (idInput) idInput.value = zenithCurrentWorkout.id || '';
  if (versionInput) versionInput.value = zenithCurrentWorkout.version !== null && zenithCurrentWorkout.version !== undefined ? zenithCurrentWorkout.version : '';
  if (nameInput) nameInput.value = zenithCurrentWorkout.name || '';
  if (startedAtInput) startedAtInput.value = formatDateTimeForInput(zenithCurrentWorkout.started_at);
  if (versionDisplay) versionDisplay.value = `v${zenithCurrentWorkout.version ?? 1}`;
  if (notesArea) notesArea.value = zenithCurrentWorkout.notes || '';

  populateWorkoutAddExerciseSelect();

  const container = document.getElementById('zenith-workout-exercises-container');
  if (!container) return;
  clearNode(container);

  const exercises = zenithCurrentWorkout.exercises || [];
  if (exercises.length === 0) {
    container.appendChild(el('p', {
      className: 'text-sm text-muted p-3 border-subtle',
      text: 'No hay ejercicios en este entrenamiento. Selecciona un ejercicio arriba y pulsa «+ Añadir ejercicio».',
    }));
    return;
  }

  exercises.forEach((ex, exIdx) => {
    const card = el('div', {
      className: 'workout-exercise-card',
      attrs: { 'data-exercise-idx': String(exIdx), 'data-exercise-id': ex.id || '' },
    });

    // Cabecera del ejercicio
    const header = el('div', { className: 'workout-exercise-header' });
    const titleBox = el('div');
    titleBox.appendChild(el('strong', { text: `${exIdx + 1}. ${ex.name}` }));
    titleBox.appendChild(el('span', {
      className: 'text-xs text-muted',
      text: ` (${getMuscleLabel(ex.muscle_code)} · ${getEquipmentLabel(ex.equipment_code)})`,
    }));
    header.appendChild(titleBox);

    const actions = el('div', { className: 'table-actions' });

    // Botón Subir
    const btnUp = el('button', {
      className: 'btn btn-xs btn-outline',
      text: '↑',
      attrs: { type: 'button', title: 'Subir ejercicio' },
    });
    if (exIdx === 0) btnUp.disabled = true;
    btnUp.addEventListener('click', () => {
      syncZenithWorkoutDraftFromDOM();
      const tmp = zenithCurrentWorkout.exercises[exIdx];
      zenithCurrentWorkout.exercises[exIdx] = zenithCurrentWorkout.exercises[exIdx - 1];
      zenithCurrentWorkout.exercises[exIdx - 1] = tmp;
      renderZenithWorkoutEditor();
    });
    actions.appendChild(btnUp);

    // Botón Bajar
    const btnDown = el('button', {
      className: 'btn btn-xs btn-outline',
      text: '↓',
      attrs: { type: 'button', title: 'Bajar ejercicio' },
    });
    if (exIdx === exercises.length - 1) btnDown.disabled = true;
    btnDown.addEventListener('click', () => {
      syncZenithWorkoutDraftFromDOM();
      const tmp = zenithCurrentWorkout.exercises[exIdx];
      zenithCurrentWorkout.exercises[exIdx] = zenithCurrentWorkout.exercises[exIdx + 1];
      zenithCurrentWorkout.exercises[exIdx + 1] = tmp;
      renderZenithWorkoutEditor();
    });
    actions.appendChild(btnDown);

    // Botón Quitar
    const btnRemove = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Quitar',
      attrs: { type: 'button', title: 'Quitar ejercicio' },
    });
    btnRemove.addEventListener('click', () => {
      syncZenithWorkoutDraftFromDOM();
      zenithCurrentWorkout.exercises.splice(exIdx, 1);
      renderZenithWorkoutEditor();
    });
    actions.appendChild(btnRemove);

    header.appendChild(actions);
    card.appendChild(header);

    // Notas del ejercicio
    const notesGroup = el('div', { className: 'form-group mb-2' });
    notesGroup.appendChild(el('label', { className: 'text-xs', text: 'Notas del ejercicio' }));
    const notesInput = el('textarea', {
      className: 'form-control form-control-sm workout-exercise-notes',
      attrs: { rows: '1', placeholder: 'Notas, sensaciones, ajuste...', maxlength: '1000' },
      text: ex.notes || '',
    });
    notesGroup.appendChild(notesInput);
    card.appendChild(notesGroup);

    // Tabla de series
    const tableResp = el('div', { className: 'table-responsive mb-2' });
    const table = el('table', { className: 'table' });
    table.appendChild(el('thead', {
      children: [
        el('tr', {
          children: [
            el('th', { text: 'Nº' }),
            el('th', { text: 'Tipo' }),
            el('th', { text: 'Clase' }),
            el('th', { text: 'Peso (kg)' }),
            el('th', { text: 'Reps' }),
            el('th', { text: 'Esfuerzo' }),
            el('th', { text: 'Esfuerzo obj.' }),
            el('th', { className: 'text-right', text: 'Acciones' }),
          ],
        }),
      ],
    }));

    const tbody = el('tbody');
    const setsList = ex.sets || [];

    if (setsList.length === 0) {
      tbody.appendChild(el('tr', {
        children: [el('td', { attrs: { colspan: '8' }, className: 'text-muted text-xs', text: 'Sin series registradas en este ejercicio.' })],
      }));
    } else {
      setsList.forEach((set, setIdx) => {
        const row = el('tr', {
          className: 'workout-set-row',
          attrs: { 'data-set-idx': String(setIdx), 'data-set-id': set.id || '' },
        });

        // Nº
        row.appendChild(el('td', { text: String(setIdx + 1) }));

        // Tipo (W, R, F)
        const tdType = el('td');
        const selType = el('select', { className: 'form-control form-control-sm workout-set-type-select' });
        [
          { val: 'W', label: 'W (Calentamiento)' },
          { val: 'R', label: 'R (Trabajo)' },
          { val: 'F', label: 'F (Al fallo)' },
        ].forEach((item) => {
          const opt = el('option', { attrs: { value: item.val }, text: item.label });
          if (item.val === (set.set_type || 'R')) opt.selected = true;
          selType.appendChild(opt);
        });
        tdType.appendChild(selType);
        row.appendChild(tdType);

        // Clase (normal, dropset)
        const tdKind = el('td');
        const selKind = el('select', { className: 'form-control form-control-sm workout-set-kind-select' });
        [
          { val: 'normal', label: 'Normal' },
          { val: 'dropset', label: 'Descendente' },
        ].forEach((item) => {
          const opt = el('option', { attrs: { value: item.val }, text: item.label });
          if (item.val === (set.set_kind || 'normal')) opt.selected = true;
          selKind.appendChild(opt);
        });

        selKind.addEventListener('change', () => {
          syncZenithWorkoutDraftFromDOM();
          if (selKind.value === 'dropset') {
            if (set.set_type === 'W') set.set_type = 'R';
            if (!Array.isArray(set.drops)) set.drops = [];
            if (set.drops.length === 0) {
              set.drops.push({ id: null, weight_kg: '', reps: '', rpe: '', target_rpe: '' });
            }
          }
          renderZenithWorkoutEditor();
        });

        selType.addEventListener('change', () => {
          if (selType.value === 'W' && selKind.value === 'dropset') {
            selKind.value = 'normal';
            syncZenithWorkoutDraftFromDOM();
            renderZenithWorkoutEditor();
          }
        });

        tdKind.appendChild(selKind);
        row.appendChild(tdKind);

        // Peso en kg
        const tdWeight = el('td');
        const weightVal = typeof set.weight_kg === 'number'
          ? formatWeightValue(set.weight_kg)
          : (set.weight_kg ?? '');
        const inputWeight = el('input', {
          className: 'form-control form-control-sm workout-set-weight-input font-mono',
          attrs: {
            type: 'text',
            placeholder: 'kg',
            value: weightVal,
            style: 'width: 80px;',
          },
        });
        tdWeight.appendChild(inputWeight);
        row.appendChild(tdWeight);

        // Reps
        const tdReps = el('td');
        const inputReps = el('input', {
          className: 'form-control form-control-sm workout-set-reps-input font-mono',
          attrs: {
            type: 'number',
            min: '0',
            placeholder: 'Reps',
            value: set.reps !== null && set.reps !== undefined ? String(set.reps) : '',
            style: 'width: 70px;',
          },
        });
        tdReps.appendChild(inputReps);
        row.appendChild(tdReps);

        // Esfuerzo (RPE)
        const tdRpe = el('td');
        const inputRpe = el('input', {
          className: 'form-control form-control-sm workout-set-rpe-input font-mono',
          attrs: {
            type: 'number',
            step: '0.1',
            min: '0',
            max: '10',
            placeholder: 'RPE',
            value: set.rpe !== null && set.rpe !== undefined ? String(set.rpe) : '',
            style: 'width: 65px;',
          },
        });
        tdRpe.appendChild(inputRpe);
        row.appendChild(tdRpe);

        // Esfuerzo objetivo
        const tdTargetRpe = el('td');
        const inputTargetRpe = el('input', {
          className: 'form-control form-control-sm workout-set-target-rpe-input font-mono',
          attrs: {
            type: 'number',
            step: '0.1',
            min: '0',
            max: '10',
            placeholder: 'Obj',
            value: set.target_rpe !== null && set.target_rpe !== undefined ? String(set.target_rpe) : '',
            style: 'width: 65px;',
          },
        });
        tdTargetRpe.appendChild(inputTargetRpe);
        row.appendChild(tdTargetRpe);

        // Acciones de serie (Quitar serie)
        const tdSetActions = el('td', { className: 'text-right' });
        const btnRemoveSet = el('button', {
          className: 'btn btn-xs btn-danger-outline',
          text: '×',
          attrs: { type: 'button', title: 'Quitar serie' },
        });
        btnRemoveSet.addEventListener('click', () => {
          syncZenithWorkoutDraftFromDOM();
          ex.sets.splice(setIdx, 1);
          renderZenithWorkoutEditor();
        });
        tdSetActions.appendChild(btnRemoveSet);
        row.appendChild(tdSetActions);

        tbody.appendChild(row);

        // Si es descendente (dropset), mostrar descensos
        if (set.set_kind === 'dropset') {
          const dropsRow = el('tr', { className: 'workout-drops-subrow' });
          const tdDropsCol = el('td', { attrs: { colspan: '8' } });

          const dropsBox = el('div', { className: 'workout-drops-box' });
          const dropsHeader = el('div', { className: 'flex-between mb-1' });
          dropsHeader.appendChild(el('span', {
            className: 'text-xs text-muted',
            style: 'font-weight: 700;',
            text: `Descensos de la serie ${setIdx + 1} (máximo 14):`,
          }));

          const dropsList = set.drops || [];
          const btnAddDrop = el('button', {
            className: 'btn btn-xs btn-outline',
            text: '+ Añadir descenso',
            attrs: { type: 'button' },
          });
          if (dropsList.length >= 14) btnAddDrop.disabled = true;
          btnAddDrop.addEventListener('click', () => {
            syncZenithWorkoutDraftFromDOM();
            if (set.drops.length < 14) {
              set.drops.push({ id: null, weight_kg: '', reps: '', rpe: '', target_rpe: '' });
              renderZenithWorkoutEditor();
            }
          });
          dropsHeader.appendChild(btnAddDrop);
          dropsBox.appendChild(dropsHeader);

          if (dropsList.length === 0) {
            dropsBox.appendChild(el('div', {
              className: 'text-xs text-muted',
              text: 'No hay descensos configurados. Pulsa «+ Añadir descenso».',
            }));
          } else {
            dropsList.forEach((drop, dropIdx) => {
              const dropRow = el('div', {
                className: 'workout-drop-row',
                attrs: { 'data-drop-idx': String(dropIdx), 'data-drop-id': drop.id || '' },
              });

              dropRow.appendChild(el('span', { className: 'text-xs font-mono', text: `D${dropIdx + 1}:` }));

              // Peso descenso
              const dropWeightVal = typeof drop.weight_kg === 'number'
                ? formatWeightValue(drop.weight_kg)
                : (drop.weight_kg ?? '');
              const inputDropWeight = el('input', {
                className: 'form-control form-control-sm drop-weight-input font-mono',
                attrs: {
                  type: 'text',
                  placeholder: 'Peso kg',
                  value: dropWeightVal,
                  style: 'width: 85px;',
                },
              });
              dropRow.appendChild(inputDropWeight);

              // Reps descenso
              const inputDropReps = el('input', {
                className: 'form-control form-control-sm drop-reps-input font-mono',
                attrs: {
                  type: 'number',
                  min: '0',
                  placeholder: 'Reps',
                  value: drop.reps !== null && drop.reps !== undefined ? String(drop.reps) : '',
                  style: 'width: 70px;',
                },
              });
              dropRow.appendChild(inputDropReps);

              // RPE descenso
              const inputDropRpe = el('input', {
                className: 'form-control form-control-sm drop-rpe-input font-mono',
                attrs: {
                  type: 'number',
                  step: '0.1',
                  min: '0',
                  max: '10',
                  placeholder: 'RPE',
                  value: drop.rpe !== null && drop.rpe !== undefined ? String(drop.rpe) : '',
                  style: 'width: 65px;',
                },
              });
              dropRow.appendChild(inputDropRpe);

              // Quitar descenso
              const btnRemoveDrop = el('button', {
                className: 'btn btn-xs btn-danger-outline',
                text: '×',
                attrs: { type: 'button', title: 'Quitar descenso' },
              });
              btnRemoveDrop.addEventListener('click', () => {
                syncZenithWorkoutDraftFromDOM();
                set.drops.splice(dropIdx, 1);
                renderZenithWorkoutEditor();
              });
              dropRow.appendChild(btnRemoveDrop);

              dropsBox.appendChild(dropRow);
            });
          }

          tdDropsCol.appendChild(dropsBox);
          dropsRow.appendChild(tdDropsCol);
          tbody.appendChild(dropsRow);
        }
      });
    }

    table.appendChild(tbody);
    tableResp.appendChild(table);
    card.appendChild(tableResp);

    // Botones bajo la tabla: Añadir serie y Ver la última vez
    const footerButtons = el('div', { className: 'flex-between' });

    const btnAddSet = el('button', {
      className: 'btn btn-xs btn-outline',
      text: '+ Añadir serie',
      attrs: { type: 'button' },
    });
    btnAddSet.addEventListener('click', () => {
      syncZenithWorkoutDraftFromDOM();
      ex.sets.push({
        id: null,
        set_type: 'R',
        set_kind: 'normal',
        weight_kg: '',
        reps: '',
        rpe: '',
        target_rpe: '',
        drops: [],
      });
      renderZenithWorkoutEditor();
    });
    footerButtons.appendChild(btnAddSet);

    const lastTimeBox = el('div', { className: 'workout-last-time-box hidden' });

    const btnLastTime = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Ver la última vez',
      attrs: { type: 'button' },
    });
    btnLastTime.addEventListener('click', async () => {
      if (!lastTimeBox.classList.contains('hidden')) {
        lastTimeBox.classList.add('hidden');
        return;
      }

      clearNode(lastTimeBox);
      lastTimeBox.appendChild(el('p', { className: 'text-xs text-muted mb-0', text: 'Consultando última sesión...' }));
      lastTimeBox.classList.remove('hidden');

      const res = await apiFetch(`/api/v1/zenith/exercises/${ex.exercise_id}/last`);
      clearNode(lastTimeBox);

      if (!res.ok) {
        lastTimeBox.appendChild(el('p', { className: 'text-xs text-danger mb-0', text: 'Error al consultar el registro anterior.' }));
        return;
      }

      const lastData = res.data?.data;
      if (!lastData) {
        lastTimeBox.appendChild(el('p', { className: 'text-xs text-muted mb-0', text: 'No hay sesiones anteriores para este ejercicio.' }));
        return;
      }

      const setsArray = Array.isArray(lastData) ? lastData : (lastData.sets || []);
      if (setsArray.length === 0) {
        lastTimeBox.appendChild(el('p', { className: 'text-xs text-muted mb-0', text: 'La última sesión no tuvo series completadas.' }));
        return;
      }

      const lastTitleBar = el('div', { className: 'flex-between mb-1' });
      lastTitleBar.appendChild(el('span', {
        className: 'text-xs',
        style: 'font-weight: 700;',
        text: `Última vez realizada${lastData.local_date ? ` (${lastData.local_date})` : ''}:`,
      }));
      const btnCloseLast = el('button', {
        className: 'btn-close',
        text: '×',
        attrs: { type: 'button' },
      });
      btnCloseLast.addEventListener('click', () => lastTimeBox.classList.add('hidden'));
      lastTitleBar.appendChild(btnCloseLast);
      lastTimeBox.appendChild(lastTitleBar);

      const tResp = el('div', { className: 'table-responsive' });
      const t = el('table', { className: 'table table-sm' });
      t.appendChild(el('thead', {
        children: [
          el('tr', {
            children: [
              el('th', { text: 'Nº' }),
              el('th', { text: 'Tipo' }),
              el('th', { text: 'Clase' }),
              el('th', { text: 'Peso' }),
              el('th', { text: 'Reps' }),
              el('th', { text: 'RPE' }),
            ],
          }),
        ],
      }));

      const tbd = el('tbody');
      setsArray.forEach((ls, lsIdx) => {
        const r = el('tr', {
          children: [
            el('td', { text: String(lsIdx + 1) }),
            el('td', { text: ls.set_type || 'R' }),
            el('td', { text: ls.set_kind === 'dropset' ? 'Descendente' : 'Normal' }),
            el('td', { className: 'font-mono', text: formatWeight(ls.weight_kg) }),
            el('td', { className: 'font-mono', text: ls.reps !== null && ls.reps !== undefined ? String(ls.reps) : '—' }),
            el('td', { className: 'font-mono', text: ls.rpe !== null && ls.rpe !== undefined ? String(ls.rpe) : '—' }),
          ],
        });
        tbd.appendChild(r);

        if (ls.set_kind === 'dropset' && Array.isArray(ls.drops)) {
          ls.drops.forEach((ld, ldIdx) => {
            tbd.appendChild(el('tr', {
              className: 'subrow-drops',
              children: [
                el('td', { className: 'text-xs text-muted', text: `↳ D${ldIdx + 1}` }),
                el('td', { className: 'text-xs text-muted', text: 'Descenso' }),
                el('td', { text: '—' }),
                el('td', { className: 'font-mono text-xs', text: formatWeight(ld.weight_kg) }),
                el('td', { className: 'font-mono text-xs', text: ld.reps !== null && ld.reps !== undefined ? String(ld.reps) : '—' }),
                el('td', { className: 'font-mono text-xs', text: ld.rpe !== null && ld.rpe !== undefined ? String(ld.rpe) : '—' }),
              ],
            }));
          });
        }
      });

      t.appendChild(tbd);
      tResp.appendChild(t);
      lastTimeBox.appendChild(tResp);
    });
    footerButtons.appendChild(btnLastTime);

    card.appendChild(footerButtons);
    card.appendChild(lastTimeBox);

    container.appendChild(card);
  });
}

function syncZenithWorkoutDraftFromDOM() {
  if (!zenithCurrentWorkout) return;

  zenithCurrentWorkout.name = document.getElementById('zenith-workout-name')?.value || '';
  zenithCurrentWorkout.notes = document.getElementById('zenith-workout-notes')?.value || '';
  const startedAtInput = document.getElementById('zenith-workout-started-at');
  if (startedAtInput?.value) {
    zenithCurrentWorkout.started_at = startedAtInput.value;
  }

  const container = document.getElementById('zenith-workout-exercises-container');
  if (!container) return;

  const cardElements = container.querySelectorAll('.workout-exercise-card');
  cardElements.forEach((card, exIdx) => {
    if (!zenithCurrentWorkout.exercises[exIdx]) return;
    const ex = zenithCurrentWorkout.exercises[exIdx];

    const notesArea = card.querySelector('.workout-exercise-notes');
    if (notesArea) ex.notes = notesArea.value;

    const setRows = card.querySelectorAll('.workout-set-row');
    setRows.forEach((row, setIdx) => {
      if (!ex.sets[setIdx]) return;
      const s = ex.sets[setIdx];

      const selType = row.querySelector('.workout-set-type-select');
      const selKind = row.querySelector('.workout-set-kind-select');
      const inWeight = row.querySelector('.workout-set-weight-input');
      const inReps = row.querySelector('.workout-set-reps-input');
      const inRpe = row.querySelector('.workout-set-rpe-input');
      const inTargetRpe = row.querySelector('.workout-set-target-rpe-input');

      if (selType) s.set_type = selType.value;
      if (selKind) s.set_kind = selKind.value;
      if (inWeight) s.weight_kg = inWeight.value;
      if (inReps) s.reps = inReps.value;
      if (inRpe) s.rpe = inRpe.value;
      if (inTargetRpe) s.target_rpe = inTargetRpe.value;
    });

    const dropsSubrows = card.querySelectorAll('.workout-drops-subrow');
    dropsSubrows.forEach((subrow) => {
      const prevSetRow = subrow.previousElementSibling;
      if (!prevSetRow) return;
      const setIdx = parseInt(prevSetRow.getAttribute('data-set-idx'), 10);
      if (isNaN(setIdx) || !ex.sets[setIdx]) return;
      const s = ex.sets[setIdx];

      const dropRows = subrow.querySelectorAll('.workout-drop-row');
      dropRows.forEach((dropRow, dropIdx) => {
        if (!s.drops || !s.drops[dropIdx]) return;
        const d = s.drops[dropIdx];
        const inDropWeight = dropRow.querySelector('.drop-weight-input');
        const inDropReps = dropRow.querySelector('.drop-reps-input');
        const inDropRpe = dropRow.querySelector('.drop-rpe-input');

        if (inDropWeight) d.weight_kg = inDropWeight.value;
        if (inDropReps) d.reps = inDropReps.value;
        if (inDropRpe) d.rpe = inDropRpe.value;
      });
    });
  });
}

function buildWorkoutPayload() {
  const startedAtVal = document.getElementById('zenith-workout-started-at')?.value;
  return {
    version: zenithCurrentWorkout.version,
    name: (zenithCurrentWorkout.name || '').trim() || null,
    notes: (zenithCurrentWorkout.notes || '').trim() || null,
    started_at: startedAtVal ? toIsoWithTimezone(startedAtVal) : toIsoWithTimezone(zenithCurrentWorkout.started_at),
    exercises: (zenithCurrentWorkout.exercises || []).map((ex) => {
      const exObj = {
        exercise_id: ex.exercise_id,
        notes: (ex.notes || '').trim() || null,
        sets: (ex.sets || []).map((s) => {
          const isDropset = s.set_kind === 'dropset';
          const setObj = {
            set_type: isDropset && s.set_type === 'W' ? 'R' : (s.set_type || 'R'),
            set_kind: s.set_kind || 'normal',
            weight_kg: parseWeight(s.weight_kg),
            reps: s.reps !== null && s.reps !== undefined && String(s.reps).trim() !== '' ? parseInt(String(s.reps).trim(), 10) : null,
            rpe: s.rpe !== null && s.rpe !== undefined && String(s.rpe).trim() !== '' ? parseFloat(String(s.rpe).replace(',', '.')) : null,
            target_rpe: s.target_rpe !== null && s.target_rpe !== undefined && String(s.target_rpe).trim() !== '' ? parseFloat(String(s.target_rpe).replace(',', '.')) : null,
          };
          if (s.id) setObj.id = s.id;
          if (isDropset) {
            setObj.drops = (s.drops || []).slice(0, 14).map((d) => {
              const dropObj = {
                weight_kg: parseWeight(d.weight_kg),
                reps: d.reps !== null && d.reps !== undefined && String(d.reps).trim() !== '' ? parseInt(String(d.reps).trim(), 10) : null,
                rpe: d.rpe !== null && d.rpe !== undefined && String(d.rpe).trim() !== '' ? parseFloat(String(d.rpe).replace(',', '.')) : null,
                target_rpe: d.target_rpe !== null && d.target_rpe !== undefined && String(d.target_rpe).trim() !== '' ? parseFloat(String(d.target_rpe).replace(',', '.')) : null,
              };
              if (d.id) dropObj.id = d.id;
              return dropObj;
            });
          } else {
            setObj.drops = [];
          }
          return setObj;
        }),
      };
      if (ex.id) exObj.id = ex.id;
      return exObj;
    }),
  };
}

async function saveZenithWorkout() {
  if (!zenithCurrentWorkout || !zenithCurrentWorkout.id) return;
  syncZenithWorkoutDraftFromDOM();

  const form = document.getElementById('form-zenith-workout-editor');
  clearFormErrors(form);

  const payload = buildWorkoutPayload();
  const res = await apiFetch(`/api/v1/zenith/workouts/${zenithCurrentWorkout.id}`, {
    method: 'PUT',
    body: payload,
  });

  if (res.ok && res.data?.data) {
    showAlert('success', 'Entrenamiento guardado correctamente.');
    zenithCurrentWorkout = res.data.data;
    if (!Array.isArray(zenithCurrentWorkout.exercises)) zenithCurrentWorkout.exercises = [];
    renderZenithWorkoutEditor();
  } else if (res.status === 409) {
    // apiFetch ya mostró aviso: "El entrenamiento ha cambiado en otro sitio. Vuelve a cargarlo."
    // No se pierde lo escrito
  } else if (res.status === 422) {
    setFormErrors(form, res.data?.errors);
  }
}

async function completeZenithWorkout() {
  if (!zenithCurrentWorkout || !zenithCurrentWorkout.id) return;
  syncZenithWorkoutDraftFromDOM();

  const form = document.getElementById('form-zenith-workout-editor');
  clearFormErrors(form);

  const payload = buildWorkoutPayload();
  const saveRes = await apiFetch(`/api/v1/zenith/workouts/${zenithCurrentWorkout.id}`, {
    method: 'PUT',
    body: payload,
  });

  if (!saveRes.ok) {
    if (saveRes.status === 409) {
      // apiFetch ya mostró aviso de versión
    } else if (saveRes.status === 422) {
      setFormErrors(form, saveRes.data?.errors);
    }
    return;
  }

  const updatedWorkout = saveRes.data.data;
  zenithCurrentWorkout = updatedWorkout;

  const compRes = await apiFetch(`/api/v1/zenith/workouts/${updatedWorkout.id}/complete`, {
    method: 'POST',
    body: { version: updatedWorkout.version },
  });

  if (compRes.ok) {
    showAlert('success', 'Entrenamiento terminado.');
    showPersonalBestsOnComplete(compRes.data?.meta?.personal_bests);
    zenithCurrentWorkout = null;
    renderZenithWorkoutStartForm();
    await loadRoutinesForWorkoutStart();
  } else if (compRes.status === 409) {
    // apiFetch ya mostró aviso de versión
  } else if (compRes.status === 422) {
    showAlert('warning', compRes.data?.message || 'No hay ninguna serie completada.');
  }
}

async function cancelZenithWorkout() {
  if (!zenithCurrentWorkout || !zenithCurrentWorkout.id) return;
  if (!confirm('¿Descartar el entrenamiento en curso? Se perderán todos los datos no guardados.')) {
    return;
  }

  const res = await apiFetch(`/api/v1/zenith/workouts/${zenithCurrentWorkout.id}/cancel`, {
    method: 'POST',
  });

  if (res.ok || res.status === 200) {
    showAlert('info', 'Entrenamiento descartado.');
    zenithCurrentWorkout = null;
    renderZenithWorkoutStartForm();
    await loadRoutinesForWorkoutStart();
  }
}

function showPersonalBestsOnComplete(pbs) {
  const cardPbs = document.getElementById('card-zenith-workout-pbs');
  const container = document.getElementById('zenith-workout-pbs-content');
  if (!cardPbs || !container) return;

  clearNode(container);

  if (!Array.isArray(pbs) || pbs.length === 0) {
    container.appendChild(el('p', {
      className: 'text-sm text-muted p-3',
      text: 'Entrenamiento completado con éxito. No se han superado marcas personales en esta sesión.',
    }));
  } else {
    const list = el('div', { className: 'details-list' });
    pbs.forEach((pb) => {
      const kindLabel = pb.kind === 'max_weight' ? 'Peso máximo' : '1RM estimada';
      const curVal = formatWeight(pb.value_kg);
      const prevVal = pb.previous_value_kg !== null && pb.previous_value_kg !== undefined
        ? formatWeight(pb.previous_value_kg)
        : 'Sin marca previa';

      const row = el('div', {
        className: 'detail-row',
        children: [
          el('div', {
            className: 'detail-label',
            children: [
              el('strong', { text: pb.name || 'Ejercicio' }),
              el('div', { className: 'text-xs text-muted', text: kindLabel }),
            ],
          }),
          el('div', {
            className: 'detail-value',
            children: [
              el('strong', { className: 'text-success font-mono', text: curVal }),
              el('span', { className: 'text-xs text-muted', text: ` (anterior: ${prevVal})` }),
            ],
          }),
        ],
      });
      list.appendChild(row);
    });
    container.appendChild(list);
  }

  cardPbs.classList.remove('hidden');
  cardPbs.scrollIntoView({ behavior: 'smooth' });
}

function setupZenithWorkoutForms() {
  const formStart = document.getElementById('form-zenith-workout-start');
  if (formStart) {
    formStart.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(formStart);

      const name = document.getElementById('zenith-workout-start-name')?.value.trim() || undefined;
      const routine_id = document.getElementById('zenith-workout-start-routine')?.value || undefined;

      const payload = {};
      if (name) payload.name = name;
      if (routine_id) payload.routine_id = routine_id;

      const res = await apiFetch('/api/v1/zenith/workouts', {
        method: 'POST',
        body: payload,
      });

      if (res.ok && res.data?.data) {
        showAlert('success', 'Entrenamiento iniciado.');
        zenithCurrentWorkout = res.data.data;
        if (!Array.isArray(zenithCurrentWorkout.exercises)) zenithCurrentWorkout.exercises = [];
        renderZenithWorkoutEditor();
      } else if (res.status === 409) {
        showAlert('info', 'Ya hay una sesión en curso. Se ha cargado el entrenamiento activo.');
        const curRes = await apiFetch('/api/v1/zenith/workouts/current');
        if (curRes.ok && curRes.data?.data) {
          zenithCurrentWorkout = curRes.data.data;
          if (!Array.isArray(zenithCurrentWorkout.exercises)) zenithCurrentWorkout.exercises = [];
          renderZenithWorkoutEditor();
        }
      } else if (res.status === 422) {
        setFormErrors(formStart, res.data?.errors);
      }
    });
  }

  document.getElementById('btn-zenith-workout-add-exercise')?.addEventListener('click', () => {
    const select = document.getElementById('zenith-workout-add-exercise-select');
    const exId = select?.value;
    if (!exId) {
      showAlert('warning', 'Selecciona un ejercicio del catálogo para añadirlo.');
      return;
    }

    const exMeta = zenithAllExercisesCache.find((e) => e.id === exId);
    if (!exMeta) return;

    syncZenithWorkoutDraftFromDOM();

    if (!Array.isArray(zenithCurrentWorkout.exercises)) {
      zenithCurrentWorkout.exercises = [];
    }

    zenithCurrentWorkout.exercises.push({
      id: null,
      exercise_id: exMeta.id,
      name: exMeta.name,
      muscle_code: exMeta.muscle_code,
      equipment_code: exMeta.equipment_code,
      notes: '',
      sets: [
        {
          id: null,
          set_type: 'R',
          set_kind: 'normal',
          weight_kg: '',
          reps: '',
          rpe: '',
          target_rpe: '',
          drops: [],
        },
      ],
    });

    renderZenithWorkoutEditor();
  });

  document.getElementById('btn-zenith-workout-save')?.addEventListener('click', saveZenithWorkout);
  document.getElementById('btn-zenith-workout-complete')?.addEventListener('click', completeZenithWorkout);
  document.getElementById('btn-zenith-workout-cancel')?.addEventListener('click', cancelZenithWorkout);

  document.getElementById('btn-refresh-zenith-workout')?.addEventListener('click', () => {
    if (confirm('¿Recargar el entrenamiento desde el servidor? Se perderán los cambios locales no guardados.')) {
      loadZenithWorkout();
    }
  });

  document.getElementById('btn-close-zenith-workout-pbs')?.addEventListener('click', () => {
    document.getElementById('card-zenith-workout-pbs')?.classList.add('hidden');
  });
}

// -----------------------------------------------------------------------------
// Zenith: Pantalla · Historial
// -----------------------------------------------------------------------------

async function loadHistoryFilterOptions() {
  const selRoutine = document.getElementById('filter-zenith-history-routine');
  if (selRoutine && selRoutine.options.length <= 1) {
    const res = await apiFetch('/api/v1/zenith/routines?status=all');
    if (res.ok && Array.isArray(res.data?.data)) {
      res.data.data.forEach((rt) => {
        selRoutine.appendChild(el('option', { attrs: { value: rt.id }, text: rt.name }));
      });
    }
  }

  const selExercise = document.getElementById('filter-zenith-history-exercise');
  if (selExercise && selExercise.options.length <= 1) {
    await loadZenithExercisesCache();
    zenithAllExercisesCache.forEach((ex) => {
      selExercise.appendChild(el('option', {
        attrs: { value: ex.id },
        text: `${ex.name} (${getMuscleLabel(ex.muscle_code)})`,
      }));
    });
  }
}

async function loadZenithHistory(page = 1) {
  state.pagination.zenithHistory.page = page;
  const tbody = document.getElementById('tbody-zenith-history');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(el('tr', {
    children: [el('td', { attrs: { colspan: '8' }, text: 'Cargando historial de entrenamientos...' })],
  }));

  await loadHistoryFilterOptions();

  const sessionType = document.getElementById('filter-zenith-history-type')?.value || '';
  const from = document.getElementById('filter-zenith-history-from')?.value || '';
  const to = document.getElementById('filter-zenith-history-to')?.value || '';
  const routineId = document.getElementById('filter-zenith-history-routine')?.value || '';
  const exerciseId = document.getElementById('filter-zenith-history-exercise')?.value || '';

  const params = new URLSearchParams({ page: String(page), per_page: '20' });
  if (sessionType) params.append('session_type', sessionType);
  if (from) params.append('from', from);
  if (to) params.append('to', to);
  if (routineId) params.append('routine_id', routineId);
  if (exerciseId) params.append('exercise_id', exerciseId);

  const res = await apiFetch(`/api/v1/zenith/workouts?${params.toString()}`);
  clearNode(tbody);

  if (res.status === 403) {
    tbody.appendChild(el('tr', {
      children: [el('td', {
        attrs: { colspan: '8' },
        className: 'text-warning',
        text: 'Esta cuenta no tiene Zenith activado. Actívalo en Aplicaciones.',
      })],
    }));
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(el('tr', {
      children: [el('td', { attrs: { colspan: '8' }, text: 'Error al consultar el historial de entrenamientos.' })],
    }));
    return;
  }

  const entries = res.data.data;
  const meta = res.data.meta || { current_page: 1, last_page: 1, total: entries.length };
  state.pagination.zenithHistory.lastPage = meta.last_page;

  const pageInfo = document.getElementById('zenith-history-page-info');
  const prevBtn = document.getElementById('zenith-history-prev-btn');
  const nextBtn = document.getElementById('zenith-history-next-btn');

  if (pageInfo) pageInfo.textContent = `Página ${meta.current_page} de ${meta.last_page} (Total: ${meta.total} entrenamientos)`;
  if (prevBtn) prevBtn.disabled = meta.current_page <= 1;
  if (nextBtn) nextBtn.disabled = meta.current_page >= meta.last_page;

  if (entries.length === 0) {
    tbody.appendChild(el('tr', {
      children: [el('td', { attrs: { colspan: '8' }, text: 'No se encontraron sesiones completadas con los filtros indicados.' })],
    }));
    return;
  }

  entries.forEach((w) => {
    const tr = el('tr');

    const tdDate = el('td', {
      children: [
        el('strong', { text: w.local_date || '—' }),
        el('div', { className: 'text-xs text-muted', text: formatDate(w.started_at) }),
      ],
    });

    const tdName = el('td', {
      children: [
        el('strong', { text: w.name || 'Sin nombre' }),
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${w.id}` }),
      ],
    });

    const isCardio = w.session_type === 'cardio';
    const tdType = el('td', {
      children: [createBadge(isCardio ? 'info' : 'active', isCardio ? 'Cardio' : 'Fuerza')],
    });

    const tdDuration = el('td', {
      children: [el('span', { className: 'font-mono', text: formatDurationHMM(w.duration_seconds) })],
    });

    const tdVolume = el('td', {
      children: [el('span', { className: 'font-mono', text: !isCardio && w.total_volume_kg !== null && w.total_volume_kg !== undefined ? formatWeight(w.total_volume_kg) : '—' })],
    });

    const tdSets = el('td', {
      text: !isCardio && w.completed_sets_count !== null && w.completed_sets_count !== undefined ? String(w.completed_sets_count) : '—',
    });

    const tdExercises = el('td', {
      text: !isCardio && w.exercises_count !== null && w.exercises_count !== undefined ? String(w.exercises_count) : '—',
    });

    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    const btnView = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Ver',
      attrs: { type: 'button' },
    });
    btnView.addEventListener('click', () => loadZenithWorkoutDetail(w.id));
    actionsWrapper.appendChild(btnView);

    const btnDelete = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Eliminar',
      attrs: { type: 'button' },
    });
    btnDelete.addEventListener('click', async () => {
      if (!confirm(`¿Eliminar la sesión "${w.name || w.id}"? Esta acción recalcula las marcas personales de sus ejercicios.`)) return;
      const r = await apiFetch(`/api/v1/zenith/workouts/${w.id}`, { method: 'DELETE' });
      if (r.ok || r.status === 204) {
        showAlert('info', `Sesión "${w.name || w.id}" eliminada.`);
        const detailCard = document.getElementById('card-zenith-workout-detail');
        if (detailCard && detailCard.getAttribute('data-loaded-id') === w.id) {
          detailCard.classList.add('hidden');
        }
        loadZenithHistory(state.pagination.zenithHistory.page);
      }
    });
    actionsWrapper.appendChild(btnDelete);

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdDate);
    tr.appendChild(tdName);
    tr.appendChild(tdType);
    tr.appendChild(tdDuration);
    tr.appendChild(tdVolume);
    tr.appendChild(tdSets);
    tr.appendChild(tdExercises);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

async function loadZenithWorkoutDetail(workoutId) {
  const card = document.getElementById('card-zenith-workout-detail');
  const container = document.getElementById('zenith-workout-detail-body');
  const subtitle = document.getElementById('zenith-workout-detail-subtitle');
  if (!card || !container) return;

  card.setAttribute('data-loaded-id', workoutId);
  card.classList.remove('hidden');
  clearNode(container);
  container.appendChild(el('p', { className: 'text-sm text-muted p-3', text: 'Cargando detalle de la sesión...' }));
  card.scrollIntoView({ behavior: 'smooth' });

  const res = await apiFetch(`/api/v1/zenith/workouts/${workoutId}`);
  clearNode(container);

  if (!res.ok || !res.data?.data) {
    container.appendChild(el('p', { className: 'text-danger p-3', text: 'No se pudo cargar el detalle de la sesión.' }));
    return;
  }

  const w = res.data.data;
  if (subtitle) {
    subtitle.textContent = `${w.name || 'Sesión'} · ${w.local_date || ''} (${w.session_type === 'cardio' ? 'Cardio' : 'Fuerza'})`;
  }

  const headerDetails = el('div', { className: 'details-list mb-3' });

  headerDetails.appendChild(el('div', {
    className: 'detail-row',
    children: [
      el('div', { className: 'detail-label', text: 'Tipo de sesión' }),
      el('div', { className: 'detail-value', text: w.session_type === 'cardio' ? 'Cardio' : 'Fuerza' }),
    ],
  }));

  headerDetails.appendChild(el('div', {
    className: 'detail-row',
    children: [
      el('div', { className: 'detail-label', text: 'Inicio y fin' }),
      el('div', { className: 'detail-value', text: `${formatDate(w.started_at)} — ${formatDate(w.completed_at)}` }),
    ],
  }));

  headerDetails.appendChild(el('div', {
    className: 'detail-row',
    children: [
      el('div', { className: 'detail-label', text: 'Duración' }),
      el('div', { className: 'detail-value font-mono', text: formatDurationHMM(w.duration_seconds) }),
    ],
  }));

  if (w.session_type === 'strength') {
    headerDetails.appendChild(el('div', {
      className: 'detail-row',
      children: [
        el('div', { className: 'detail-label', text: 'Volumen total' }),
        el('div', { className: 'detail-value font-mono', text: formatWeight(w.total_volume_kg) }),
      ],
    }));

    headerDetails.appendChild(el('div', {
      className: 'detail-row',
      children: [
        el('div', { className: 'detail-label', text: 'Series completadas' }),
        el('div', { className: 'detail-value', text: String(w.completed_sets_count ?? 0) }),
      ],
    }));
  }

  if (w.notes) {
    headerDetails.appendChild(el('div', {
      className: 'detail-row',
      children: [
        el('div', { className: 'detail-label', text: 'Notas' }),
        el('div', { className: 'detail-value', text: w.notes }),
      ],
    }));
  }

  container.appendChild(headerDetails);

  if (w.session_type === 'cardio' && w.cardio) {
    const c = w.cardio;
    const cardioCard = el('div', { className: 'card p-3 mb-3 bg-light' });
    cardioCard.appendChild(el('h3', { className: 'text-sm mb-2', style: 'font-weight: 700;', text: 'Métricas de cardio' }));

    const grid = el('div', { className: 'grid grid-3' });

    grid.appendChild(el('div', {
      children: [
        el('div', { className: 'text-xs text-muted', text: 'Actividad' }),
        el('div', { className: 'text-sm font-bold', text: getCardioActivityLabel(c.activity_type) }),
      ],
    }));

    grid.appendChild(el('div', {
      children: [
        el('div', { className: 'text-xs text-muted', text: 'Distancia' }),
        el('div', { className: 'text-sm font-mono', text: c.distance_meters !== null && c.distance_meters !== undefined ? `${(c.distance_meters / 1000).toFixed(2).replace('.', ',')} km` : '—' }),
      ],
    }));

    grid.appendChild(el('div', {
      children: [
        el('div', { className: 'text-xs text-muted', text: 'Calorías' }),
        el('div', { className: 'text-sm font-mono', text: c.calories !== null && c.calories !== undefined ? `${c.calories} kcal` : '—' }),
      ],
    }));

    grid.appendChild(el('div', {
      children: [
        el('div', { className: 'text-xs text-muted', text: 'Pulsaciones medias' }),
        el('div', { className: 'text-sm font-mono', text: c.average_heart_rate !== null && c.average_heart_rate !== undefined ? `${c.average_heart_rate} ppm` : '—' }),
      ],
    }));

    grid.appendChild(el('div', {
      children: [
        el('div', { className: 'text-xs text-muted', text: 'Pasos' }),
        el('div', { className: 'text-sm font-mono', text: c.steps !== null && c.steps !== undefined ? String(c.steps) : '—' }),
      ],
    }));

    cardioCard.appendChild(grid);
    container.appendChild(cardioCard);
  }

  if (w.session_type === 'strength' && Array.isArray(w.exercises)) {
    const exHeader = el('h3', { className: 'text-sm mb-2 mt-4', style: 'font-weight: 700;', text: 'Ejercicios y series' });
    container.appendChild(exHeader);

    if (w.exercises.length === 0) {
      container.appendChild(el('p', { className: 'text-sm text-muted', text: 'No hay ejercicios registrados en esta sesión.' }));
    }

    w.exercises.forEach((ex, exIdx) => {
      const exCard = el('div', { className: 'workout-exercise-card mb-3' });

      const head = el('div', {
        className: 'workout-exercise-header',
        children: [
          el('div', {
            children: [
              el('strong', { text: `${exIdx + 1}. ${ex.name}` }),
              el('span', { className: 'text-xs text-muted', text: ` · ${getMuscleLabel(ex.muscle_code)} · ${getEquipmentLabel(ex.equipment_code)}` }),
            ],
          }),
        ],
      });
      exCard.appendChild(head);

      if (ex.notes) {
        exCard.appendChild(el('div', { className: 'text-xs text-muted mb-2', text: `Notas: ${ex.notes}` }));
      }

      const tableResp = el('div', { className: 'table-responsive' });
      const tbl = el('table', { className: 'table' });
      tbl.appendChild(el('thead', {
        children: [
          el('tr', {
            children: [
              el('th', { text: 'Nº' }),
              el('th', { text: 'Tipo' }),
              el('th', { text: 'Clase' }),
              el('th', { text: 'Peso' }),
              el('th', { text: 'Reps' }),
              el('th', { text: 'RPE' }),
              el('th', { text: 'RPE objetivo' }),
            ],
          }),
        ],
      }));

      const tb = el('tbody');
      (ex.sets || []).forEach((s, sIdx) => {
        const typeLabel = s.set_type === 'W' ? 'W (Calentamiento)' : s.set_type === 'F' ? 'F (Al fallo)' : 'R (Trabajo)';
        const kindLabel = s.set_kind === 'dropset' ? 'Descendente' : 'Normal';

        const row = el('tr', {
          children: [
            el('td', { text: String(sIdx + 1) }),
            el('td', { text: typeLabel }),
            el('td', { text: kindLabel }),
            el('td', { className: 'font-mono', text: formatWeight(s.weight_kg) }),
            el('td', { className: 'font-mono', text: s.reps !== null && s.reps !== undefined ? String(s.reps) : '—' }),
            el('td', { className: 'font-mono', text: s.rpe !== null && s.rpe !== undefined ? String(s.rpe) : '—' }),
            el('td', { className: 'font-mono', text: s.target_rpe !== null && s.target_rpe !== undefined ? String(s.target_rpe) : '—' }),
          ],
        });
        tb.appendChild(row);

        if (s.set_kind === 'dropset' && Array.isArray(s.drops) && s.drops.length > 0) {
          s.drops.forEach((d, dIdx) => {
            tb.appendChild(el('tr', {
              className: 'subrow-drops',
              children: [
                el('td', { className: 'text-xs text-muted', text: `↳ D${dIdx + 1}` }),
                el('td', { className: 'text-xs text-muted', text: 'Descenso' }),
                el('td', { text: '—' }),
                el('td', { className: 'font-mono text-xs', text: formatWeight(d.weight_kg) }),
                el('td', { className: 'font-mono text-xs', text: d.reps !== null && d.reps !== undefined ? String(d.reps) : '—' }),
                el('td', { className: 'font-mono text-xs', text: d.rpe !== null && d.rpe !== undefined ? String(d.rpe) : '—' }),
                el('td', { text: '—' }),
              ],
            }));
          });
        }
      });

      tbl.appendChild(tb);
      tableResp.appendChild(tbl);
      exCard.appendChild(tableResp);
      container.appendChild(exCard);
    });
  }
}

function setupZenithCardioForm() {
  const form = document.getElementById('form-zenith-cardio');
  if (!form) return;

  const startedAtInput = document.getElementById('zenith-cardio-started-at');
  if (startedAtInput && !startedAtInput.value) {
    startedAtInput.value = getNowDateTimeLocalString();
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearFormErrors(form);

    const activity_type = document.getElementById('zenith-cardio-activity')?.value;
    const rawStartedAt = document.getElementById('zenith-cardio-started-at')?.value;
    const rawDuration = document.getElementById('zenith-cardio-duration')?.value;
    const rawDistance = document.getElementById('zenith-cardio-distance')?.value;
    const rawCalories = document.getElementById('zenith-cardio-calories')?.value;
    const rawHeartRate = document.getElementById('zenith-cardio-heart-rate')?.value;
    const rawSteps = document.getElementById('zenith-cardio-steps')?.value;
    const notes = document.getElementById('zenith-cardio-notes')?.value.trim() || null;

    const started_at = toIsoWithTimezone(rawStartedAt);
    const duration_minutes = rawDuration ? parseFloat(rawDuration) : null;
    const duration_seconds = duration_minutes && duration_minutes > 0 ? Math.round(duration_minutes * 60) : null;

    let distance_meters = null;
    if (rawDistance && rawDistance.trim() !== '') {
      const distKm = parseFloat(rawDistance.replace(',', '.'));
      if (!isNaN(distKm) && distKm > 0) {
        distance_meters = Math.round(distKm * 1000);
      }
    }

    const calories = rawCalories && rawCalories.trim() !== '' ? parseInt(rawCalories, 10) : null;
    const average_heart_rate = rawHeartRate && rawHeartRate.trim() !== '' ? parseInt(rawHeartRate, 10) : null;
    const steps = rawSteps && rawSteps.trim() !== '' ? parseInt(rawSteps, 10) : null;

    const payload = {
      activity_type,
      started_at,
      duration_seconds,
      distance_meters,
      calories,
      average_heart_rate,
      steps,
      notes,
    };

    const res = await apiFetch('/api/v1/zenith/workouts/cardio', {
      method: 'POST',
      body: payload,
    });

    if (res.ok) {
      showAlert('success', 'Sesión de cardio registrada correctamente.');
      form.reset();
      if (startedAtInput) startedAtInput.value = getNowDateTimeLocalString();
      loadZenithHistory(1);
    } else if (res.status === 422) {
      setFormErrors(form, res.data?.errors);
    }
  });
}

function setupZenithHistoryForms() {
  setupZenithCardioForm();

  document.getElementById('form-filter-zenith-history')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadZenithHistory(1);
  });

  document.getElementById('btn-reset-zenith-history-filter')?.addEventListener('click', () => {
    document.getElementById('form-filter-zenith-history')?.reset();
    loadZenithHistory(1);
  });

  document.getElementById('btn-refresh-zenith-history')?.addEventListener('click', () => {
    loadZenithHistory(state.pagination.zenithHistory.page);
  });

  document.getElementById('zenith-history-prev-btn')?.addEventListener('click', () => {
    if (state.pagination.zenithHistory.page > 1) {
      loadZenithHistory(state.pagination.zenithHistory.page - 1);
    }
  });

  document.getElementById('zenith-history-next-btn')?.addEventListener('click', () => {
    if (state.pagination.zenithHistory.page < state.pagination.zenithHistory.lastPage) {
      loadZenithHistory(state.pagination.zenithHistory.page + 1);
    }
  });

  document.getElementById('btn-close-zenith-workout-detail')?.addEventListener('click', () => {
    document.getElementById('card-zenith-workout-detail')?.classList.add('hidden');
  });
}

// -----------------------------------------------------------------------------
// Zenith: Pantalla · Marcas y estadísticas
// -----------------------------------------------------------------------------

async function loadZenithStats() {
  const fromInput = document.getElementById('filter-zenith-stats-from');
  const toInput = document.getElementById('filter-zenith-stats-to');
  if (fromInput && !fromInput.value && toInput && !toInput.value) {
    const range = getDefaultStatsRange();
    fromInput.value = range.from;
    toInput.value = range.to;
  }
  await Promise.all([loadZenithStatsSummary(), loadZenithPersonalBests()]);
}

async function loadZenithStatsSummary() {
  const from = document.getElementById('filter-zenith-stats-from')?.value || '';
  const to = document.getElementById('filter-zenith-stats-to')?.value || '';

  const params = new URLSearchParams();
  if (from) params.append('from', from);
  if (to) params.append('to', to);

  const res = await apiFetch(`/api/v1/zenith/stats/summary?${params.toString()}`);
  if (res.status === 403) return;
  if (!res.ok || !res.data?.data) return;

  const s = res.data.data;

  const elWorkouts = document.getElementById('zenith-stat-workouts');
  const elDays = document.getElementById('zenith-stat-days');
  const elVolume = document.getElementById('zenith-stat-volume');
  const elEffectiveSets = document.getElementById('zenith-stat-effective-sets');
  const elDuration = document.getElementById('zenith-stat-duration');
  const elCardioDist = document.getElementById('zenith-stat-cardio-distance');

  if (elWorkouts) elWorkouts.textContent = s.workouts_count !== null && s.workouts_count !== undefined ? String(s.workouts_count) : '—';
  if (elDays) elDays.textContent = s.training_days_count !== null && s.training_days_count !== undefined ? String(s.training_days_count) : '—';
  if (elVolume) elVolume.textContent = formatWeight(s.total_volume_kg);
  if (elEffectiveSets) elEffectiveSets.textContent = s.effective_sets_count !== null && s.effective_sets_count !== undefined ? String(s.effective_sets_count) : '—';
  if (elDuration) elDuration.textContent = formatDurationHMM(s.total_duration_seconds);
  if (elCardioDist) {
    elCardioDist.textContent = s.cardio_distance_meters !== null && s.cardio_distance_meters !== undefined && s.cardio_distance_meters > 0
      ? `${(s.cardio_distance_meters / 1000).toFixed(2).replace('.', ',')} km`
      : '—';
  }

  // Tabla por músculo
  const tbodyMuscles = document.getElementById('tbody-zenith-stats-muscles');
  if (tbodyMuscles) {
    clearNode(tbodyMuscles);
    const byMuscle = s.by_muscle || [];
    if (byMuscle.length === 0) {
      tbodyMuscles.appendChild(el('tr', {
        children: [el('td', { attrs: { colspan: '3' }, className: 'text-muted text-xs', text: 'Sin datos musculares en el periodo.' })],
      }));
    } else {
      byMuscle.forEach((m) => {
        const effSets = m.effective_sets_count ?? m.sets_count ?? m.effective_sets ?? 0;
        const vol = m.total_volume_kg ?? m.volume_kg ?? 0;

        tbodyMuscles.appendChild(el('tr', {
          children: [
            el('td', { text: getMuscleLabel(m.muscle_code) }),
            el('td', { text: String(effSets) }),
            el('td', { className: 'font-mono', text: formatWeight(vol) }),
          ],
        }));
      });
    }
  }

  // Tabla por semana
  const tbodyWeeks = document.getElementById('tbody-zenith-stats-weeks');
  if (tbodyWeeks) {
    clearNode(tbodyWeeks);
    const byWeek = s.by_week || [];
    if (byWeek.length === 0) {
      tbodyWeeks.appendChild(el('tr', {
        children: [el('td', { attrs: { colspan: '4' }, className: 'text-muted text-xs', text: 'Sin datos semanales en el periodo.' })],
      }));
    } else {
      byWeek.forEach((w) => {
        const weekDate = w.week_start || w.monday || w.start_date || w.date || '—';
        const sessions = w.workouts_count ?? w.sessions_count ?? 0;
        const days = w.training_days_count ?? w.days_count ?? 0;
        const vol = w.total_volume_kg ?? w.volume_kg ?? 0;

        tbodyWeeks.appendChild(el('tr', {
          children: [
            el('td', { text: weekDate }),
            el('td', { text: String(sessions) }),
            el('td', { text: String(days) }),
            el('td', { className: 'font-mono', text: formatWeight(vol) }),
          ],
        }));
      });
    }
  }
}

async function loadZenithPersonalBests() {
  const tbody = document.getElementById('tbody-zenith-pbs');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(el('tr', {
    children: [el('td', { attrs: { colspan: '6' }, text: 'Cargando marcas personales...' })],
  }));

  const muscle = document.getElementById('filter-zenith-pb-muscle')?.value || '';
  const params = new URLSearchParams();
  if (muscle) params.append('muscle', muscle);

  const res = await apiFetch(`/api/v1/zenith/personal-bests?${params.toString()}`);
  clearNode(tbody);

  if (res.status === 403) {
    tbody.appendChild(el('tr', {
      children: [el('td', {
        attrs: { colspan: '6' },
        className: 'text-warning',
        text: 'Esta cuenta no tiene Zenith activado. Actívalo en Aplicaciones.',
      })],
    }));
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(el('tr', {
      children: [el('td', { attrs: { colspan: '6' }, text: 'Error al consultar las marcas personales.' })],
    }));
    return;
  }

  const pbs = res.data.data;
  if (pbs.length === 0) {
    tbody.appendChild(el('tr', {
      children: [el('td', { attrs: { colspan: '6' }, text: 'No hay marcas personales registradas todavía.' })],
    }));
    return;
  }

  pbs.forEach((pb) => {
    const exName = pb.exercise?.name || pb.name || '—';
    const exMuscle = pb.exercise?.muscle_code ? getMuscleLabel(pb.exercise.muscle_code) : '';

    const tr = el('tr', {
      children: [
        el('td', {
          children: [
            el('strong', { text: exName }),
            exMuscle ? el('div', { className: 'text-xs text-muted', text: exMuscle }) : null,
          ].filter(Boolean),
        }),
        el('td', { className: 'font-mono', text: formatWeight(pb.max_weight_kg) }),
        el('td', { text: pb.max_weight_reps !== null && pb.max_weight_reps !== undefined ? `${pb.max_weight_reps} reps` : '—' }),
        el('td', { text: pb.max_weight_date || '—' }),
        el('td', { className: 'font-mono', text: formatWeight(pb.max_estimated_1rm_kg) }),
        el('td', { text: pb.max_estimated_1rm_date || '—' }),
      ],
    });
    tbody.appendChild(tr);
  });
}

async function rebuildZenithPersonalBests() {
  if (!confirm('¿Reconstruir todas las marcas personales de la cuenta a partir de las series completadas? Esta operación es idempotente.')) {
    return;
  }

  const res = await apiFetch('/api/v1/zenith/personal-bests/rebuild', {
    method: 'POST',
  });

  if (res.ok) {
    showAlert('success', 'Marcas personales reconstruidas correctamente.');
    await Promise.all([loadZenithPersonalBests(), loadZenithStatsSummary()]);
  }
}

function setupZenithStatsForms() {
  document.getElementById('form-filter-zenith-stats')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadZenithStatsSummary();
  });

  document.getElementById('btn-reset-zenith-stats-filter')?.addEventListener('click', () => {
    const range = getDefaultStatsRange();
    const fromInput = document.getElementById('filter-zenith-stats-from');
    const toInput = document.getElementById('filter-zenith-stats-to');
    if (fromInput) fromInput.value = range.from;
    if (toInput) toInput.value = range.to;
    loadZenithStatsSummary();
  });

  document.getElementById('btn-refresh-zenith-stats-summary')?.addEventListener('click', loadZenithStatsSummary);

  document.getElementById('form-filter-zenith-pbs')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadZenithPersonalBests();
  });

  document.getElementById('btn-reset-zenith-pb-filter')?.addEventListener('click', () => {
    const sel = document.getElementById('filter-zenith-pb-muscle');
    if (sel) sel.value = '';
    loadZenithPersonalBests();
  });

  document.getElementById('btn-refresh-zenith-pbs')?.addEventListener('click', loadZenithPersonalBests);
  document.getElementById('btn-rebuild-zenith-pbs')?.addEventListener('click', rebuildZenithPersonalBests);
}

// -----------------------------------------------------------------------------
// Zenith: Pantalla 3 · Peso corporal
// -----------------------------------------------------------------------------

async function loadZenithBodyWeight() {
  const dateInput = document.getElementById('zenith-weight-date');
  if (dateInput && !dateInput.value) {
    dateInput.value = getLocalDateString();
  }
  await Promise.all([loadZenithBodyWeightSummary(), loadZenithBodyWeightList(1)]);
}

async function loadZenithBodyWeightSummary() {
  const statLatest = document.getElementById('zenith-weight-stat-latest');
  const statDelta = document.getElementById('zenith-weight-stat-delta');
  const statDays = document.getElementById('zenith-weight-stat-days');
  const statAvg7d = document.getElementById('zenith-weight-stat-avg7d');
  const statMonthDelta = document.getElementById('zenith-weight-stat-month-delta');
  const statMin = document.getElementById('zenith-weight-stat-min');
  const statMax = document.getElementById('zenith-weight-stat-max');
  const statTarget = document.getElementById('zenith-weight-stat-target');

  const res = await apiFetch('/api/v1/zenith/body-weight/summary');
  if (!res.ok || !res.data?.data) {
    return;
  }

  const s = res.data.data;
  if (statLatest) statLatest.textContent = s.latest ? formatWeight(s.latest.weight_kg) : '—';
  if (statDelta) statDelta.textContent = formatDeltaWeight(s.delta_kg);
  if (statDays) statDays.textContent = s.days_since_latest !== null && s.days_since_latest !== undefined ? `${s.days_since_latest} días` : '—';
  if (statAvg7d) statAvg7d.textContent = formatWeight(s.average_7d_kg);
  if (statMonthDelta) statMonthDelta.textContent = formatDeltaWeight(s.month_delta_kg);
  if (statMin) statMin.textContent = formatWeight(s.min_kg);
  if (statMax) statMax.textContent = formatWeight(s.max_kg);
  if (statTarget) statTarget.textContent = formatWeight(s.target_weight_kg);
}

async function loadZenithBodyWeightList(page = 1) {
  state.pagination.zenithBodyWeight.page = page;
  const tbody = document.getElementById('tbody-zenith-body-weight');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '4' }, text: 'Cargando historial de peso...' })],
    })
  );

  const from = document.getElementById('filter-zenith-weight-from')?.value || '';
  const to = document.getElementById('filter-zenith-weight-to')?.value || '';

  const params = new URLSearchParams({ page: String(page), per_page: '25' });
  if (from) params.append('from', from);
  if (to) params.append('to', to);

  const res = await apiFetch(`/api/v1/zenith/body-weight?${params.toString()}`);
  clearNode(tbody);

  if (res.status === 403) {
    tbody.appendChild(
      el('tr', {
        children: [
          el('td', {
            attrs: { colspan: '4' },
            className: 'text-warning',
            text: 'Esta cuenta no tiene Zenith activado. Actívalo en Aplicaciones.',
          }),
        ],
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '4' }, text: 'Error al consultar el historial de peso.' })],
      })
    );
    return;
  }

  const entries = res.data.data;
  const meta = res.data.meta || { current_page: 1, last_page: 1, total: entries.length };
  state.pagination.zenithBodyWeight.lastPage = meta.last_page;

  const pageInfo = document.getElementById('zenith-weight-page-info');
  const prevBtn = document.getElementById('zenith-weight-prev-btn');
  const nextBtn = document.getElementById('zenith-weight-next-btn');

  if (pageInfo) pageInfo.textContent = `Página ${meta.current_page} de ${meta.last_page} (Total: ${meta.total} registros)`;
  if (prevBtn) prevBtn.disabled = meta.current_page <= 1;
  if (nextBtn) nextBtn.disabled = meta.current_page >= meta.last_page;

  if (entries.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '4' }, text: 'No hay registros de peso con las fechas indicadas.' })],
      })
    );
    return;
  }

  entries.forEach((entry) => {
    const tr = el('tr');

    const tdDate = el('td', {
      children: [
        el('strong', { text: entry.log_date }),
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${entry.id}` }),
      ],
    });

    const tdWeight = el('td', {
      children: [el('span', { className: 'font-mono', text: formatWeight(entry.weight_kg) })],
    });

    const tdNote = el('td', { text: entry.note || '—' });

    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    // Editar
    const btnEdit = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Editar',
      attrs: { type: 'button' },
    });
    btnEdit.addEventListener('click', () => {
      const dateInput = document.getElementById('zenith-weight-date');
      const valInput = document.getElementById('zenith-weight-value');
      const noteInput = document.getElementById('zenith-weight-note');
      const titleEl = document.getElementById('zenith-weight-form-title');
      const cancelBtn = document.getElementById('btn-cancel-zenith-weight');

      if (dateInput) dateInput.value = entry.log_date;
      if (valInput) valInput.value = formatWeightValue(entry.weight_kg);
      if (noteInput) noteInput.value = entry.note || '';
      if (titleEl) titleEl.textContent = `Editar peso (${entry.log_date})`;
      if (cancelBtn) cancelBtn.classList.remove('hidden');

      document.getElementById('form-zenith-body-weight')?.scrollIntoView({ behavior: 'smooth' });
    });
    actionsWrapper.appendChild(btnEdit);

    // Eliminar
    const btnDelete = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Eliminar',
      attrs: { type: 'button' },
    });
    btnDelete.addEventListener('click', async () => {
      if (!confirm(`¿Eliminar el registro de peso de ${entry.log_date}?`)) return;
      const r = await apiFetch(`/api/v1/zenith/body-weight/${entry.log_date}`, { method: 'DELETE' });
      if (r.ok || r.status === 204) {
        showAlert('info', `Registro de peso de ${entry.log_date} eliminado.`);
        loadZenithBodyWeight();
      }
    });
    actionsWrapper.appendChild(btnDelete);

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdDate);
    tr.appendChild(tdWeight);
    tr.appendChild(tdNote);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

function resetZenithBodyWeightForm() {
  const form = document.getElementById('form-zenith-body-weight');
  if (form) {
    form.reset();
    clearFormErrors(form);
  }
  const dateInput = document.getElementById('zenith-weight-date');
  if (dateInput) dateInput.value = getLocalDateString();
  const titleEl = document.getElementById('zenith-weight-form-title');
  if (titleEl) titleEl.textContent = 'Registrar peso corporal';
  const cancelBtn = document.getElementById('btn-cancel-zenith-weight');
  if (cancelBtn) cancelBtn.classList.add('hidden');
}

function setupZenithBodyWeightForms() {
  const dateInput = document.getElementById('zenith-weight-date');
  if (dateInput && !dateInput.value) {
    dateInput.value = getLocalDateString();
  }

  const form = document.getElementById('form-zenith-body-weight');
  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(form);

      const date = document.getElementById('zenith-weight-date')?.value.trim();
      const rawWeight = document.getElementById('zenith-weight-value')?.value.trim();
      const note = document.getElementById('zenith-weight-note')?.value.trim() || null;

      const weight_kg = parseWeight(rawWeight);
      if (weight_kg === null || weight_kg <= 0) {
        setFormErrors(form, { weight_kg: ['Introduce un peso válido en kg (ej: 75,50).'] });
        return;
      }

      if (!date) {
        setFormErrors(form, { date: ['Selecciona una fecha válida.'] });
        return;
      }

      const res = await apiFetch(`/api/v1/zenith/body-weight/${date}`, {
        method: 'PUT',
        body: { weight_kg, note },
      });

      if (res.ok) {
        showAlert('success', `Peso del día ${date} guardado correctamente.`);
        resetZenithBodyWeightForm();
        loadZenithBodyWeight();
      } else if (res.status === 422) {
        setFormErrors(form, res.data?.errors);
      }
    });
  }

  document.getElementById('btn-cancel-zenith-weight')?.addEventListener('click', resetZenithBodyWeightForm);
}

// -----------------------------------------------------------------------------
// Zenith: Pantalla 4 · Ajustes
// -----------------------------------------------------------------------------

function getCheckedDays(containerId) {
  const container = document.getElementById(containerId);
  if (!container) return null;
  const checkboxes = container.querySelectorAll('input[type="checkbox"]:checked');
  if (checkboxes.length === 0) return null;
  const days = Array.from(checkboxes).map((cb) => parseInt(cb.value, 10));
  days.sort((a, b) => a - b);
  return days;
}

function setCheckedDays(containerId, daysArray) {
  const container = document.getElementById(containerId);
  if (!container) return;
  const checkboxes = container.querySelectorAll('input[type="checkbox"]');
  const set = new Set(Array.isArray(daysArray) ? daysArray.map(Number) : []);
  checkboxes.forEach((cb) => {
    cb.checked = set.has(parseInt(cb.value, 10));
  });
}

async function loadZenithSettings() {
  const form = document.getElementById('form-zenith-settings');
  if (!form) return;

  const res = await apiFetch('/api/v1/zenith/settings');
  if (res.status === 403) return;
  if (!res.ok || !res.data?.data) return;

  const s = res.data.data;

  const weightUnit = document.getElementById('zenith-settings-weight-unit');
  if (weightUnit && s.weight_unit) weightUnit.value = s.weight_unit;

  const distUnit = document.getElementById('zenith-settings-distance-unit');
  if (distUnit && s.distance_unit) distUnit.value = s.distance_unit;

  const effortScale = document.getElementById('zenith-settings-effort-scale');
  if (effortScale && s.effort_scale) effortScale.value = s.effort_scale;

  setCheckedDays('zenith-settings-available-days', s.available_days);

  const heightInput = document.getElementById('zenith-settings-height');
  if (heightInput) heightInput.value = s.height_cm !== null && s.height_cm !== undefined ? s.height_cm : '';

  const birthInput = document.getElementById('zenith-settings-birth-date');
  if (birthInput) birthInput.value = s.birth_date || '';

  const targetWeightInput = document.getElementById('zenith-settings-target-weight');
  if (targetWeightInput) targetWeightInput.value = formatWeightValue(s.target_weight_kg);

  const goalInput = document.getElementById('zenith-settings-goal');
  if (goalInput) goalInput.value = s.goal || '';

  const injuriesInput = document.getElementById('zenith-settings-injuries');
  if (injuriesInput) injuriesInput.value = s.injuries || '';

  const descInput = document.getElementById('zenith-settings-desc');
  if (descInput) descInput.value = s.description || '';

  const remindersCb = document.getElementById('zenith-settings-reminders-enabled');
  if (remindersCb) remindersCb.checked = Boolean(s.internal_reminders_enabled);

  const timeInput = document.getElementById('zenith-settings-reminder-time');
  if (timeInput) timeInput.value = s.reminder_time || '';

  setCheckedDays('zenith-settings-reminder-days', s.reminder_days);
}

function setupZenithSettingsForms() {
  const form = document.getElementById('form-zenith-settings');
  if (!form) return;

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearFormErrors(form);

    const weight_unit = document.getElementById('zenith-settings-weight-unit')?.value;
    const distance_unit = document.getElementById('zenith-settings-distance-unit')?.value;
    const effort_scale = document.getElementById('zenith-settings-effort-scale')?.value;

    const available_days = getCheckedDays('zenith-settings-available-days');

    const heightVal = document.getElementById('zenith-settings-height')?.value;
    const height_cm = heightVal ? parseFloat(heightVal) : null;

    const birth_date = document.getElementById('zenith-settings-birth-date')?.value || null;

    const rawTargetWeight = document.getElementById('zenith-settings-target-weight')?.value;
    const target_weight_kg = parseWeight(rawTargetWeight);

    const goal = document.getElementById('zenith-settings-goal')?.value.trim() || null;
    const injuries = document.getElementById('zenith-settings-injuries')?.value.trim() || null;
    const description = document.getElementById('zenith-settings-desc')?.value.trim() || null;

    const internal_reminders_enabled = Boolean(document.getElementById('zenith-settings-reminders-enabled')?.checked);
    const reminder_time = document.getElementById('zenith-settings-reminder-time')?.value || null;
    const reminder_days = getCheckedDays('zenith-settings-reminder-days');

    const payload = {
      weight_unit,
      distance_unit,
      available_days,
      height_cm,
      birth_date,
      target_weight_kg,
      goal,
      injuries,
      description,
      effort_scale,
      internal_reminders_enabled,
      reminder_time,
      reminder_days,
    };

    const res = await apiFetch('/api/v1/zenith/settings', {
      method: 'PUT',
      body: payload,
    });

    if (res.ok) {
      showAlert('success', 'Ajustes de Zenith guardados correctamente.');
      loadZenithSettings();
    } else if (res.status === 422) {
      setFormErrors(form, res.data?.errors);
    }
  });
}

// -----------------------------------------------------------------------------
// Zenith: Plan semanal
// -----------------------------------------------------------------------------

let zenithRoutinesPlanCache = [];
let zenithPlanData = null;

async function loadZenithRoutinesForPlan() {
  const res = await apiFetch('/api/v1/zenith/routines?status=active');
  if (res.ok && Array.isArray(res.data?.data)) {
    zenithRoutinesPlanCache = res.data.data;
  }
}

async function loadZenithPlanDay() {
  const dateEl = document.getElementById('zenith-plan-day-date');
  const routineEl = document.getElementById('zenith-plan-day-routine');
  const statusEl = document.getElementById('zenith-plan-day-status');
  if (!dateEl || !routineEl || !statusEl) return;

  dateEl.textContent = '—';
  routineEl.textContent = 'Cargando...';
  clearNode(statusEl);

  const res = await apiFetch('/api/v1/zenith/plan/day');
  if (res.status === 403) {
    routineEl.textContent = 'Zenith no activado';
    statusEl.appendChild(createBadge('warning', 'No disponible'));
    return;
  }
  if (!res.ok || !res.data?.data) {
    routineEl.textContent = 'Error al cargar';
    statusEl.appendChild(createBadge('deleted', 'Error'));
    return;
  }

  const d = res.data.data;
  dateEl.textContent = d.date || getLocalDateString();
  routineEl.textContent = d.routine ? d.routine.name : 'Descanso';
  clearNode(statusEl);
  statusEl.appendChild(createBadge(d.completed ? 'active' : 'outline', d.completed ? 'Completado' : 'Pendiente'));
}

async function loadZenithPlanTemplates() {
  const tbody = document.getElementById('tbody-zenith-plan-templates');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '4' }, text: 'Cargando plantillas...' })],
    })
  );

  const res = await apiFetch('/api/v1/zenith/plan-templates');
  clearNode(tbody);

  if (res.status === 403) {
    tbody.appendChild(
      el('tr', {
        children: [
          el('td', {
            attrs: { colspan: '4' },
            className: 'text-warning',
            text: 'Esta cuenta no tiene Zenith activado.',
          }),
        ],
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '4' }, text: 'Error al cargar las plantillas.' })],
      })
    );
    return;
  }

  const templates = res.data.data;
  if (templates.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '4' }, text: 'No hay plantillas guardadas.' })],
      })
    );
    return;
  }

  templates.forEach((tmpl) => {
    const tr = el('tr');
    const tdName = el('td', {
      children: [
        el('strong', { text: tmpl.name }),
        el('div', { className: 'text-xs text-muted font-mono', text: `ID: ${tmpl.id}` }),
      ],
    });
    const tdWeeks = el('td', { text: String(tmpl.weeks_count ?? 1) });
    const tdDays = el('td', { text: String(tmpl.assigned_days_count ?? 0) });

    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    const btnApply = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Aplicar',
      attrs: { type: 'button' },
    });
    btnApply.addEventListener('click', async () => {
      if (!confirm(`¿Aplicar la plantilla "${tmpl.name}" al plan semanal vigente?`)) return;
      const r = await apiFetch(`/api/v1/zenith/plan-templates/${tmpl.id}/apply`, {
        method: 'POST',
      });
      if (r.ok) {
        showAlert('success', `Plantilla "${tmpl.name}" aplicada al plan semanal.`);
        loadZenithPlan();
      }
    });
    actionsWrapper.appendChild(btnApply);

    const btnDelete = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Eliminar',
      attrs: { type: 'button' },
    });
    btnDelete.addEventListener('click', async () => {
      if (!confirm(`¿Eliminar la plantilla "${tmpl.name}"?`)) return;
      const r = await apiFetch(`/api/v1/zenith/plan-templates/${tmpl.id}`, {
        method: 'DELETE',
      });
      if (r.ok || r.status === 204) {
        showAlert('info', `Plantilla "${tmpl.name}" eliminada.`);
        loadZenithPlanTemplates();
      }
    });
    actionsWrapper.appendChild(btnDelete);

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdName);
    tr.appendChild(tdWeeks);
    tr.appendChild(tdDays);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

function updateZenithPlanManualActiveWeekOptions(weeksCount, selectedVal) {
  const select = document.getElementById('zenith-plan-manual-active-week');
  if (!select) return;

  clearNode(select);
  const optAuto = el('option', { attrs: { value: '' }, text: 'Automática' });
  select.appendChild(optAuto);

  for (let i = 0; i < weeksCount; i++) {
    const opt = el('option', { attrs: { value: String(i) }, text: `Semana ${i + 1}` });
    if (selectedVal !== null && selectedVal !== undefined && String(selectedVal) === String(i)) {
      opt.selected = true;
    }
    select.appendChild(opt);
  }
}

function renderZenithPlanWeeksTable() {
  const tbody = document.getElementById('tbody-zenith-plan-weeks');
  if (!tbody) return;

  clearNode(tbody);

  const weeksCount = parseInt(document.getElementById('zenith-plan-weeks-count')?.value, 10) || 1;
  const activeWeekIndex = zenithPlanData?.active_week_index ?? 0;
  const dayKeys = ['1', '2', '3', '4', '5', '6', '0'];

  for (let w = 0; w < weeksCount; w++) {
    const tr = el('tr');
    const isActive = w === activeWeekIndex;
    if (isActive) {
      tr.classList.add('plan-active-week-row');
    }

    const tdWeekChildren = [el('strong', { text: `Semana ${w + 1}` })];
    if (isActive) {
      tdWeekChildren.push(el('div', { className: 'badge badge-active text-xs mt-1', text: 'Activa' }));
    }
    const tdWeek = el('td', { children: tdWeekChildren });
    tr.appendChild(tdWeek);

    dayKeys.forEach((k) => {
      const td = el('td');
      const select = el('select', {
        className: 'form-control form-control-sm zenith-plan-day-select',
        attrs: { 'data-week-idx': String(w), 'data-day-key': k },
      });

      const optRest = el('option', { attrs: { value: '' }, text: 'Descanso' });
      select.appendChild(optRest);

      const currentVal = zenithPlanData?.weeks?.[w]?.[k];
      const currentId = currentVal ? (typeof currentVal === 'object' ? currentVal.id : currentVal) : null;

      zenithRoutinesPlanCache.forEach((rt) => {
        const opt = el('option', { attrs: { value: rt.id }, text: rt.name });
        if (currentId && String(rt.id) === String(currentId)) {
          opt.selected = true;
        }
        select.appendChild(opt);
      });

      if (currentId && !zenithRoutinesPlanCache.some((r) => String(r.id) === String(currentId))) {
        const fallbackName = typeof currentVal === 'object' && currentVal?.name ? currentVal.name : `Rutina (${currentId})`;
        const opt = el('option', { attrs: { value: currentId }, text: fallbackName });
        opt.selected = true;
        select.appendChild(opt);
      }

      td.appendChild(select);
      tr.appendChild(td);
    });

    tbody.appendChild(tr);
  }
}

function syncZenithPlanWeeksFromDOM() {
  if (!zenithPlanData) zenithPlanData = { weeks: [] };
  const weeksCount = parseInt(document.getElementById('zenith-plan-weeks-count')?.value, 10) || 1;
  const newWeeks = [];
  const tbody = document.getElementById('tbody-zenith-plan-weeks');

  for (let w = 0; w < weeksCount; w++) {
    const weekObj = {};
    ['0', '1', '2', '3', '4', '5', '6'].forEach((k) => {
      const select = tbody?.querySelector(`select[data-week-idx="${w}"][data-day-key="${k}"]`);
      if (select) {
        weekObj[k] = select.value || null;
      } else if (zenithPlanData?.weeks?.[w]?.[k]) {
        const val = zenithPlanData.weeks[w][k];
        weekObj[k] = typeof val === 'object' ? val.id : val;
      } else {
        weekObj[k] = null;
      }
    });
    newWeeks.push(weekObj);
  }
  zenithPlanData.weeks = newWeeks;
  zenithPlanData.weeks_count = weeksCount;
}

async function loadZenithPlan() {
  await loadZenithRoutinesForPlan();
  loadZenithPlanDay();
  loadZenithPlanTemplates();

  const res = await apiFetch('/api/v1/zenith/plan');
  if (res.status === 403) return;
  if (!res.ok || !res.data?.data) return;

  zenithPlanData = res.data.data;

  const weeksCountInput = document.getElementById('zenith-plan-weeks-count');
  if (weeksCountInput) weeksCountInput.value = zenithPlanData.weeks_count || 1;

  const startDateInput = document.getElementById('zenith-plan-start-date');
  if (startDateInput) startDateInput.value = zenithPlanData.start_date || '';

  updateZenithPlanManualActiveWeekOptions(zenithPlanData.weeks_count || 1, zenithPlanData.manual_active_week);

  const activeInfo = document.getElementById('zenith-plan-active-week-info');
  if (activeInfo) {
    const activeIdx = (zenithPlanData.active_week_index ?? 0) + 1;
    const isManual = zenithPlanData.manual_active_week !== null && zenithPlanData.manual_active_week !== undefined;
    activeInfo.textContent = `Semana activa actual: Semana ${activeIdx} (${isManual ? 'fijada manualmente' : 'automática'})`;
  }

  renderZenithPlanWeeksTable();
}

function setupZenithPlanForms() {
  const form = document.getElementById('form-zenith-plan');
  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(form);

      syncZenithPlanWeeksFromDOM();

      const weeks_count = parseInt(document.getElementById('zenith-plan-weeks-count')?.value, 10) || 1;
      const start_date = document.getElementById('zenith-plan-start-date')?.value || null;
      const manualSelect = document.getElementById('zenith-plan-manual-active-week')?.value;
      const manual_active_week = manualSelect !== '' ? parseInt(manualSelect, 10) : null;
      const weeks = zenithPlanData?.weeks || [];

      const payload = {
        weeks_count,
        manual_active_week,
        weeks,
      };
      if (start_date) payload.start_date = start_date;

      const res = await apiFetch('/api/v1/zenith/plan', {
        method: 'PUT',
        body: payload,
      });

      if (res.ok) {
        showAlert('success', 'Plan semanal guardado correctamente.');
        loadZenithPlan();
      } else if (res.status === 422) {
        setFormErrors(form, res.data?.errors);
      }
    });
  }

  document.getElementById('zenith-plan-weeks-count')?.addEventListener('change', () => {
    syncZenithPlanWeeksFromDOM();
    const count = parseInt(document.getElementById('zenith-plan-weeks-count')?.value, 10) || 1;
    const curManual = document.getElementById('zenith-plan-manual-active-week')?.value;
    updateZenithPlanManualActiveWeekOptions(count, curManual !== '' ? curManual : null);
    renderZenithPlanWeeksTable();
  });

  document.getElementById('btn-zenith-plan-save-as-template')?.addEventListener('click', async () => {
    const nameInput = document.getElementById('zenith-plan-template-name');
    const name = nameInput?.value.trim();
    if (!name) {
      showAlert('warning', 'Introduce un nombre para la plantilla.');
      nameInput?.focus();
      return;
    }

    const res = await apiFetch('/api/v1/zenith/plan/save-as-template', {
      method: 'POST',
      body: { name },
    });

    if (res.ok || res.status === 201) {
      showAlert('success', `Plantilla "${name}" guardada correctamente.`);
      if (nameInput) nameInput.value = '';
      loadZenithPlanTemplates();
    } else if (res.status === 422) {
      showAlert('danger', res.data?.message || 'Error al guardar la plantilla.');
    }
  });

  document.getElementById('btn-refresh-zenith-plan')?.addEventListener('click', loadZenithPlan);
  document.getElementById('btn-refresh-zenith-plan-day')?.addEventListener('click', loadZenithPlanDay);
  document.getElementById('btn-refresh-zenith-plan-templates')?.addEventListener('click', loadZenithPlanTemplates);
}

// -----------------------------------------------------------------------------
// Zenith: Racha y justificantes
// -----------------------------------------------------------------------------

const ZENITH_STREAK_DAY_NAMES = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];
const ZENITH_PROTECTION_REASONS = {
  sick: 'Enfermedad',
  vacation: 'Vacaciones',
  personal: 'Personal',
  other: 'Otro',
};

async function loadZenithStreak() {
  const currentDaysEl = document.getElementById('zenith-streak-current-days');
  const currentWeeksEl = document.getElementById('zenith-streak-current-weeks');
  const bestWeeksEl = document.getElementById('zenith-streak-best-weeks');
  const weeklyGoalEl = document.getElementById('zenith-streak-weekly-goal');
  const badgeEl = document.getElementById('zenith-streak-week-status-badge');
  const daysContainer = document.getElementById('zenith-streak-days-container');
  const doneText = document.getElementById('zenith-streak-done-text');
  const neededText = document.getElementById('zenith-streak-needed-text');
  const remainingText = document.getElementById('zenith-streak-remaining-text');
  const explanationText = document.getElementById('zenith-streak-week-explanation');

  loadZenithStreakProtections();

  const res = await apiFetch('/api/v1/zenith/streak');
  if (res.status === 403) return;
  if (!res.ok || !res.data?.data) return;

  const st = res.data.data;
  if (currentDaysEl) currentDaysEl.textContent = String(st.current_days ?? 0);
  if (currentWeeksEl) currentWeeksEl.textContent = String(st.current_weeks ?? 0);
  if (bestWeeksEl) bestWeeksEl.textContent = String(st.best_weeks ?? 0);
  if (weeklyGoalEl) weeklyGoalEl.textContent = String(st.weekly_goal ?? '—');

  const cw = st.current_week;
  if (!cw) return;

  if (badgeEl) {
    clearNode(badgeEl);
    if (cw.completed) {
      badgeEl.appendChild(createBadge('active', 'Semana cumplida'));
    } else if (cw.bridge) {
      badgeEl.appendChild(createBadge('pending', 'Semana puente'));
    } else if (!cw.alive) {
      badgeEl.appendChild(createBadge('deleted', 'Semana no alcanzable'));
    } else {
      badgeEl.appendChild(createBadge('outline', 'Semana en curso'));
    }
  }

  if (doneText) {
    clearNode(doneText);
    doneText.appendChild(el('strong', { text: 'Hechos: ' }));
    doneText.appendChild(document.createTextNode(`${cw.training_days ?? 0} de ${cw.effective_target ?? st.weekly_goal ?? 0}`));
  }

  if (neededText) {
    clearNode(neededText);
    neededText.appendChild(el('strong', { text: 'Faltan: ' }));
    neededText.appendChild(document.createTextNode(String(cw.needed ?? 0)));
  }

  if (remainingText) {
    clearNode(remainingText);
    remainingText.appendChild(el('strong', { text: 'Quedan: ' }));
    remainingText.appendChild(document.createTextNode(`${cw.remaining_days ?? 0} días`));
  }

  if (explanationText) {
    if (cw.completed) {
      explanationText.textContent = 'Objetivo semanal cumplido.';
    } else if (cw.bridge) {
      explanationText.textContent = 'Semana cubierta por días protegidos (puente).';
    } else if (!cw.alive) {
      explanationText.textContent = 'No quedan días suficientes para alcanzar el objetivo.';
    } else {
      explanationText.textContent = 'Semana en juego.';
    }
  }

  if (daysContainer) {
    clearNode(daysContainer);
    const days = Array.isArray(cw.days) ? cw.days : [];
    days.forEach((d, idx) => {
      let stateClass = 'empty';
      let tagLabel = 'Vacío';
      if (d.trained) {
        stateClass = 'trained';
        tagLabel = 'Entrenado';
      } else if (d.protected) {
        stateClass = 'protected';
        tagLabel = 'Justificado';
      } else if (d.future) {
        stateClass = 'future';
        tagLabel = 'Futuro';
      }

      const cell = el('div', {
        className: `streak-day-cell ${stateClass}`,
        children: [
          el('div', { className: 'streak-day-name', text: ZENITH_STREAK_DAY_NAMES[idx] || `Día ${idx + 1}` }),
          el('div', { className: 'streak-day-date', text: d.date || '—' }),
          el('div', { className: 'streak-day-tag', text: tagLabel }),
        ],
      });
      daysContainer.appendChild(cell);
    });
  }
}

async function loadZenithStreakProtections() {
  const tbody = document.getElementById('tbody-zenith-streak-protections');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '4' }, text: 'Cargando justificantes...' })],
    })
  );

  const from = document.getElementById('filter-zenith-protection-from')?.value || '';
  const to = document.getElementById('filter-zenith-protection-to')?.value || '';
  const params = new URLSearchParams();
  if (from) params.append('from', from);
  if (to) params.append('to', to);

  const res = await apiFetch(`/api/v1/zenith/streak-protections?${params.toString()}`);
  clearNode(tbody);

  if (res.status === 403) {
    tbody.appendChild(
      el('tr', {
        children: [
          el('td', {
            attrs: { colspan: '4' },
            className: 'text-warning',
            text: 'Esta cuenta no tiene Zenith activado.',
          }),
        ],
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '4' }, text: 'Error al consultar los justificantes.' })],
      })
    );
    return;
  }

  const list = res.data.data;
  if (list.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '4' }, text: 'No hay justificantes registrados.' })],
      })
    );
    return;
  }

  list.forEach((p) => {
    const tr = el('tr');
    const tdDate = el('td', { children: [el('strong', { text: p.date })] });
    const reasonLabel = ZENITH_PROTECTION_REASONS[p.reason] || p.reason;
    const tdReason = el('td', { children: [createBadge('pending', reasonLabel)] });
    const tdNotes = el('td', { text: p.notes || '—' });

    const tdActions = el('td', { className: 'text-right' });
    const actionsWrapper = el('div', { className: 'table-actions' });

    const btnEdit = el('button', {
      className: 'btn btn-xs btn-outline',
      text: 'Editar',
      attrs: { type: 'button' },
    });
    btnEdit.addEventListener('click', () => {
      const dateInput = document.getElementById('zenith-protection-date');
      const reasonSelect = document.getElementById('zenith-protection-reason');
      const notesInput = document.getElementById('zenith-protection-notes');
      const titleEl = document.getElementById('zenith-streak-protection-title');
      const cancelBtn = document.getElementById('btn-cancel-zenith-streak-protection');

      if (dateInput) dateInput.value = p.date;
      if (reasonSelect) reasonSelect.value = p.reason;
      if (notesInput) notesInput.value = p.notes || '';
      if (titleEl) titleEl.textContent = `Editar justificante: ${p.date}`;
      if (cancelBtn) cancelBtn.classList.remove('hidden');

      document.getElementById('card-zenith-streak-protection-form')?.scrollIntoView({ behavior: 'smooth' });
    });
    actionsWrapper.appendChild(btnEdit);

    const btnDelete = el('button', {
      className: 'btn btn-xs btn-danger-outline',
      text: 'Eliminar',
      attrs: { type: 'button' },
    });
    btnDelete.addEventListener('click', async () => {
      if (!confirm(`¿Eliminar el justificante del día ${p.date}?`)) return;
      const r = await apiFetch(`/api/v1/zenith/streak-protections/${p.date}`, {
        method: 'DELETE',
      });
      if (r.ok || r.status === 204) {
        showAlert('info', `Justificante del día ${p.date} eliminado.`);
        loadZenithStreak();
      }
    });
    actionsWrapper.appendChild(btnDelete);

    tdActions.appendChild(actionsWrapper);

    tr.appendChild(tdDate);
    tr.appendChild(tdReason);
    tr.appendChild(tdNotes);
    tr.appendChild(tdActions);
    tbody.appendChild(tr);
  });
}

function resetZenithStreakProtectionForm() {
  const form = document.getElementById('form-zenith-streak-protection');
  if (form) {
    form.reset();
    clearFormErrors(form);
  }
  const dateInput = document.getElementById('zenith-protection-date');
  if (dateInput) dateInput.value = getLocalDateString();
  const titleEl = document.getElementById('zenith-streak-protection-title');
  if (titleEl) titleEl.textContent = 'Registrar justificante';
  const cancelBtn = document.getElementById('btn-cancel-zenith-streak-protection');
  if (cancelBtn) cancelBtn.classList.add('hidden');
}

function setupZenithStreakForms() {
  const dateInput = document.getElementById('zenith-protection-date');
  if (dateInput && !dateInput.value) {
    dateInput.value = getLocalDateString();
  }

  const form = document.getElementById('form-zenith-streak-protection');
  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearFormErrors(form);

      const date = document.getElementById('zenith-protection-date')?.value.trim();
      const reason = document.getElementById('zenith-protection-reason')?.value;
      const notes = document.getElementById('zenith-protection-notes')?.value.trim() || null;

      if (!date) {
        setFormErrors(form, { date: ['Selecciona una fecha válida.'] });
        return;
      }

      const res = await apiFetch(`/api/v1/zenith/streak-protections/${date}`, {
        method: 'PUT',
        body: { reason, notes },
      });

      if (res.ok) {
        showAlert('success', `Justificante para el día ${date} guardado.`);
        resetZenithStreakProtectionForm();
        loadZenithStreak();
      } else if (res.status === 422) {
        setFormErrors(form, res.data?.errors);
      }
    });
  }

  document.getElementById('btn-cancel-zenith-streak-protection')?.addEventListener('click', resetZenithStreakProtectionForm);
  document.getElementById('btn-refresh-zenith-streak')?.addEventListener('click', loadZenithStreak);
  document.getElementById('btn-refresh-zenith-streak-protections')?.addEventListener('click', loadZenithStreakProtections);

  document.getElementById('form-filter-zenith-streak-protections')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadZenithStreakProtections();
  });
  document.getElementById('btn-reset-zenith-protection-filter')?.addEventListener('click', () => {
    document.getElementById('form-filter-zenith-streak-protections')?.reset();
    loadZenithStreakProtections();
  });
}

// -----------------------------------------------------------------------------
// Zenith: Logros
// -----------------------------------------------------------------------------

function formatZenithAchievementValue(value, unit, divisor) {
  if (value === null || value === undefined) return '—';
  const shown = divisor ? Math.round((value / divisor) * 10) / 10 : value;
  return unit ? `${shown} ${unit}` : String(shown);
}

function renderZenithAchievementsTable(achievements) {
  const tbody = document.getElementById('tbody-zenith-achievements');
  if (!tbody) return;

  clearNode(tbody);

  if (!Array.isArray(achievements) || achievements.length === 0) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '5' }, text: 'No hay logros disponibles.' })],
      })
    );
    return;
  }

  achievements.forEach((ach) => {
    const tr = el('tr');

    const tdName = el('td', {
      children: [
        el('strong', { text: ach.name || ach.code }),
        el('div', { className: 'text-xs text-muted', text: ach.description || '' }),
        el('div', { className: 'text-xs text-muted font-mono', text: `Código: ${ach.code} · ${ach.family}${ach.secret ? ' · secreto' : ''}` }),
      ],
    });

    const tdValue = el('td', {
      text: ach.composite
        ? `${ach.progress_label || 'Progreso'}: ${formatZenithAchievementValue(ach.current, ach.progress_unit)}`
        : formatZenithAchievementValue(ach.value, ach.unit, ach.divisor),
    });

    const totalTiers = ach.max_level ?? 0;
    const currentLevel = ach.level ?? 0;
    const tdLevel = el('td', {
      children: [
        el('div', { text: `${currentLevel} / ${totalTiers} niveles` }),
        currentLevel > 0
          ? createBadge('active', `Nivel ${currentLevel}`)
          : createBadge('outline', 'Sin desbloquear'),
      ],
    });

    const tdNextTier = el('td', {
      text: ach.target === null || ach.target === undefined
        ? 'Completado'
        : `${formatZenithAchievementValue(ach.target, ach.progress_unit, ach.composite ? null : ach.divisor)}${ach.level_labels ? ` (${ach.level_labels[ach.level] || ''})` : ''}`,
    });

    const unlockedList = Array.isArray(ach.unlocked) ? ach.unlocked : [];
    const tdUnlockedChildren = [];
    if (unlockedList.length === 0) {
      tdUnlockedChildren.push(el('span', { className: 'text-muted text-xs', text: 'Ninguno' }));
    } else {
      unlockedList.forEach((u) => {
        tdUnlockedChildren.push(
          el('div', {
            className: 'text-xs mb-1',
            text: `Nivel ${u.level} (alcanzado el ${ach.level_dates?.[u.level - 1] || '—'}): guardado ${formatDate(u.achieved_at)}`,
          })
        );
      });
    }
    const tdUnlocked = el('td', { children: tdUnlockedChildren });

    tr.appendChild(tdName);
    tr.appendChild(tdValue);
    tr.appendChild(tdLevel);
    tr.appendChild(tdNextTier);
    tr.appendChild(tdUnlocked);
    tbody.appendChild(tr);
  });
}

async function loadZenithAchievements() {
  const tbody = document.getElementById('tbody-zenith-achievements');
  if (!tbody) return;

  clearNode(tbody);
  tbody.appendChild(
    el('tr', {
      children: [el('td', { attrs: { colspan: '5' }, text: 'Cargando logros...' })],
    })
  );

  const res = await apiFetch('/api/v1/zenith/achievements');
  clearNode(tbody);

  if (res.status === 403) {
    tbody.appendChild(
      el('tr', {
        children: [
          el('td', {
            attrs: { colspan: '5' },
            className: 'text-warning',
            text: 'Esta cuenta no tiene Zenith activado.',
          }),
        ],
      })
    );
    return;
  }

  if (!res.ok || !Array.isArray(res.data?.data)) {
    tbody.appendChild(
      el('tr', {
        children: [el('td', { attrs: { colspan: '5' }, text: 'Error al cargar los logros.' })],
      })
    );
    return;
  }

  renderZenithAchievementsTable(res.data.data);
}

function setupZenithAchievementsForms() {
  document.getElementById('btn-sync-zenith-achievements')?.addEventListener('click', async () => {
    const res = await apiFetch('/api/v1/zenith/achievements/sync', {
      method: 'POST',
    });

    if (res.ok) {
      const newlyUnlocked = res.data?.meta?.newly_unlocked;
      const banner = document.getElementById('zenith-achievements-newly-unlocked');

      if (Array.isArray(newlyUnlocked) && newlyUnlocked.length > 0) {
        const descList = newlyUnlocked.map((u) => `${u.code} (Nivel ${u.level}, umbral ${u.threshold}, alcanzado el ${u.reached_on || "—"})`).join(', ');
        showAlert('success', `¡${newlyUnlocked.length} nuevo(s) logro(s) desbloqueado(s)!: ${descList}`);
        if (banner) {
          banner.textContent = `¡Logros desbloqueados recientemente!: ${descList}`;
          banner.classList.remove('hidden');
        }
      } else {
        showAlert('info', 'Comprobación completada. No hay nuevos logros desbloqueados.');
        if (banner) banner.classList.add('hidden');
      }

      if (Array.isArray(res.data?.data)) {
        renderZenithAchievementsTable(res.data.data);
      } else {
        loadZenithAchievements();
      }
    }
  });

  document.getElementById('btn-refresh-zenith-achievements')?.addEventListener('click', loadZenithAchievements);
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

  // Zenith: Formularios y eventos
  setupZenithExerciseForms();
  setupZenithRoutineForms();
  setupZenithPlanForms();
  setupZenithStreakForms();
  setupZenithAchievementsForms();
  setupZenithWorkoutForms();
  setupZenithHistoryForms();
  setupZenithStatsForms();
  setupZenithBodyWeightForms();
  setupZenithSettingsForms();

  // Zenith · Ejercicios: Filtros y recarga
  document.getElementById('form-filter-zenith-exercises')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadZenithExercises();
  });
  document.getElementById('btn-reset-zenith-exercises-filter')?.addEventListener('click', () => {
    document.getElementById('form-filter-zenith-exercises')?.reset();
    loadZenithExercises();
  });
  document.getElementById('btn-refresh-zenith-exercises')?.addEventListener('click', loadZenithExercises);

  // Zenith · Rutinas: Filtros y recarga
  document.getElementById('form-filter-zenith-routines')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadZenithRoutines();
  });
  document.getElementById('btn-refresh-zenith-routines')?.addEventListener('click', loadZenithRoutines);

  // Zenith · Peso: Recarga, filtros y paginación
  document.getElementById('btn-refresh-zenith-weight-summary')?.addEventListener('click', loadZenithBodyWeightSummary);
  document.getElementById('form-filter-zenith-body-weight')?.addEventListener('submit', (e) => {
    e.preventDefault();
    loadZenithBodyWeightList(1);
  });
  document.getElementById('btn-reset-zenith-weight-filter')?.addEventListener('click', () => {
    document.getElementById('form-filter-zenith-body-weight')?.reset();
    loadZenithBodyWeightList(1);
  });
  document.getElementById('btn-refresh-zenith-weight-list')?.addEventListener('click', () => {
    loadZenithBodyWeightList(state.pagination.zenithBodyWeight.page);
  });
  document.getElementById('zenith-weight-prev-btn')?.addEventListener('click', () => {
    if (state.pagination.zenithBodyWeight.page > 1) {
      loadZenithBodyWeightList(state.pagination.zenithBodyWeight.page - 1);
    }
  });
  document.getElementById('zenith-weight-next-btn')?.addEventListener('click', () => {
    if (state.pagination.zenithBodyWeight.page < state.pagination.zenithBodyWeight.lastPage) {
      loadZenithBodyWeightList(state.pagination.zenithBodyWeight.page + 1);
    }
  });

  // Zenith · Ajustes: Recarga
  document.getElementById('btn-refresh-zenith-settings')?.addEventListener('click', loadZenithSettings);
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
      cluster: 'mt1', wsHost: 'localhost', wsPort: 6001, forceTLS: false,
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
      if (state.activeView === 'flowt-mail' && data?.app === 'flowt' && data?.resource === 'bank_emails') loadBankMailList();
      const list = document.getElementById('realtime-events');
      if (!list) return;
      list.prepend(el('li', { text: `${new Date().toLocaleTimeString('es-ES')} · ${JSON.stringify(data)}` }));
      while (list.childElementCount > 50) list.lastElementChild.remove();
    });
  } catch {
    if (generation === realtimeGeneration) realtimeStatus('No se pudo preparar la conexión.');
  }
}

// Correos bancarios: ningún dato remoto se inserta como HTML.
const bankMail = { selected: null, page: 1, lastPage: 1, version: 0, controlSequence: 0, wallets: [], categories: [] };

function resetBankMail() {
  bankMail.selected = null;
  bankMail.page = 1;
  bankMail.version++;
  bankMail.wallets = [];
  bankMail.categories = [];
  document.getElementById('form-mail-settings')?.reset();
  document.getElementById('mail-review')?.classList.add('hidden');
  for (const id of ['mail-email-list', 'mail-body', 'mail-movements', 'mail-connection-status', 'mail-key-status']) {
    document.getElementById(id)?.replaceChildren();
  }
}

function bankMailError(response) {
  if (response.ok) return false;
  const errors = response.data?.errors;
  showAlert('danger', errors ? Object.values(errors).flat().join(' ') : (response.data?.message || 'No se pudo completar la operación.'));
  return true;
}

async function loadBankMailView() {
  const userId = state.currentUser?.id;
  const response = await apiFetch('/api/v1/flowt/mail/settings');
  if (state.currentUser?.id !== userId || bankMailError(response)) return;
  const settings = response.data.data;
  document.getElementById('mail-model').value = settings.model;
  document.getElementById('mail-senders').value = settings.senders.join('\n');
  document.getElementById('mail-retention').value = settings.retention_days;
  document.getElementById('mail-confidence').value = settings.confidence_threshold;
  document.getElementById('mail-enabled').checked = settings.enabled;
  document.getElementById('mail-key-status').textContent = settings.has_gemini_api_key ? 'Hay una clave guardada.' : 'Falta la clave de Gemini.';
  const connection = response.data.connection;
  document.getElementById('mail-connection-status').textContent = connection
    ? `${connection.gmail_account} · ${connection.status} · Desde: ${formatDate(connection.read_from_at)} · Última consulta: ${formatDate(connection.last_read_at)}` : 'Gmail sin conectar.';
  document.getElementById('mail-disconnect').disabled = connection?.status !== 'active';
  await loadBankMailList();
}

async function loadBankMailList(page = bankMail.page) {
  const userId = state.currentUser?.id;
  const version = ++bankMail.version;
  const params = new URLSearchParams({ page: String(page), per_page: '25' });
  const filter = document.getElementById('mail-status-filter').value;
  if (filter) params.set('status', filter);
  const response = await apiFetch(`/api/v1/flowt/mail/emails?${params}`);
  if (version !== bankMail.version || state.currentUser?.id !== userId || bankMailError(response)) return;
  bankMail.page = response.data.meta.current_page;
  bankMail.lastPage = response.data.meta.last_page;
  const tbody = document.getElementById('mail-email-list');
  tbody.replaceChildren();
  for (const email of response.data.data) {
    const open = el('button', { text: 'Ver / revisar', className: 'btn btn-sm btn-outline', attrs: { type: 'button', id: `mail-open-${email.id}` } });
    open.addEventListener('click', () => openBankMail(email.id));
    tbody.appendChild(el('tr', { children: [
      el('td', { text: formatDate(email.received_at || email.created_at) }), el('td', { text: email.sender }),
      el('td', { text: email.subject }), el('td', { text: `${email.status} · ${email.attempts} intento(s)` }), el('td', { children: [open] }),
    ] }));
  }
  if (!tbody.childElementCount) tbody.appendChild(el('tr', { children: [el('td', { text: 'No hay correos con este filtro.', attrs: { colspan: 5 } })] }));
  document.getElementById('mail-page').textContent = `${bankMail.page} / ${bankMail.lastPage} · ${response.data.meta.total} correos`;
  document.getElementById('mail-prev').disabled = bankMail.page <= 1;
  document.getElementById('mail-next').disabled = bankMail.page >= bankMail.lastPage;
}

async function openBankMail(id) {
  const userId = state.currentUser?.id;
  const [response, wallets, categories] = await Promise.all([
    apiFetch(`/api/v1/flowt/mail/emails/${encodeURIComponent(id)}`), apiFetch('/api/v1/flowt/wallets?include_inactive=false'), apiFetch('/api/v1/flowt/categories'),
  ]);
  if (state.currentUser?.id !== userId || bankMailError(response) || bankMailError(wallets) || bankMailError(categories)) return;
  bankMail.selected = response.data.data;
  bankMail.wallets = wallets.data.data;
  bankMail.categories = categories.data.data;
  renderBankMailReview();
}

function renderBankMailReview() {
  const email = bankMail.selected;
  if (!email) return;
  document.getElementById('mail-review').classList.remove('hidden');
  document.getElementById('mail-review-title').textContent = `${email.subject} · ${email.status}`;
  document.getElementById('mail-review-reason').textContent = email.error_reason || '';
  document.getElementById('mail-body').textContent = email.body ?? 'Cuerpo eliminado por retención o todavía no disponible.';
  document.getElementById('mail-gmail-link').href = `https://mail.google.com/mail/u/0/#all/${encodeURIComponent(email.gmail_message_id)}`;
  const reviewable = email.status === 'needs_review';
  document.getElementById('mail-approve').disabled = !reviewable;
  document.getElementById('mail-add-movement').disabled = !reviewable;
  document.getElementById('mail-discard').disabled = !['needs_review', 'pending', 'failed'].includes(email.status);
  document.getElementById('mail-retry').disabled = email.status !== 'failed';
  document.getElementById('mail-movements').replaceChildren();
  const extracted = Array.isArray(email.extracted_movements) && email.extracted_movements.length ? email.extracted_movements : [{}];
  for (const movement of extracted) addBankMailMovement(movement, !reviewable);
}

function addBankMailMovement(movement = {}, disabled = false) {
  const container = document.getElementById('mail-movements');
  if (container.childElementCount >= 20) return;
  const index = bankMail.controlSequence++;
  const fieldset = el('fieldset', { className: 'card mt-4', attrs: { 'data-mail-movement': index } });
  fieldset.disabled = disabled;
  fieldset.appendChild(el('legend', { text: Number.isInteger(movement.confidence) ? `Movimiento · confianza ${movement.confidence}` : 'Movimiento corregido' }));
  const grid = el('div', { className: 'grid grid-2' });
  function control(name, label, type, value, choices) {
    const id = `mail-movement-${index}-${name}`;
    const input = el(choices ? 'select' : 'input', { className: 'form-control', attrs: { id, name, ...(choices ? {} : { type }) } });
    if (choices) {
      for (const [optionValue, text] of choices) input.appendChild(el('option', { text, attrs: { value: optionValue } }));
    }
    input.value = value ?? '';
    input.required = !['wallet_id', 'category_id'].includes(name);
    if (name === 'concept') input.maxLength = 100;
    grid.appendChild(el('div', { className: 'form-group', children: [el('label', { text: label, attrs: { for: id } }), input] }));
  }
  control('kind', 'Tipo', '', movement.kind || 'expense', [['expense', 'Gasto'], ['income', 'Ingreso']]);
  control('concept', 'Concepto', 'text', movement.description || '');
  control('amount', 'Importe EUR (por ejemplo 12,50)', 'text', movement.amount || '');
  const now = new Date();
  const localNow = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
  const date = /^\d{4}-\d{2}-\d{2}$/.test(movement.date || '') ? `${movement.date}T12:00` : localNow;
  control('date', 'Fecha y hora local del navegador', 'datetime-local', date);
  control('wallet_id', 'Cartera', '', '', [['', 'Suscripción o principal automáticamente'], ...bankMail.wallets.filter((wallet) => wallet.currency === 'EUR' && wallet.is_active).map((wallet) => [wallet.id, wallet.name])]);
  control('category_id', 'Categoría', '', movement.category_id || '', [['', 'Sin categoría'], ...bankMail.categories.map((category) => [category.id, category.label])]);
  fieldset.appendChild(grid);
  const remove = el('button', { text: 'Quitar movimiento', className: 'btn btn-sm btn-outline', attrs: { type: 'button', id: `mail-remove-${index}` } });
  remove.addEventListener('click', () => fieldset.remove());
  fieldset.appendChild(remove);
  container.appendChild(fieldset);
}

async function bankMailAction(action, body) {
  const id = bankMail.selected?.id;
  const userId = state.currentUser?.id;
  if (!id) return;
  const response = await apiFetch(`/api/v1/flowt/mail/emails/${encodeURIComponent(id)}/${action}`, { method: 'POST', body });
  if (state.currentUser?.id !== userId || bankMailError(response)) return;
  bankMail.selected = response.data.data;
  renderBankMailReview();
  await loadBankMailList();
}

function setupBankMailEvents() {
  document.getElementById('mail-refresh').addEventListener('click', loadBankMailView);
  document.getElementById('mail-status-filter').addEventListener('change', () => loadBankMailList(1));
  document.getElementById('mail-prev').addEventListener('click', () => loadBankMailList(bankMail.page - 1));
  document.getElementById('mail-next').addEventListener('click', () => loadBankMailList(bankMail.page + 1));
  document.getElementById('mail-add-movement').addEventListener('click', () => addBankMailMovement());
  document.getElementById('mail-discard').addEventListener('click', () => bankMailAction('discard'));
  document.getElementById('mail-retry').addEventListener('click', () => bankMailAction('retry'));
  document.getElementById('mail-connect').addEventListener('click', async () => {
    const response = await apiFetch('/api/v1/flowt/mail/gmail/connect', { method: 'POST' });
    if (bankMailError(response)) return;
    const url = new URL(response.data.data.url);
    if (url.origin === 'https://accounts.google.com') window.location.assign(url.href);
  });
  document.getElementById('mail-disconnect').addEventListener('click', async () => {
    const response = await apiFetch('/api/v1/flowt/mail/gmail', { method: 'DELETE' });
    if (!bankMailError(response)) loadBankMailView();
  });
  document.getElementById('form-mail-settings').addEventListener('submit', async (event) => {
    event.preventDefault();
    const keyInput = document.getElementById('mail-api-key');
    const body = {
      model: document.getElementById('mail-model').value,
      senders: document.getElementById('mail-senders').value.split(/[\n,]+/).map((sender) => sender.trim()).filter(Boolean),
      retention_days: Number(document.getElementById('mail-retention').value),
      confidence_threshold: Number(document.getElementById('mail-confidence').value), enabled: document.getElementById('mail-enabled').checked,
    };
    if (document.getElementById('mail-clear-key').checked) body.gemini_api_key = null;
    else if (keyInput.value) body.gemini_api_key = keyInput.value;
    const response = await apiFetch('/api/v1/flowt/mail/settings', { method: 'PUT', body });
    keyInput.value = '';
    document.getElementById('mail-clear-key').checked = false;
    if (!bankMailError(response)) { showAlert('success', 'Ajustes de correos guardados.'); loadBankMailView(); }
  });
  document.getElementById('form-mail-review').addEventListener('submit', async (event) => {
    event.preventDefault();
    const movements = [];
    for (const fieldset of document.querySelectorAll('[data-mail-movement]')) {
      const value = (name) => fieldset.querySelector(`[name="${name}"]`).value;
      const amount = value('amount').replace(',', '.');
      if (!/^(?:0|[1-9]\d{0,4})(?:\.\d{1,2})?$/.test(amount)) { showAlert('warning', 'Revisa los importes: usa coma o punto decimal sin separadores de miles.'); return; }
      const [whole, decimals = ''] = amount.split('.');
      const date = new Date(value('date'));
      if (Number.isNaN(date.getTime())) { showAlert('warning', 'Revisa la fecha.'); return; }
      movements.push({ kind: value('kind'), concept: value('concept'), amount_minor: Number(whole) * 100 + Number(decimals.padEnd(2, '0')), currency: 'EUR', occurred_at: date.toISOString(), wallet_id: value('wallet_id') || null, category_id: value('category_id') || null });
    }
    if (!movements.length) { showAlert('warning', 'Añade al menos un movimiento.'); return; }
    await bankMailAction('approve', { movements });
  });
}

document.addEventListener('DOMContentLoaded', async () => {
  setupBankMailEvents();
  document.getElementById('btn-realtime-connect')?.addEventListener('click', connectRealtime);
  document.getElementById('btn-realtime-disconnect')?.addEventListener('click', () => disconnectRealtime());
  document.getElementById('btn-realtime-clear')?.addEventListener('click', () => {
    const list = document.getElementById('realtime-events');
    if (list) clearNode(list);
  });
  setupGlobalEvents();
  const isGoogleOk = handleGoogleCallbackParams();
  const user = await checkSession();
  const gmailResult = new URLSearchParams(window.location.search).get('gmail');
  if (gmailResult) {
    const cleanUrl = new URL(window.location.href);
    cleanUrl.searchParams.delete('gmail');
    window.history.replaceState({}, '', cleanUrl);
    showAlert(gmailResult === 'connected' ? 'success' : 'warning', gmailResult === 'connected' ? 'Gmail conectado.' : 'No se pudo conectar Gmail. Vuelve a intentarlo.');
  }
  if (user && gmailResult) {
    navigateTo('flowt-mail');
  } else if (user) {
    navigateTo('account');
  } else if (isGoogleOk) {
    navigateTo('account');
  } else {
    navigateTo('auth');
  }
});
