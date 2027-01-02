import RFB from './core/rfb.js';

const SAFE_BRAND_DATA_IMAGE_PATTERN = /^data:image\/(?:png|jpeg|gif|webp|x-icon);base64,[a-z0-9+/=]+$/i;

// ---- DOM ----
const container = document.getElementById('noVNC_container');
const statusEl = document.getElementById('noVNC_status');
const transEl = document.getElementById('noVNC_transition');
const transText = document.getElementById('noVNC_transition_text');
const errorEl = document.getElementById('noVNC_error');
const errorTitleEl = document.getElementById('noVNC_error_title');
const errorMsgEl = document.getElementById('noVNC_error_message');
const controlBar = document.getElementById('noVNC_control_bar');
const barHandle = document.getElementById('noVNC_control_bar_handle');
const btnKeyboard = document.getElementById('btn_keyboard');
const keyboardProxy = document.getElementById('noVNC_kbd_proxy');
const btnCad = document.getElementById('btn_cad');
const btnClipboard = document.getElementById('btn_clipboard');
const btnFullscreen = document.getElementById('btn_fullscreen');
const btnDisconnect = document.getElementById('btn_disconnect');
const btnRetry = document.getElementById('btn_retry');
const panelClipboard = document.getElementById('panel_clipboard');
const clipboardText = document.getElementById('clipboard_text');

let rfb = null;
let disconnectRequestedByUser = null;
let statusTimer = null;
let connectSeq = 0;

// ---- 移动端键盘支持 ----
const isTouchDevice = (() => {
  try {
    return window.matchMedia('(pointer: coarse)').matches || 'ontouchstart' in window;
  } catch {
    return 'ontouchstart' in window;
  }
})();

// 桌面端点击「键盘」等同于聚焦远程桌面，物理键盘由 noVNC 直接接管。
function focusDesktop() {
  try {
    rfb?.focus?.();
    return;
  } catch {}
  container.querySelector('canvas')?.focus?.();
}

// 移动端没有物理键盘，必须借助一个真实可聚焦的输入框唤起系统软键盘。
// 代理框始终处于清空状态，只负责捕获输入法提交的字符并转发到远程桌面。
function openSoftKeyboard() {
  keyboardProxy.value = '';
  keyboardProxy.focus({ preventScroll: true });
}

function closeSoftKeyboard() {
  keyboardProxy.blur();
  focusDesktop();
}

btnKeyboard.addEventListener('click', (e) => {
  e.stopPropagation();
  if (!isTouchDevice) {
    focusDesktop();
    return;
  }
  if (document.activeElement === keyboardProxy) {
    closeSoftKeyboard();
  } else {
    openSoftKeyboard();
  }
});

keyboardProxy.addEventListener('input', () => {
  const text = keyboardProxy.value;
  keyboardProxy.value = '';
  if (rfb && text) rfb.clipboardPasteFrom(text);
});

// 输入法组合结束（回车上屏、候选词上屏等）同样以粘贴方式注入，
// 既不依赖 keysym 映射，也天然支持中文等非 ASCII 字符。
keyboardProxy.addEventListener('compositionend', () => {
  const text = keyboardProxy.value;
  keyboardProxy.value = '';
  if (rfb && text) rfb.clipboardPasteFrom(text);
});

keyboardProxy.addEventListener('keydown', (e) => {
  // 代理框已占位时按回车提交；其余按键交给 noVNC 的按键映射，不在此处拦截。
  if (e.key === 'Enter') {
    e.preventDefault();
    if (rfb) rfb.clipboardPasteFrom('\n');
  } else if (e.key === 'Escape') {
    keyboardProxy.blur();
    focusDesktop();
  }
});

keyboardProxy.addEventListener('blur', () => focusDesktop());

// 移动端软键盘弹出时浏览器会压缩可视高度，重新触发 noVNC 的画面缩放计算。
if (window.visualViewport) {
  window.visualViewport.addEventListener('resize', () => {
    window.dispatchEvent(new Event('resize'));
  });
}

// ---- 状态条 ----
function showStatus(text, type = 'normal', autohide = 3000) {
  clearTimeout(statusTimer);
  statusEl.textContent = text;
  statusEl.className = `open ${type}`;
  if (autohide > 0) {
    statusTimer = setTimeout(() => statusEl.classList.remove('open'), autohide);
  }
}
statusEl.addEventListener('click', () => statusEl.classList.remove('open'));

