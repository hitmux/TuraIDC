// 控制台面板本地运行时：兼容旧版 SweetAlert，并把跨源弹窗请求交给父页面。
(function () {
  if (window.Swal && typeof window.Swal.fire === 'function' && !window.__turaSwalCompat) {
    window.__turaSwalCompat = true;
    var rawFire = window.Swal.fire.bind(window.Swal);
    var icons = ['success', 'error', 'warning', 'info', 'question'];
    window.Swal.fire = function () {
      var args = Array.prototype.slice.call(arguments);
      if (args.length === 1 && args[0] && typeof args[0] === 'object' && args[0].type) {
        if (!args[0].icon && icons.indexOf(args[0].type) !== -1) {
          args[0].icon = args[0].type;
        }
        delete args[0].type;
      }
      return rawFire.apply(null, args);
    };
  }

  if (window.__turaPopupBridge) {
    return;
  }
  window.__turaPopupBridge = true;

  var eventName = 'tura:open-url';
  var nativeOpen = window.open.bind(window);
  var parentOrigin = '';
  try { parentOrigin = new URLSearchParams(window.location.hash.slice(1)).get('parent') || ''; } catch (error) {}
  try { if (window.parent === window || new URL(parentOrigin).origin !== parentOrigin) parentOrigin = ''; } catch (error) { parentOrigin = ''; }

  function isHttpUrl(value) {
    try {
      var protocol = new URL(String(value), window.location.href).protocol;
      return protocol === 'http:' || protocol === 'https:';
    } catch (error) {
      return false;
    }
  }

  window.open = function (url, target, features) {
    var href = String(url == null ? '' : url);
    if (!href || !isHttpUrl(href)) {
      return nativeOpen(url, target, features);
    }
    if (target === '_top' || target === '_parent' || target === 'top' || target === 'parent') {
      return nativeOpen(url, target, features);
    }

    var absoluteUrl = new URL(href, window.location.href).href;
    if (window.parent === window) {
      return nativeOpen(absoluteUrl, '_blank', 'noopener,noreferrer');
    }

    if (parentOrigin) {
      window.parent.postMessage({ type: eventName, url: absoluteUrl }, parentOrigin);
    }
    return null;
  };

  if (window.__turaPanelActionRuntime) {
    return;
  }
  window.__turaPanelActionRuntime = true;

  function renderActionResult(form, value, isError) {
    var target = form.querySelector('[data-tura-result]');
    if (!target) return;
    target.textContent = value;
    target.classList.toggle('error', Boolean(isError));
  }

  function applyActionResult(form, result) {
    var payload = result.payload || {};
    var message = payload.msg || payload.message || (result.ok ? '操作已提交' : '操作失败，请稍后重试');
    renderActionResult(form, String(message), !result.ok || Number(payload.status) >= 400);
    window.dispatchEvent(new CustomEvent('tura:panel-action-result', { detail: payload }));
  }

  // 票据 Cookie 不因 sandbox 的 opaque origin 泄露给面板 DOM。
  // 表单字段经 MessageChannel 交给父页，父页只向当前服务的 actions 端点提交。
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || String(form.tagName).toLowerCase() !== 'form') return;
    event.preventDefault();
    var destination = new URL('actions', window.location.href);
    try {
      var method = String(form.getAttribute('method') || 'get').toLowerCase();
      var action = new URL(form.getAttribute('action') || 'actions', window.location.href);
      if (method !== 'post' || action.href !== destination.href) {
        renderActionResult(form, '操作地址无效', true);
        return;
      }
    } catch (error) {
      renderActionResult(form, '操作地址无效', true);
      return;
    }

    var formData = new FormData(form);
    if (window.parent === window) {
      fetch(destination, {
        method: 'POST',
        body: formData,
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        redirect: 'error',
      }).then(function (response) {
        return response.json().then(function (payload) {
          applyActionResult(form, { ok: response.ok, payload: payload });
        });
      }).catch(function () {
        applyActionResult(form, { ok: false });
      });
      return;
    }

    if (!parentOrigin || typeof MessageChannel !== 'function') {
      renderActionResult(form, '面板动作通道不可用，请刷新页面重试', true);
      return;
    }

    var channel = new MessageChannel();
    var timer = window.setTimeout(function () {
      channel.port1.close();
      renderActionResult(form, '操作失败，请稍后重试', true);
    }, 15000);
    channel.port1.onmessage = function (message) {
      window.clearTimeout(timer);
      channel.port1.close();
      applyActionResult(form, message.data || {});
    };

    var fields = Array.from(formData.entries());
    window.parent.postMessage({ type: 'tura:panel-action', fields: fields }, parentOrigin, [channel.port2]);
  });
})();