// ---- 控制栏开关 ----
barHandle.addEventListener('click', () => controlBar.classList.toggle('open'));

// ---- 面板开关（点击外部关闭） ----
function togglePanel(panel) {
  const isOpen = panel.classList.contains('open');
  document.querySelectorAll('.noVNC_panel').forEach((p) => p.classList.remove('open'));
  if (!isOpen) panel.classList.add('open');
}
document.addEventListener('click', (e) => {
  if (!e.target.closest('.noVNC_panel') && !e.target.closest('.noVNC_button')) {
    document.querySelectorAll('.noVNC_panel').forEach((p) => p.classList.remove('open'));
  }
});

btnClipboard.addEventListener('click', (e) => {
  e.stopPropagation();
  togglePanel(panelClipboard);
});

// ---- 全屏 ----
btnFullscreen.addEventListener('click', () => {
  if (!document.fullscreenElement) {
    document.documentElement.requestFullscreen?.();
  } else {
    document.exitFullscreen?.();
  }
});

// ---- Ctrl+Alt+Del ----
btnCad.addEventListener('click', () => rfb?.sendCtrlAltDel());

// ---- 断开 ----
btnDisconnect.addEventListener('click', () => {
  disconnectRequestedByUser = rfb;
  rfb?.disconnect();
});

// ---- 重试与标题关闭 ----
btnRetry.addEventListener('click', connectVnc);
errorTitleEl?.addEventListener('click', () => window.close());

// ---- 剪贴板同步 ----
clipboardText.addEventListener('change', () => {
  if (rfb) rfb.clipboardPasteFrom(clipboardText.value);
});

// ---- 错误/成功状态 ----
function setConnected(yes) {
  btnCad.disabled = !yes;
  btnDisconnect.disabled = !yes;
}

function showError(msg) {
  transEl.classList.remove('show');
  errorMsgEl.textContent = msg || '未知错误';
  errorEl.classList.add('show');
  setConnected(false);
}

function hideError() {
  errorEl.classList.remove('show');
}

// ---- 站点图标同步 ----
// vnc.html 是独立静态页，拿不到控制台的 Pinia store，
// 因此直接读公开的站点配置接口，让 favicon 跟随后台「站点 Favicon」设置。
function applyFavicon(href, apiBase) {
  const value = String(href || '').trim();
  if (!value) return;

  const resolved = resolveBrandAsset(value, apiBase);
  if (!resolved) return;

  let link = document.querySelector("link[rel~='icon']");
  if (!link) {
    link = document.createElement('link');
    link.rel = 'icon';
    document.head.appendChild(link);
  }
  link.href = resolved;
  link.removeAttribute('type');
}

// 后端返回的站点图标可能是相对路径：/uploads、/media 由 API 域托管，
// 其余相对路径（如默认 /branding/logo1.svg）属于 console 域，需要按来源分别解析。
function resolveBrandAsset(value, apiBase) {
  const cleaned = String(value || '')
    .replace(/[\u0000-\u001F\u007F]+/g, '')
    .trim();
  if (!cleaned || /^[/\\]{2}/.test(cleaned)) return '';

  if (/^data:/i.test(cleaned)) {
    return SAFE_BRAND_DATA_IMAGE_PATTERN.test(cleaned) ? cleaned : '';
  }

  if (/^https?:\/\//i.test(cleaned)) {
    try {
      const parsed = new URL(cleaned);
      if ((parsed.protocol !== 'http:' && parsed.protocol !== 'https:') || parsed.username || parsed.password) {
        return '';
      }
      return parsed.href;
    } catch {
      return '';
    }
  }

  if (/^[a-z][a-z\d+\-.]*:/i.test(cleaned)) return '';

  const normalized = cleaned.replace(/\\/g, '/');
  if (/^\/\//.test(normalized)) return '';
  const path = normalized.startsWith('/') ? normalized : `/${normalized}`;

  try {
    const origin = /(?:^|\/)(?:uploads|media)\//i.test(path) ? apiBase.origin : location.origin;
    return new URL(path, origin).toString();
  } catch {
    return '';
  }
}

async function syncSiteFavicon() {
  try {
    const apiBase = await trustedApiBase;
    const data = await readJson(apiBase, '/v2/site/config', '站点图标获取失败');
    applyFavicon(data?.site_favicon, apiBase);
  } catch {
    // 图标属于非关键路径，接口失败时保留 <head> 中原有的默认 favicon
  }
}

// ---- URL 参数工具 ----
function q(name, def = '') {
  return new URLSearchParams(location.search).get(name) || def;
}

function readStorageValue(storage, key) {
  try {
    return storage?.getItem?.(key) || '';
  } catch {
    return '';
  }
}

// 读取 storage 前的属性访问本身就可能因跨域 iframe 限制抛出 SecurityError，
// 因此统一在 getter 外层包裹 try/catch，任何异常都静默跳过当前候选。
function safeResolveStorage(getter) {
  try {
    return getter();
  } catch {
    return null;
  }
}

function parseApiBase(value) {
  const raw = typeof value === 'string' ? value.trim() : '';
  if (/[\\\s?#]/.test(raw) || !/^(?:https?:\/\/[^/]|\/(?!\/))/i.test(raw)) return null;

  try {
    const parsed = new URL(raw, location.origin);
    if (
      !['http:', 'https:'].includes(parsed.protocol) ||
      parsed.username ||
      parsed.password ||
      (location.protocol === 'https:' && parsed.protocol !== 'https:')
    ) {
      return null;
    }
    return parsed;
  } catch {
    return null;
  }
}

function matchesApiBase(apiBase, launchBase) {
  const launch = parseApiBase(launchBase);
  if (!launch || launch.origin !== apiBase.origin) return false;

  const apiPath = apiBase.pathname.replace(/\/+$/, '');
  const launchPath = launch.pathname.replace(/\/+$/, '');
  // 后端使用公开 APP_URL 发链接，控制台构建在同一路径下追加 /api。
  return launchPath === apiPath || launchPath === apiPath.replace(/\/api$/, '');
}

async function loadTrustedApiBase() {
  const config = await fetch(new URL('./deployment-config.json', location.href), {
    mode: 'same-origin',
    credentials: 'omit',
    redirect: 'error',
    cache: 'no-store',
  })
    .then((response) => (response.ok ? response.json() : null))
    .catch(() => null);

  const apiBase = parseApiBase(config?.apiBase);
  const candidates = new URLSearchParams(location.search).getAll('api_base');
  if (!apiBase || candidates.length !== 1 || !matchesApiBase(apiBase, candidates[0])) {
    throw new Error('VNC API 基址缺失或无效');
  }
  return apiBase;
}

async function readJson(apiBase, path, fallbackMessage, authenticated = false) {
  const res = await fetch(`${apiBase.href.replace(/\/+$/, '')}${path}`, {
    credentials: authenticated ? 'include' : 'omit',
    redirect: 'error',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      ...(authenticated ? { 'X-Browser-Session': 'v1' } : {}),
    },
  });
  const json = await res.json().catch(() => ({}));
  if (!res.ok || json.code !== 0) {
    throw new Error(json.message || fallbackMessage);
  }
  return json.data || {};
}

function isVncToken(token) {
  return typeof token === 'string' && /^[a-f0-9]{48}$/.test(token);
}

function buildRelayUrl(apiBase, { token, relay_path: relayPath }) {
  if (!isVncToken(token) || typeof relayPath !== 'string' || !/^\/(?!\/)/.test(relayPath) || /[\\\s]/.test(relayPath)) {
    throw new Error('VNC 中转地址无效');
  }

  // relay_path 由换票接口返回，是 API 站点根下的路径（常见为 /ws/vnc）。
  const relayUrl = new URL(relayPath, apiBase.origin);
  if (relayUrl.origin !== apiBase.origin || relayUrl.hash) {
    throw new Error('VNC 中转地址无效');
  }
  relayUrl.protocol = apiBase.protocol === 'https:' ? 'wss:' : 'ws:';
  relayUrl.searchParams.set('token', token);
  return relayUrl.toString();
}

function buildInitialCredentials(params) {
  const creds = {};
  const username = String(params?.username || '').trim();
  const target = String(params?.target || '').trim();
  const password = String(params?.password ?? '').trim();
  const hasPasswordParam = Object.prototype.hasOwnProperty.call(params || {}, 'password');

  if (username) {
    creds.username = username;
  }

  if (target) {
    creds.target = target;
  }

  if (password || hasPasswordParam) {
    creds.password = password;
    return creds;
  }

  // 用户侧 VNC 按免输入密码处理；公开 token 响应不下发真实密码，
  // 未取到本地临时凭据时只提交空密码，避免浏览器弹窗向用户索要 VNC 密码。
  creds.password = '';

  return creds;
}

const VNC_CREDENTIAL_STORAGE_PREFIX = 'turaidc:vnc-credentials:';

function normalizeVncCredentialsPayload(payload) {
  if (!payload || typeof payload !== 'object') return null;

  const credentials = {};
  const username = String(payload.username || '').trim();
  const target = String(payload.target || '').trim();
  const password = String(payload.password || '').trim();

  if (username) credentials.username = username;
  if (target) credentials.target = target;
  if (password) credentials.password = password;

  return Object.keys(credentials).length > 0 ? credentials : null;
}

function readAndForgetStoredVncCredentials(token) {
  const key = `${VNC_CREDENTIAL_STORAGE_PREFIX}${String(token || '').trim()}`;
  if (key === VNC_CREDENTIAL_STORAGE_PREFIX) return null;

  const candidates = [
    () => window.sessionStorage,
    () => (window.parent && window.parent !== window ? window.parent.sessionStorage : null),
    () => (window.opener ? window.opener.sessionStorage : null),
  ];

  for (const getStorage of candidates) {
    const storage = safeResolveStorage(getStorage);
    const raw = readStorageValue(storage, key);
    if (!raw) continue;

    try {
      storage?.removeItem?.(key);
    } catch {}

    try {
      const parsed = JSON.parse(raw);
      const credentials = normalizeVncCredentialsPayload(parsed);
      if (credentials) return credentials;
    } catch {}
  }

  return null;
}

async function exchangeVncToken(apiBase, token) {
  if (!isVncToken(token)) throw new Error('VNC 启动凭据无效');
  return await readJson(apiBase, `/v2/client/vnc-tokens/${encodeURIComponent(token)}`, 'VNC 链接已失效，请重新获取');
}

function resolveConnection(apiBase, launchToken, relaySession, freshCredentials) {
  const url = buildRelayUrl(apiBase, relaySession);
  const localCredentials =
    normalizeVncCredentialsPayload(freshCredentials) || readAndForgetStoredVncCredentials(launchToken);
  const params = { username: relaySession.username, target: relaySession.target, ...localCredentials };
  return { url, credentials: buildInitialCredentials(params) };
}

async function renewConnection(apiBase, serviceId) {
  const id = Number(serviceId || 0);
  if (!Number.isSafeInteger(id) || id <= 0) {
    throw new Error('服务编号无效，无法重新获取 VNC 连接');
  }

  const data = await readJson(apiBase, `/v2/client/services/${id}/vnc`, '重新获取 VNC 连接失败', true);
  const freshUrl = String(data.url || '').trim();
  if (!freshUrl) {
    throw new Error('未获取到新的 VNC 链接');
  }

  const freshLocation = new URL(freshUrl, location.origin);
  const freshApiBases = freshLocation.searchParams.getAll('api_base');
  if (
    freshLocation.origin !== location.origin ||
    freshLocation.pathname !== location.pathname ||
    freshLocation.username ||
    freshLocation.password ||
    freshApiBases.length > 1 ||
    (freshApiBases.length && !matchesApiBase(apiBase, freshApiBases[0]))
  ) {
    throw new Error('新的 VNC 链接地址无效');
  }

  const freshTokens = freshLocation.searchParams.getAll('token');
  if (freshTokens.length !== 1 || !isVncToken(freshTokens[0])) {
    throw new Error('新的 VNC 链接缺少启动凭据');
  }
  const [freshToken] = freshTokens;
  const relaySession = await exchangeVncToken(apiBase, freshToken);
  const connection = resolveConnection(apiBase, freshToken, relaySession, data.vnc_credentials);

  const viewerUrl = new URL(location.href);
  viewerUrl.search = new URLSearchParams({
    api_base: q('api_base'),
    service_id: String(id),
    token: freshToken,
  }).toString();
  history.replaceState(null, '', viewerUrl);
  return connection;
}

async function resolveConnectionForViewer(apiBase) {
  const token = q('token');
  const serviceId = q('service_id') || q('sid');
  if (token) {
    let relaySession;
    try {
      relaySession = await exchangeVncToken(apiBase, token);
    } catch (error) {
      if (serviceId) {
        return await renewConnection(apiBase, serviceId);
      }
      throw error;
    }
    return resolveConnection(apiBase, token, relaySession);
  }

  if (serviceId) {
    return await renewConnection(apiBase, serviceId);
  }

  throw new Error('VNC 连接参数无效');
}

// ---- 主连接逻辑 ----

/**
 * 旁听 RFB 底层 WebSocket 的 close 事件，取出 Relay 下发的关闭原因。
 *
 * noVNC 的 disconnect 事件只带 clean 标记，会把 code/reason 丢在日志里。Relay 在
 * 「上游握手成功但一直没有 RFB 数据」时会以 1011 + 原因关闭，用户需要看到
 * 「上游 VNC 无响应」而不是笼统的连接中断。RFB 实例在构造时同步建好 _sock，
 * 这里挂到它内部 WebSocket 的 onclose 之前即可（noVNC 自身 handler 不变）。
 */
function watchRelayCloseReason(rfbInstance, onReason) {
  try {
    const sock = rfbInstance?._sock?._websocket;
    if (!sock) return;
    sock.addEventListener('close', (event) => {
      if (!event || event.wasClean === false) return;
      const reason = String(event.reason || '').trim();
      if (!reason) return;
      onReason(reason);
    });
  } catch (_) {
    // 旁听失败不影响主连接流程
  }
}

async function connectVnc() {
  const seq = ++connectSeq;
  const previous = rfb;
  rfb = null;
  disconnectRequestedByUser = null;
  if (previous) {
    try {
      previous.disconnect();
    } catch (_) {}
  }
  hideError();
  setConnected(false);
  transText.textContent = '正在连接远程桌面...';
  transEl.classList.add('show');

  try {
    const apiBase = await trustedApiBase;
    if (seq !== connectSeq) return;
    const { url, credentials: creds } = await resolveConnectionForViewer(apiBase);
    if (seq !== connectSeq) return;
    let disconnectMessage = '';
    const connection = new RFB(container, url, { credentials: creds });
    if (seq !== connectSeq) {
      try {
        connection.disconnect();
      } catch (_) {}
      return;
    }
    rfb = connection;
    // Relay 在上游长时间无数据时会带着原因关闭（1011）。noVNC 自身的 disconnect
    // 事件里拿不到 reason，这里在底层 WebSocket 上旁听一次，把原因透给错误层。
    watchRelayCloseReason(connection, (message) => {
      disconnectMessage = message;
    });
    rfb.scaleViewport = true;
    // 部分上游 VNC 服务不支持 noVNC 的远程分辨率协商，开启后会持续警告 Invalid screen layout。
    // 保留本地缩放即可，避免向服务端发送 resize 请求。
    rfb.resizeSession = false;
    rfb.background = '#313131';

    rfb.addEventListener('connect', () => {
      transEl.classList.remove('show');
      setConnected(true);
      showStatus('已连接', 'normal', 3000);
      controlBar.classList.remove('open');
      window.dispatchEvent(new Event('resize'));
    });

    connection.addEventListener('disconnect', () => {
      if (rfb !== connection) return;
      setConnected(false);
      // noVNC 可能把已连接后的上游断开标记为 clean，重连提示以用户动作判断。
      if (disconnectRequestedByUser === connection) {
        disconnectRequestedByUser = null;
        showStatus('已断开连接', 'normal', 4000);
      } else {
        // 上游网关有并发槽位限制，链接失效由 relay 侧自动重取（见 VncRelayCommand）。
        // Relay 主动关闭时会带具体原因（如「上游 VNC 无响应」），优先展示。
        showError(disconnectMessage || 'VNC 连接已中断，请点击「重新尝试」重新连接。');
      }
    });

    rfb.addEventListener('desktopname', (e) => {
      const name = String(e.detail?.name || '');
      if (name) showStatus(`已连接：${name}`, 'normal', 4000);
    });

    rfb.addEventListener('clipboard', (e) => {
      clipboardText.value = e.detail?.text || '';
    });

    rfb.addEventListener('credentialsrequired', async () => {
      if (creds.password !== undefined) {
        rfb.sendCredentials(creds);
        return;
      }

      showError('VNC 免密认证参数缺失，请刷新连接后重试');
    });
  } catch (err) {
    if (seq !== connectSeq) return;
    const detail = err?.message || 'VNC 连接失败';
    showError(detail);
    console.error('[VNC] connectVnc 失败:', detail, err);
  }
}

function disconnectOnLeave() {
  connectSeq += 1;
  const active = rfb;
  rfb = null;
  if (!active) return;
  try {
    active.disconnect();
  } catch (_) {}
}

window.addEventListener('pagehide', disconnectOnLeave);
window.addEventListener('beforeunload', disconnectOnLeave);

// 图标同步与建连共同等待可信配置，通过校验后分别发起。
const trustedApiBase = loadTrustedApiBase();
syncSiteFavicon();
connectVnc();
