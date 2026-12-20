/* =====================================================================
   前端主脚本：主题系统 / 通用 API / 登录通行密钥 / 聊天页
   单文件 + 原生 JS，无构建链。
   ===================================================================== */
(function () {
  'use strict';

  var AI = (window.AI = window.AI || {});

  // 子目录部署支持：AI_BASE 由 PHP 按 APP_URL 输出（根目录部署时为 ""）
  // 统一走 index.php?r=/route，避免依赖服务器的伪静态/rewrite 配置
  AI.base = String(window.AI_BASE || '').replace(/\/+$/, '');
  AI.url = function (path) {
    path = String(path == null ? '/' : path);
    var qpos = path.indexOf('?');
    var route = qpos >= 0 ? path.slice(0, qpos) : path;
    var query = qpos >= 0 ? path.slice(qpos + 1) : '';
    if (route.charAt(0) !== '/') { route = '/' + route; }
    var out = AI.base + '/index.php?r=' + encodeURIComponent(route);
    if (query) { out += '&' + query; }
    return out;
  };

  // ---------------------------------------------------------------
  // 基础工具
  // ---------------------------------------------------------------
  AI.csrf = function () {
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
  };

  AI.escape = function (text) {
    return String(text == null ? '' : text)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  };

  AI.api = async function (url, options) {
    url = AI.url(url);
    options = options || {};
    var headers = Object.assign({ 'Accept': 'application/json' }, options.headers || {});
    var body = options.body;
    if (options.method && options.method !== 'GET' && options.method !== 'HEAD') {
      headers['X-CSRF-Token'] = AI.csrf();
    }
    if (body && !(body instanceof FormData)) {
      headers['Content-Type'] = 'application/json';
      body = JSON.stringify(body);
    }
    var res = await fetch(url, {
      method: options.method || 'GET',
      headers: headers,
      body: body,
      credentials: 'same-origin'
    });
    var data = null;
    try { data = await res.json(); } catch (e) { data = null; }
    if (!res.ok) {
      var msg = data && data.error ? data.error.message : ('请求失败 HTTP ' + res.status);
      var err = new Error(msg);
      err.code = data && data.error ? data.error.code : 'http_' + res.status;
      err.status = res.status;
      throw err;
    }
    return data;
  };

  AI.b64urlToBytes = function (text) {
    var s = String(text).replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) { s += '='; }
    var raw = atob(s);
    var bytes = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) { bytes[i] = raw.charCodeAt(i); }
    return bytes;
  };

  AI.bytesToB64url = function (buffer) {
    var bytes = new Uint8Array(buffer);
    var s = '';
    for (var i = 0; i < bytes.length; i++) { s += String.fromCharCode(bytes[i]); }
    return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  };

  AI.fmtNumber = function (n) {
    n = Number(n || 0);
    if (n >= 1e9) { return (n / 1e9).toFixed(2) + 'B'; }
    if (n >= 1e6) { return (n / 1e6).toFixed(2) + 'M'; }
    if (n >= 1e4) { return (n / 1e4).toFixed(1) + '万'; }
    return String(Math.round(n));
  };

  AI.fmtTime = function (utc) {
    if (!utc) { return ''; }
    var d = new Date(String(utc).replace(' ', 'T') + 'Z');
    if (isNaN(d.getTime())) { return utc; }
    var p = function (x) { return x < 10 ? '0' + x : String(x); };
    return (d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
  };

  // ---------------------------------------------------------------
  // 主题：预设 + 深浅 + 强调色（与 head 内联脚本共用同一套逻辑）
  // ---------------------------------------------------------------
  var PRESET_COLORS = {
    ink: ['#fbfbfa', '#16181d', '#6b7280', '#e5e5e2'],
    graphite: ['#f2f4f6', '#4b5563', '#22262b', '#dcdfe3'],
    indigo: ['#f8f8fd', '#4f46e5', '#1d2033', '#e3e1f0'],
    sand: ['#fbf7f0', '#a4642b', '#2b2620', '#e8dfd0'],
    pine: ['#f6f9f6', '#2f6f4f', '#1c2520', '#dde8de'],
    sakura: ['#fcf8f9', '#b25b78', '#2a2226', '#efe2e7']
  };
  AI.PRESET_COLORS = PRESET_COLORS;

  AI.hexToRgb = function (hex) {
    var h = String(hex).replace('#', '');
    if (h.length === 3) { h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2]; }
    return { r: parseInt(h.slice(0, 2), 16), g: parseInt(h.slice(2, 4), 16), b: parseInt(h.slice(4, 6), 16) };
  };

  /** 相对亮度 + 0.179 阈值决定黑字还是白字，保证按钮永远可读 */
  AI.accentFg = function (hex) {
    var c = AI.hexToRgb(hex);
    var srgb = [c.r, c.g, c.b].map(function (v) {
      v = v / 255;
      return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
    });
    var luminance = 0.2126 * srgb[0] + 0.7152 * srgb[1] + 0.0722 * srgb[2];
    return luminance > 0.179 ? '#111111' : '#ffffff';
  };

  AI.accentSoft = function (hex) {
    var c = AI.hexToRgb(hex);
    return 'rgba(' + c.r + ', ' + c.g + ', ' + c.b + ', 0.12)';
  };

  AI.readTheme = function () {
    try {
      var saved = JSON.parse(localStorage.getItem('ai-theme') || '{}');
      if (saved && saved.preset) { return saved; }
    } catch (e) { /* ignore */ }
    var el = document.documentElement;
    return {
      preset: el.getAttribute('data-preset') || 'ink',
      mode: el.getAttribute('data-mode') || 'system',
      accent: el.style.getPropertyValue('--accent') || '#16181d'
    };
  };

  AI.applyTheme = function (theme) {
    var el = document.documentElement;
    var preset = PRESET_COLORS[theme.preset] ? theme.preset : 'ink';
    var mode = ['system', 'light', 'dark'].indexOf(theme.mode) >= 0 ? theme.mode : 'system';
    var accent = /^#[0-9a-fA-F]{6}$/.test(theme.accent || '') ? theme.accent : '#16181d';
    var resolved = mode === 'system'
      ? (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
      : mode;
    el.setAttribute('data-preset', preset);
    el.setAttribute('data-mode', mode);
    el.setAttribute('data-theme', resolved);
    el.style.setProperty('--accent', accent);
    el.style.setProperty('--accent-fg', AI.accentFg(accent));
    el.style.setProperty('--accent-soft', AI.accentSoft(accent));
  };

  AI.saveTheme = function (theme, persistLocal) {
    AI.applyTheme(theme);
    if (persistLocal !== false) {
      try { localStorage.setItem('ai-theme', JSON.stringify(theme)); } catch (e) { /* ignore */ }
    }
  };

  AI.serverTheme = (function () {
    var el = document.documentElement;
    return {
      preset: el.getAttribute('data-preset') || 'ink',
      mode: el.getAttribute('data-mode') || 'system',
      accent: el.style.getPropertyValue('--accent') || '#16181d'
    };
  })();

  // 跟随系统：系统切换深浅时实时更新
  if (window.matchMedia) {
    var mq = window.matchMedia('(prefers-color-scheme: dark)');
    var onChange = function () {
      var t = AI.readTheme();
      if ((t.mode || 'system') === 'system') { AI.applyTheme(t); }
    };
    if (mq.addEventListener) { mq.addEventListener('change', onChange); }
    else if (mq.addListener) { mq.addListener(onChange); }
  }

  // ---------------------------------------------------------------
  // Markdown 渲染 + 消毒
  // ---------------------------------------------------------------
  function sanitize(html) {
    var tpl = document.createElement('template');
    tpl.innerHTML = html;
    var blocked = ['SCRIPT', 'IFRAME', 'OBJECT', 'EMBED', 'STYLE', 'LINK', 'META', 'FORM'];
    tpl.content.querySelectorAll('*').forEach(function (node) {
      if (blocked.indexOf(node.tagName) >= 0) {
        node.remove();
        return;
      }
      Array.prototype.slice.call(node.attributes).forEach(function (attr) {
        var name = attr.name.toLowerCase();
        var value = String(attr.value || '');
        if (name.indexOf('on') === 0) { node.removeAttribute(attr.name); return; }
        if ((name === 'href' || name === 'src') && /^\s*javascript:/i.test(value)) {
          node.removeAttribute(attr.name);
        }
      });
    });
    return tpl.innerHTML;
  }

  AI.renderMarkdown = function (text) {
    if (!window.marked) {
      return '<div class="md">' + AI.escape(text).replace(/\n/g, '<br>') + '</div>';
    }
    // marked 不做消毒，这里必须自己清洗，避免 prompt injection 注入脚本
    var html = window.marked.parse(String(text || ''), { gfm: true, breaks: true });
    return '<div class="md">' + sanitize(html) + '</div>';
  };

  AI.highlight = function (root) {
    if (!window.hljs || !root) { return; }
    root.querySelectorAll('pre code').forEach(function (block) {
      try { window.hljs.highlightElement(block); } catch (e) { /* ignore */ }
    });
  };

  // ---------------------------------------------------------------
  // 通用 UI：扁平图标 / 自定义弹窗 / 自定义下拉
  // ---------------------------------------------------------------
  AI.icon = function (name) {
    var paths = {
      copy: '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/>',
      edit: '<path d="M4 20h4l10.5-10.5a2 2 0 0 0-2.8-2.8L5.2 17.2 4 20z"/><path d="M13.5 6.5l4 4"/>',
      retry: '<path d="M20 11a8 8 0 1 0-2.3 6.3"/><path d="M20 4v7h-7"/>',
      trash: '<path d="M4 7h16"/><path d="M9 7V4h6v3"/><path d="M6 7l1 13h10l1-13"/><path d="M10 11v5M14 11v5"/>',
      clear: '<path d="M4 7h16"/><path d="M10 11v6M14 11v6"/><path d="M6 7l1 13h10l1-13"/><path d="M9 7V4h6v3"/>',
      left: '<path d="M15 6l-6 6 6 6"/>',
      right: '<path d="M9 6l6 6-6 6"/>',
      pin: '<path d="M12 3l2.7 5.5 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.8 1-6.1L3.2 9.4l6.1-.9L12 3z"/>',
      download: '<path d="M12 4v11"/><path d="M7 10l5 5 5-5"/><path d="M5 20h14"/>',
      check: '<path d="M5 12.5l4.5 4.5L19 7"/>',
      chevronDown: '<path d="M7 10l5 5 5-5"/>',
      chevronRight: '<path d="M9 6l6 6-6 6"/>',
      dots: '<circle cx="12" cy="5" r="1.7" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="1.7" fill="currentColor" stroke="none"/><circle cx="12" cy="19" r="1.7" fill="currentColor" stroke="none"/>'
    };
    return '<svg class="icon-svg" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'
      + (paths[name] || '') + '</svg>';
  };

  /** 自定义弹窗，替代原生 alert / confirm / prompt */
  AI.dialog = function (opts) {
    return new Promise(function (resolve) {
      var overlay = document.createElement('div');
      overlay.className = 'modal-overlay';
      var box = document.createElement('div');
      box.className = 'modal-box';
      box.setAttribute('role', 'dialog');
      box.setAttribute('aria-modal', 'true');
      var title = document.createElement('h3');
      title.textContent = opts.title || '';
      box.appendChild(title);
      if (opts.message) {
        var msg = document.createElement('p');
        msg.className = 'modal-text';
        msg.textContent = opts.message;
        box.appendChild(msg);
      }
      var field = null;
      if (opts.input) {
        if (opts.multiline) {
          field = document.createElement('textarea');
          field.className = 'textarea';
          field.rows = 4;
        } else {
          field = document.createElement('input');
          field.className = 'input';
          field.type = opts.inputType || 'text';
        }
        if (opts.placeholder) { field.placeholder = opts.placeholder; }
        field.value = opts.value == null ? '' : String(opts.value);
        box.appendChild(field);
      }
      var actions = document.createElement('div');
      actions.className = 'modal-actions';
      if (opts.cancelText !== null) {
        var cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'btn';
        cancel.textContent = opts.cancelText || '取消';
        cancel.addEventListener('click', function () { close(null); });
        actions.appendChild(cancel);
      }
      var ok = document.createElement('button');
      ok.type = 'button';
      ok.className = 'btn ' + (opts.danger ? 'btn-danger-solid' : 'btn-primary');
      ok.textContent = opts.confirmText || '确定';
      ok.addEventListener('click', function () { close(opts.input ? field.value : true); });
      actions.appendChild(ok);
      box.appendChild(actions);
      overlay.appendChild(box);
      document.body.appendChild(overlay);

      function onKey(e) {
        if (e.key === 'Escape') {
          e.preventDefault();
          close(null);
        } else if (e.key === 'Enter') {
          if (opts.multiline && !(e.ctrlKey || e.metaKey)) { return; }
          e.preventDefault();
          close(opts.input ? field.value : true);
        }
      }
      function close(val) {
        document.removeEventListener('keydown', onKey);
        overlay.remove();
        resolve(val);
      }
      overlay.addEventListener('mousedown', function (e) {
        if (e.target === overlay) { close(null); }
      });
      document.addEventListener('keydown', onKey);
      setTimeout(function () {
        if (field) { field.focus(); if (field.select) { field.select(); } }
        else { ok.focus(); }
      }, 0);
    });
  };

  AI.confirm = function (title, message, opts) {
    opts = opts || {};
    return AI.dialog({
      title: title,
      message: message,
      confirmText: opts.confirmText || '确定',
      cancelText: opts.cancelText || '取消',
      danger: !!opts.danger
    }).then(function (result) { return result === true; });
  };

  AI.prompt = function (title, value, opts) {
    opts = opts || {};
    return AI.dialog({
      title: title,
      message: opts.message || '',
      value: value,
      input: true,
      multiline: !!opts.multiline,
      inputType: opts.inputType || 'text',
      placeholder: opts.placeholder || '',
      confirmText: opts.confirmText || '确定',
      cancelText: opts.cancelText || '取消'
    }).then(function (result) { return result === null ? null : String(result); });
  };

  AI.alert = function (title, message) {
    return AI.dialog({ title: title, message: message, confirmText: '知道了', cancelText: null })
      .then(function () { return true; });
  };

  AI.toast = function (message) {
    var box = document.createElement('div');
    box.className = 'toast';
    box.textContent = message;
    document.body.appendChild(box);
    setTimeout(function () {
      box.classList.add('out');
      setTimeout(function () { box.remove(); }, 180);
    }, 1500);
  };

  var openSelectWrap = null;

  /** 把所有原生 select 替换成统一样式的自定义下拉，原生 select 仅用于表单提交 */
  AI.enhanceSelects = function (root) {
    var scope = root || document;
    scope.querySelectorAll('select').forEach(function (sel) {
      if (sel.getAttribute('data-cselect') === '1') { return; }
      sel.setAttribute('data-cselect', '1');
      var wrap = document.createElement('div');
      wrap.className = 'cselect';
      sel.parentNode.insertBefore(wrap, sel);
      wrap.appendChild(sel);
      sel.classList.add('cselect-native');
      sel.setAttribute('tabindex', '-1');
      sel.setAttribute('aria-hidden', 'true');

      var trigger = document.createElement('button');
      trigger.type = 'button';
      trigger.className = 'cselect-trigger input';
      trigger.setAttribute('aria-haspopup', 'listbox');
      trigger.setAttribute('aria-expanded', 'false');
      var label = document.createElement('span');
      label.className = 'cselect-label';
      var arrow = document.createElement('span');
      arrow.className = 'cselect-arrow';
      arrow.innerHTML = AI.icon('chevronDown');
      trigger.appendChild(label);
      trigger.appendChild(arrow);

      var menu = document.createElement('div');
      menu.className = 'cselect-menu';
      menu.hidden = true;
      menu.setAttribute('role', 'listbox');
      wrap.appendChild(trigger);
      wrap.appendChild(menu);

      function sync() {
        var opt = sel.options[sel.selectedIndex];
        label.textContent = opt ? opt.textContent.trim() : '';
      }
      function closeMenu() {
        menu.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
        if (openSelectWrap === wrap) { openSelectWrap = null; }
      }
      function renderMenu() {
        menu.innerHTML = '';
        Array.prototype.forEach.call(sel.options, function (opt, idx) {
          var item = document.createElement('button');
          item.type = 'button';
          item.className = 'cselect-option' + (idx === sel.selectedIndex ? ' selected' : '');
          item.textContent = opt.textContent.trim();
          if (opt.disabled) { item.disabled = true; }
          item.addEventListener('click', function (e) {
            e.stopPropagation();
            sel.selectedIndex = idx;
            sel.dispatchEvent(new Event('change', { bubbles: true }));
            sync();
            closeMenu();
          });
          menu.appendChild(item);
        });
      }
      trigger.addEventListener('click', function (e) {
        e.stopPropagation();
        var wasOpen = !menu.hidden;
        if (openSelectWrap && openSelectWrap !== wrap) {
          var prevMenu = openSelectWrap.querySelector('.cselect-menu');
          var prevTrigger = openSelectWrap.querySelector('.cselect-trigger');
          if (prevMenu) { prevMenu.hidden = true; }
          if (prevTrigger) { prevTrigger.setAttribute('aria-expanded', 'false'); }
        }
        if (wasOpen) { closeMenu(); return; }
        renderMenu();
        menu.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
        openSelectWrap = wrap;
      });
      sel.addEventListener('change', sync);
      if (sel.form) {
        sel.form.addEventListener('reset', function () { setTimeout(sync, 0); });
      }
      sync();
    });
  };

  document.addEventListener('click', function () {
    if (openSelectWrap) {
      var menu = openSelectWrap.querySelector('.cselect-menu');
      var trigger = openSelectWrap.querySelector('.cselect-trigger');
      if (menu) { menu.hidden = true; }
      if (trigger) { trigger.setAttribute('aria-expanded', 'false'); }
      openSelectWrap = null;
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && openSelectWrap) {
      var menu = openSelectWrap.querySelector('.cselect-menu');
      var trigger = openSelectWrap.querySelector('.cselect-trigger');
      if (menu) { menu.hidden = true; }
      if (trigger) { trigger.setAttribute('aria-expanded', 'false'); }
      openSelectWrap = null;
    }
  });

  // ---------------------------------------------------------------
  // 登录页：密码 + Conditional UI 通行密钥
  // ---------------------------------------------------------------
  function initLogin() {
    var btn = document.getElementById('passkey-btn');
    if (!btn) { return; }
    var errorBox = document.getElementById('login-error');
    var busy = false;

    function showError(msg) {
      if (!errorBox) { AI.alert('登录失败', msg); return; }
      errorBox.textContent = msg;
      errorBox.style.display = 'block';
    }

    function decodeRequestOptions(publicKey) {
      publicKey.challenge = AI.b64urlToBytes(publicKey.challenge);
      if (publicKey.allowCredentials) {
        publicKey.allowCredentials = publicKey.allowCredentials.map(function (c) {
          return { type: c.type, id: AI.b64urlToBytes(c.id), transports: c.transports || [] };
        });
      }
      return publicKey;
    }

    function serializeCredential(cred) {
      var r = cred.response;
      return {
        id: cred.id,
        rawId: AI.bytesToB64url(cred.rawId),
        type: cred.type,
        response: {
          clientDataJSON: AI.bytesToB64url(r.clientDataJSON),
          authenticatorData: AI.bytesToB64url(r.authenticatorData),
          signature: AI.bytesToB64url(r.signature),
          userHandle: r.userHandle ? AI.bytesToB64url(r.userHandle) : null
        },
        clientExtensionResults: cred.getClientExtensionResults ? cred.getClientExtensionResults() : {}
      };
    }

    async function loginWithPasskey(mediation) {
      if (busy) { return; }
      busy = true;
      btn.disabled = true;
      try {
        var begin = await AI.api('/auth/passkey/begin', { method: 'POST', body: {} });
        var options = decodeRequestOptions(begin.publicKey);
        var cred = await navigator.credentials.get({ publicKey: options, mediation: mediation });
        if (!cred) { return; }
        var payload = serializeCredential(cred);
        var result = await AI.api('/auth/passkey/finish', { method: 'POST', body: payload });
        window.location.href = result.redirect || AI.url('/chat');
      } catch (e) {
        if (e && e.name === 'NotAllowedError') { return; }
        showError(e.message || '通行密钥登录失败，请改用密码');
      } finally {
        busy = false;
        btn.disabled = false;
      }
    }

    btn.addEventListener('click', function () { loginWithPasskey(undefined); });

    // Conditional UI：密码框自动出现通行密钥候选，不支持则静默降级
    if (window.PublicKeyCredential && PublicKeyCredential.isConditionalMediationAvailable) {
      PublicKeyCredential.isConditionalMediationAvailable().then(function (ok) {
        if (ok) { loginWithPasskey('conditional'); }
      }).catch(function () { /* 静默降级 */ });
    }
  }

  // ---------------------------------------------------------------
  // 聊天页
  // ---------------------------------------------------------------
  function initChat() {
    var app = document.getElementById('chat-app');
    if (!app) { return; }

    var defaultModelId = app.getAttribute('data-default-model-id');
    var savedEffort = localStorage.getItem('ai-reasoning-effort') || 'medium';
    if (['low', 'medium', 'high'].indexOf(savedEffort) < 0) { savedEffort = 'medium'; }
    var state = {
      sessionId: app.getAttribute('data-session-id') ? Number(app.getAttribute('data-session-id')) : 0,
      sessions: [],
      messages: [],
      children: {},
      modelId: defaultModelId ? Number(defaultModelId) : 0,
      deepThinking: localStorage.getItem('ai-deep-thinking') === '1',
      reasoningEffort: savedEffort,
      streaming: false,
      abort: null,
      branch: {},
      autoScroll: true,
      menuSessionId: 0,
      menuMessageId: 0,
      streamSeq: 0,
      pressTimer: null,
      pressMsgId: 0,
      pressStartX: 0,
      pressStartY: 0,
      longPressAt: 0,
      suppressUserClick: false,
      thinkingTimer: null
    };

    var els = {
      sessionList: document.getElementById('session-list'),
      search: document.getElementById('session-search'),
      messages: document.getElementById('messages'),
      input: document.getElementById('input'),
      send: document.getElementById('send'),
      stop: document.getElementById('stop'),
      title: document.getElementById('session-title'),
      notice: document.getElementById('notice'),
      drawerMask: document.getElementById('drawer-mask'),
      sessionMenu: document.getElementById('session-menu'),
      messageMenu: document.getElementById('message-menu'),
      modelTrigger: document.getElementById('model-menu-trigger'),
      modelTriggerLabel: document.getElementById('model-trigger-label'),
      modelMenu: document.getElementById('model-menu'),
      modelOptionList: document.getElementById('model-option-list'),
      deepSwitch: document.getElementById('deep-thinking-switch'),
      reasoningEffort: document.getElementById('reasoning-effort')
    };

    var effortLabels = { low: '低', medium: '中', high: '高' };

    function currentModelName() {
      if (!els.modelOptionList) { return '未配置模型'; }
      var selected = els.modelOptionList.querySelector('.menu-option.selected');
      if (selected) { return selected.getAttribute('data-model-name') || '模型'; }
      var any = els.modelOptionList.querySelector('.menu-option');
      return any ? (any.getAttribute('data-model-name') || '模型') : '未配置模型';
    }

    function syncModelUI() {
      if (els.modelOptionList) {
        els.modelOptionList.querySelectorAll('.menu-option').forEach(function (btn) {
          btn.classList.toggle('selected', Number(btn.getAttribute('data-model-id')) === state.modelId);
        });
        // 若之前没有默认选中项，则选中第一个可用模型
        if (!els.modelOptionList.querySelector('.menu-option.selected')) {
          var first = els.modelOptionList.querySelector('.menu-option');
          if (first) {
            state.modelId = Number(first.getAttribute('data-model-id'));
            first.classList.add('selected');
          }
        }
      }
      if (els.modelTriggerLabel) {
        var label = currentModelName();
        if (state.deepThinking) { label += ' · 深度思考'; }
        els.modelTriggerLabel.textContent = label;
      }
      if (els.deepSwitch) {
        els.deepSwitch.setAttribute('aria-checked', state.deepThinking ? 'true' : 'false');
        els.deepSwitch.classList.toggle('on', state.deepThinking);
      }
      if (els.reasoningEffort) {
        els.reasoningEffort.classList.toggle('disabled', !state.deepThinking);
        els.reasoningEffort.querySelectorAll('button[data-effort]').forEach(function (btn) {
          btn.classList.toggle('active', btn.getAttribute('data-effort') === state.reasoningEffort);
        });
      }
    }

    function closeModelMenu() {
      if (els.modelMenu) { els.modelMenu.hidden = true; }
      if (els.modelTrigger) { els.modelTrigger.setAttribute('aria-expanded', 'false'); }
    }

    function closeSessionMenu() {
      if (els.sessionMenu) { els.sessionMenu.hidden = true; }
      state.menuSessionId = 0;
    }

    function closeMessageMenu() {
      if (els.messageMenu) { els.messageMenu.hidden = true; }
      state.menuMessageId = 0;
    }

    function setNotice(text) {
      if (!els.notice) { return; }
      if (!text) { els.notice.innerHTML = ''; els.notice.style.display = 'none'; return; }
      els.notice.style.display = 'block';
      els.notice.innerHTML = '<div class="notice-line">' + AI.escape(text) + '</div>';
    }

    function loadBranch(sid) {
      try {
        state.branch = JSON.parse(localStorage.getItem('ai-branch-' + sid) || '{}');
      } catch (e) { state.branch = {}; }
    }

    function saveBranch(sid) {
      try { localStorage.setItem('ai-branch-' + sid, JSON.stringify(state.branch)); } catch (e) { /* ignore */ }
    }

    // ---- 会话列表 ----
    function renderSessions() {
      if (!els.sessionList) { return; }
      if (!state.sessions.length) {
        els.sessionList.innerHTML = '<div class="empty" style="padding:12px">还没有会话</div>';
        return;
      }
      els.sessionList.innerHTML = state.sessions.map(function (s) {
        var pinned = Number(s.pinned) === 1;
        return '<div class="session-item' + (Number(s.id) === state.sessionId ? ' active' : '') + '" data-id="' + s.id + '">'
          + (pinned ? '<span class="pin" title="已置顶">' + AI.icon('pin') + '</span>' : '')
          + '<span class="title">' + AI.escape(s.title) + '</span>'
          + '<button class="session-menu-btn" type="button" data-session-menu="' + s.id + '" title="会话选项" aria-label="会话选项">' + AI.icon('dots') + '</button>'
          + '</div>';
      }).join('');
    }

    async function refreshSessions(q) {
      var data = await AI.api('/sessions' + (q ? ('?q=' + encodeURIComponent(q)) : ''));
      state.sessions = data.sessions || [];
      renderSessions();
    }

    async function openSession(id) {
      if (state.streaming) { stopGeneration(); }
      state.sessionId = id;
      loadBranch(id);
      renderSessions();
      var data = await AI.api('/sessions/' + id + '/messages');
      state.messages = data.messages || [];
      state.children = data.children || {};
      if (els.title) { els.title.textContent = data.session.title; }
      if (data.compact_fused) { setNotice('本会话自动压缩已熔断，正在使用滑动窗口保底。'); }
      else { setNotice(''); }
      renderMessages();
      localStorage.setItem('ai-last-session', String(id));
    }

    function newSession() {
      state.sessionId = 0;
      state.messages = [];
      state.children = {};
      state.branch = {};
      if (els.title) { els.title.textContent = '新会话'; }
      setNotice('');
      renderMessages();
      if (els.input) { els.input.focus(); }
      try { localStorage.removeItem('ai-last-session'); } catch (e) { /* ignore */ }
    }

    // ---- 分支路径 ----
    function buildPath() {
      var byId = {};
      var roots = [];
      state.messages.forEach(function (m) {
        byId[m.id] = m;
        if (m.role === 'system') { return; }
        if (!m.parent_id || !byId[m.parent_id]) { roots.push(m); }
      });
      // 根节点可能有多个（系统消息 parent 为空但已被排除）
      roots.sort(function (a, b) { return a.id - b.id; });
      if (!roots.length) { return []; }
      var node = roots[roots.length - 1];
      var path = [node];
      var guard = 0;
      while (guard++ < 500) {
        var kids = state.messages.filter(function (m) { return m.role !== 'system' && m.parent_id === node.id; })
          .sort(function (a, b) { return a.id - b.id; });
        if (!kids.length) { break; }
        var chosen = state.branch[node.id];
        var idx = typeof chosen === 'number' && chosen >= 0 && chosen < kids.length ? chosen : kids.length - 1;
        node = kids[idx];
        path.push(node);
      }
      return path;
    }

    function siblingsOf(msg) {
      var siblings = state.messages.filter(function (m) {
        return m.role !== 'system' && m.parent_id === msg.parent_id;
      }).sort(function (a, b) { return a.id - b.id; });
      return siblings;
    }

    // ---- 消息渲染 ----
    function latestUserMessageId() {
      var path = buildPath();
      for (var i = path.length - 1; i >= 0; i--) {
        if (path[i].role === 'user') { return Number(path[i].id); }
      }
      return 0;
    }

    function messageHtml(msg) {
      var time = AI.fmtTime(msg.created_at);
      // AI 消息控件始终展示在消息下方；用户消息控件改为长按菜单
      var actions = '';
      if (msg.role === 'assistant') {
        actions = '<div class="msg-actions">'
          + '<button type="button" data-act="copy" data-id="' + msg.id + '" title="复制" aria-label="复制">' + AI.icon('copy') + '</button>'
          + '<button type="button" data-act="retry" data-id="' + msg.id + '" title="重试" aria-label="重试">' + AI.icon('retry') + '</button>'
          + '<button type="button" data-act="delete" data-id="' + msg.id + '" title="删除" aria-label="删除">' + AI.icon('trash') + '</button>'
          + '</div>';
      }

      var siblings = siblingsOf(msg);
      var branchNav = '';
      if (siblings.length > 1) {
        var idx = siblings.findIndex(function (s) { return s.id === msg.id; });
        branchNav = '<span class="branch-nav">'
          + '<button type="button" data-act="prev-branch" data-parent="' + (msg.parent_id || 0) + '" title="上一条分支" aria-label="上一条分支">' + AI.icon('left') + '</button>'
          + (idx + 1) + '/' + siblings.length
          + '<button type="button" data-act="next-branch" data-parent="' + (msg.parent_id || 0) + '" title="下一条分支" aria-label="下一条分支">' + AI.icon('right') + '</button>'
          + '</span>';
      }

      var body;
      if (msg.role === 'assistant') {
        body = '<div class="body">' + AI.renderMarkdown(msg.content) + '</div>';
      } else if (msg.role === 'system') {
        body = '<div class="body">' + AI.escape(msg.content) + '</div>';
      } else {
        body = '<div class="bubble">' + AI.escape(msg.content) + '</div>';
      }
      var flags = '';
      if (msg.interrupted == 1) { flags += '<span class="badge">已中断</span>'; }
      if (msg.compacted == 1) { flags += '<span class="badge">已压缩</span>'; }

      return '<div class="msg ' + msg.role + '" data-id="' + msg.id + '">'
        + body
        + '<div class="msg-foot">'
        + '<span class="msg-time">' + AI.escape(time) + '</span>'
        + flags + branchNav + actions
        + '</div></div>';
    }

    function renderMessages() {
      if (!els.messages) { return; }
      var path = buildPath();
      var systemRows = state.messages.filter(function (m) { return m.role === 'system'; });
      var html = systemRows.map(function (m) {
        var isSummary = String(m.content).indexOf('[上下文摘要]') === 0;
        var time = '<div class="msg-foot"><span class="msg-time">' + AI.escape(AI.fmtTime(m.created_at)) + '</span></div>';
        if (isSummary) {
          return '<div class="msg system" data-id="' + m.id + '"><details><summary style="cursor:pointer;font-size:12px;color:var(--fg-muted)">已压缩上下文摘要（点击展开）</summary><div class="body">' + AI.escape(m.content) + '</div></details>' + time + '</div>';
        }
        return '<div class="msg system" data-id="' + m.id + '"><div class="body">' + AI.escape(m.content) + '</div>' + time + '</div>';
      }).join('');
      html += path.map(messageHtml).join('');
      if (!html) {
        html = '<div class="empty" style="text-align:center;padding-top:12vh;color:var(--fg-muted)">开始一段新对话吧。</div>';
      }
      els.messages.innerHTML = '<div class="thread">' + html + '</div>';
      AI.highlight(els.messages);
      bindMessageActions();
      if (state.autoScroll) { scrollToBottom(); }
    }

    function bindMessageActions() {
      els.messages.querySelectorAll('[data-act]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var act = btn.getAttribute('data-act');
          var id = Number(btn.getAttribute('data-id') || 0);
          var parent = Number(btn.getAttribute('data-parent') || 0);
          if (act === 'copy') { copyMessage(id); }
          if (act === 'edit') { editMessage(id); }
          if (act === 'retry') { regenerate(id); }
          if (act === 'delete') { deleteMessage(id); }
          if (act === 'prev-branch' || act === 'next-branch') { switchBranch(parent, act === 'next-branch' ? 1 : -1); }
        });
      });
    }

    function switchBranch(parentId, delta) {
      var kids = state.messages.filter(function (m) { return m.role !== 'system' && (m.parent_id || 0) === parentId; })
        .sort(function (a, b) { return a.id - b.id; });
      if (!kids.length) { return; }
      var current = state.branch[parentId];
      var idx = typeof current === 'number' && current >= 0 && current < kids.length ? current : kids.length - 1;
      idx = (idx + delta + kids.length) % kids.length;
      state.branch[parentId] = idx;
      saveBranch(state.sessionId);
      renderMessages();
    }

    async function copyMessage(id) {
      var msg = state.messages.find(function (m) { return m.id === id; });
      if (!msg) { return; }
      try {
        await navigator.clipboard.writeText(msg.content);
        flashButton('已复制');
      } catch (e) {
        setNotice('复制失败，请手动选择文本');
      }
    }

    function flashButton(text) {
      AI.toast(text);
    }

    async function editMessage(id) {
      if (state.streaming) { return; }
      if (Number(id) !== latestUserMessageId()) {
        AI.toast('只能编辑最近一条消息');
        return;
      }
      var msg = state.messages.find(function (m) { return m.id === id; });
      if (!msg) { return; }
      var content = await AI.prompt('编辑消息', msg.content, {
        message: '仅支持编辑最近一条消息，保存后将重新发送',
        multiline: true,
        confirmText: '重新发送'
      });
      if (content === null || content.trim() === '') { return; }
      try {
        var res = await AI.api('/messages/' + id, { method: 'PATCH', body: { content: content.trim() } });
        await refreshMessages();
        await stream('/chat/regenerate', {
          message_id: res.message_id,
          model_id: state.modelId,
          deep_thinking: state.deepThinking ? 1 : 0,
          reasoning_effort: state.reasoningEffort
        });
      } catch (e) {
        setNotice(e.message);
      }
    }

    async function deleteMessage(id) {
      var ok = await AI.confirm('删除消息', '删除这条消息？', { danger: true, confirmText: '删除' });
      if (!ok) { return; }
      try {
        await AI.api('/messages/' + id, { method: 'DELETE' });
        await refreshMessages();
      } catch (e) {
        setNotice(e.message);
      }
    }

    async function refreshMessages() {
      if (!state.sessionId) { return; }
      var data = await AI.api('/sessions/' + state.sessionId + '/messages');
      state.messages = data.messages || [];
      state.children = data.children || {};
      if (els.title) { els.title.textContent = data.session.title; }
      renderMessages();
    }

    function scrollToBottom() {
      if (els.messages) { els.messages.scrollTop = els.messages.scrollHeight; }
    }

    // ---- 发送 & 流式 ----
    async function ensureSession() {
      if (state.sessionId) { return state.sessionId; }
      var data = await AI.api('/sessions', { method: 'POST', body: { title: '新会话' } });
      state.sessionId = Number(data.session.id);
      loadBranch(state.sessionId);
      await refreshSessions();
      if (els.title) { els.title.textContent = '新会话'; }
      return state.sessionId;
    }

    function setStreaming(on) {
      state.streaming = on;
      if (els.send) { els.send.disabled = on; }
      if (els.stop) { els.stop.hidden = !on; }
      if (els.send) { els.send.hidden = on; }
    }

    async function send() {
      if (state.streaming || !els.input) { return; }
      var text = els.input.value.trim();
      if (!text) { return; }
      els.input.value = '';
      autoResize();
      try {
        await ensureSession();
      } catch (e) {
        setNotice(e.message);
        return;
      }

      // 乐观渲染：只挂用户消息，AI 占位由 renderThinking 单独创建，避免出现两个空气泡
      var path = buildPath();
      var parentId = path.length ? path[path.length - 1].id : null;
      var tempUser = { id: -Date.now(), parent_id: parentId, role: 'user', content: text, created_at: new Date().toISOString() };
      state.messages.push(tempUser);
      renderMessages();
      renderThinking();

      await stream('/chat/complete', {
        session_id: state.sessionId,
        content: text,
        model_id: state.modelId || null,
        parent_id: parentId,
        deep_thinking: state.deepThinking ? 1 : 0,
        reasoning_effort: state.reasoningEffort
      });
    }

    function renderThinking() {
      var thread = els.messages.querySelector('.thread');
      if (!thread) { return; }
      var baseLabel = state.deepThinking ? '正在深度思考…' : '正在思考…';
      var node = document.createElement('div');
      node.className = 'msg assistant';
      node.id = 'thinking-placeholder';
      node.innerHTML = '<div class="body"><div class="thinking"><span class="dot"></span><span class="dot"></span><span class="dot"></span><span id="thinking-text">' + baseLabel + '</span></div></div>';
      thread.appendChild(node);
      scrollToBottom();
      var started = performance.now();
      state.thinkingTimer = setInterval(function () {
        var el = document.getElementById('thinking-text');
        if (el) { el.textContent = baseLabel + ' ' + ((performance.now() - started) / 1000).toFixed(1) + 's'; }
      }, 120);
      state.thinkingStart = started;
    }

    function stopThinking() {
      if (state.thinkingTimer) { clearInterval(state.thinkingTimer); state.thinkingTimer = null; }
      var node = document.getElementById('thinking-placeholder');
      // 占位节点在首个 delta 后会变成正文节点，只有仍处于「思考中」才移除
      if (node && node.querySelector('.thinking')) { node.remove(); }
      if (node) { node.id = ''; }
    }

    function applySessionTitle(title, sessionId) {
      if (!title) { return; }
      var tid = Number(sessionId || state.sessionId);
      if (!tid) { return; }
      var current = state.sessions.find(function (s) { return Number(s.id) === tid; });
      if (current) { current.title = title; renderSessions(); }
      if (tid === state.sessionId && els.title) { els.title.textContent = title; }
    }

    async function stream(url, payload) {
      var seq = ++state.streamSeq;
      function isCurrent() { return state.streamSeq === seq; }
      setStreaming(true);
      setNotice('');
      var controller = new AbortController();
      state.abort = controller;
      var aiNode = null;
      var buffer = '';
      var content = '';
      var doneHandled = false;

      try {
        var res = await fetch(AI.url(url), {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'text/event-stream',
            'X-CSRF-Token': AI.csrf()
          },
          body: JSON.stringify(payload),
          credentials: 'same-origin',
          signal: controller.signal
        });

        if (!res.ok) {
          var data = null;
          try { data = await res.json(); } catch (e) { /* ignore */ }
          throw new Error(data && data.error ? data.error.message : ('请求失败 HTTP ' + res.status));
        }

        var reader = res.body.getReader();
        var decoder = new TextDecoder('utf-8');
        var streamingNode = document.getElementById('thinking-placeholder');
        if (streamingNode) {
          // 占位转为真正的内容节点
          aiNode = streamingNode;
          aiNode.innerHTML = '<div class="body streaming-cursor"><div class="md"></div></div>';
        }
        var bodyEl = aiNode ? aiNode.querySelector('.md') : null;

        while (true) {
          var chunk = await reader.read();
          if (chunk.done) { break; }
          buffer += decoder.decode(chunk.value, { stream: true });
          var parts = buffer.split('\n\n');
          buffer = parts.pop();
          for (var i = 0; i < parts.length; i++) {
            var parsed = parseSse(parts[i]);
            if (!parsed) { continue; }
            var evt = parsed.event;
            var data = parsed.data;
            if (data === '[DONE]') { continue; }
            var obj;
            try { obj = JSON.parse(data); } catch (e) { continue; }

            if (evt === 'meta') {
              if (obj.session_id) { state.sessionId = Number(obj.session_id); }
              if (obj.notice) { setNotice(obj.notice); }
            } else if (evt === 'first_token') {
              if (state.thinkingTimer) { clearInterval(state.thinkingTimer); state.thinkingTimer = null; }
            } else if (evt === 'notice') {
              setNotice(obj.notice || '');
            } else if (evt === 'error') {
              setNotice((obj.error && obj.error.message) || '生成失败');
            } else if (evt === 'done') {
              doneHandled = true;
              stopThinking();
              if (obj.session_title) { applySessionTitle(obj.session_title, obj.session_id); }
              if (isCurrent()) {
                // 立刻解锁输入框与发送按钮，不等后续标题生成或记忆后处理
                setStreaming(false);
                state.abort = null;
                try {
                  await refreshMessages();
                  await refreshSessions();
                } catch (e) { /* ignore */ }
              }
              // 继续读取流，等待后端在 done 之后单独推送的 title 事件
            } else if (evt === 'title') {
              if (obj.session_title) { applySessionTitle(obj.session_title, obj.session_id); }
            } else if (obj.delta !== undefined) {
              content += obj.delta;
              if (bodyEl) {
                bodyEl.dataset.raw = content;
                scheduleDeltaRender(bodyEl, content);
              }
            }
          }
        }
      } catch (e) {
        if (isCurrent() && !doneHandled && e.name !== 'AbortError') {
          setNotice(e.message || '网络异常，请重试');
        }
      } finally {
        if (isCurrent()) {
          stopThinking();
          setStreaming(false);
          state.abort = null;
          if (!doneHandled) {
            try {
              await refreshMessages();
              await refreshSessions();
            } catch (e) { /* ignore */ }
          }
          if (els.input) { els.input.focus(); }
        }
      }
    }

    var rafPending = null;
    function scheduleDeltaRender(el, content) {
      if (rafPending) { return; }
      rafPending = requestAnimationFrame(function () {
        rafPending = null;
        el.innerHTML = AI.renderMarkdown(content);
        scrollToBottom();
      });
    }

    function parseSse(block) {
      var event = 'message';
      var dataLines = [];
      block.split('\n').forEach(function (line) {
        if (line.indexOf('event:') === 0) { event = line.slice(6).trim(); }
        else if (line.indexOf('data:') === 0) { dataLines.push(line.slice(5).trim()); }
      });
      if (!dataLines.length) { return null; }
      return { event: event, data: dataLines.join('\n') };
    }

    async function stopGeneration() {
      try {
        if (state.sessionId) {
          await AI.api('/chat/stop', { method: 'POST', body: { session_id: state.sessionId } });
        }
      } catch (e) { /* ignore */ }
      if (state.abort) { state.abort.abort(); }
      setStreaming(false);
    }

    async function regenerate(id) {
      if (state.streaming) { return; }
      renderMessages();
      renderThinking();
      await stream('/chat/regenerate', {
        message_id: id,
        model_id: state.modelId || null,
        deep_thinking: state.deepThinking ? 1 : 0,
        reasoning_effort: state.reasoningEffort
      });
    }

    // ---- 会话操作菜单 ----
    function sessionById(id) {
      return state.sessions.find(function (s) { return Number(s.id) === Number(id); });
    }

    function openSessionMenu(id, anchor) {
      if (!els.sessionMenu) { return; }
      var s = sessionById(id);
      if (!s) { return; }
      closeMessageMenu();
      state.menuSessionId = Number(id);
      var pinned = Number(s.pinned) === 1;
      els.sessionMenu.innerHTML =
        '<button type="button" class="ctx-item" data-menu-act="rename">' + AI.icon('edit') + '<span>重命名</span></button>'
        + '<button type="button" class="ctx-item" data-menu-act="pin">' + AI.icon('pin') + '<span>' + (pinned ? '取消置顶' : '置顶') + '</span></button>'
        + '<button type="button" class="ctx-item" data-menu-act="export" aria-expanded="false">' + AI.icon('download') + '<span>导出</span><span class="ctx-arrow">' + AI.icon('chevronRight') + '</span></button>'
        + '<div class="ctx-submenu" hidden>'
        + '<button type="button" class="ctx-item" data-menu-act="export-md"><span>Markdown (.md)</span></button>'
        + '<button type="button" class="ctx-item" data-menu-act="export-json"><span>JSON (.json)</span></button>'
        + '</div>'
        + '<div class="ctx-divider"></div>'
        + '<button type="button" class="ctx-item" data-menu-act="clear">' + AI.icon('clear') + '<span>清空消息</span></button>'
        + '<button type="button" class="ctx-item danger" data-menu-act="delete">' + AI.icon('trash') + '<span>删除会话</span></button>';
      els.sessionMenu.hidden = false;
      closeModelMenu();
      var rect = anchor.getBoundingClientRect();
      var menuWidth = els.sessionMenu.offsetWidth || 176;
      var menuHeight = els.sessionMenu.offsetHeight || 220;
      var left = Math.min(rect.right - menuWidth, window.innerWidth - menuWidth - 8);
      left = Math.max(8, left);
      var top = rect.bottom + 6;
      if (top + menuHeight > window.innerHeight - 8) {
        top = Math.max(8, rect.top - menuHeight - 6);
      }
      els.sessionMenu.style.left = left + 'px';
      els.sessionMenu.style.top = top + 'px';
    }

    function openMessageMenu(id, x, y) {
      if (!els.messageMenu) { return; }
      var msg = state.messages.find(function (m) { return Number(m.id) === Number(id); });
      if (!msg || msg.role !== 'user') { return; }
      state.menuMessageId = Number(id);
      els.messageMenu.innerHTML =
        '<button type="button" class="ctx-item" data-msg-act="copy">' + AI.icon('copy') + '<span>复制</span></button>'
        + '<button type="button" class="ctx-item" data-msg-act="edit">' + AI.icon('edit') + '<span>编辑</span></button>'
        + '<button type="button" class="ctx-item danger" data-msg-act="delete">' + AI.icon('trash') + '<span>删除</span></button>';
      els.messageMenu.hidden = false;
      closeSessionMenu();
      closeModelMenu();
      var menuWidth = els.messageMenu.offsetWidth || 160;
      var menuHeight = els.messageMenu.offsetHeight || 130;
      var left = Math.min(x, window.innerWidth - menuWidth - 8);
      left = Math.max(8, left);
      var top = y + 8;
      if (top + menuHeight > window.innerHeight - 8) {
        top = Math.max(8, y - menuHeight - 8);
      }
      els.messageMenu.style.left = left + 'px';
      els.messageMenu.style.top = top + 'px';
    }

    async function handleSessionMenuAction(id, act) {
      id = Number(id);
      if (!id) { return; }
      var s = sessionById(id);
      try {
        if (act === 'rename') {
          var current = s ? s.title : (els.title ? els.title.textContent : '');
          var title = await AI.prompt('重命名会话', current);
          if (title === null || title.trim() === '') { return; }
          await AI.api('/sessions/' + id, { method: 'PATCH', body: { title: title.trim() } });
          if (id === state.sessionId && els.title) { els.title.textContent = title.trim(); }
        } else if (act === 'pin') {
          var pinned = s && Number(s.pinned) === 1 ? 0 : 1;
          await AI.api('/sessions/' + id, { method: 'PATCH', body: { pinned: pinned } });
        } else if (act === 'clear') {
          var okClear = await AI.confirm('清空消息', '清空该会话的全部消息？此操作不可撤销。', { danger: true, confirmText: '清空' });
          if (!okClear) { return; }
          await AI.api('/sessions/' + id + '/clear', { method: 'POST', body: {} });
          if (id === state.sessionId) { await refreshMessages(); }
        } else if (act === 'delete') {
          var okDelete = await AI.confirm('删除会话', '删除该会话及其全部消息？', { danger: true, confirmText: '删除' });
          if (!okDelete) { return; }
          await AI.api('/sessions/' + id, { method: 'DELETE' });
          if (id === state.sessionId) { newSession(); }
        } else if (act === 'export-md') {
          window.location.href = AI.url('/export/' + id + '?format=md');
        } else if (act === 'export-json') {
          window.location.href = AI.url('/export/' + id + '?format=json');
        }
        await refreshSessions();
      } catch (e) {
        setNotice(e.message);
      }
    }

    function autoResize() {
      if (!els.input) { return; }
      els.input.style.height = 'auto';
      els.input.style.height = Math.min(200, els.input.scrollHeight) + 'px';
    }

    // ---- 事件绑定 ----
    if (els.send) { els.send.addEventListener('click', send); }
    if (els.stop) { els.stop.addEventListener('click', stopGeneration); }
    if (els.input) {
      els.input.addEventListener('input', autoResize);
      els.input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
          e.preventDefault();
          send();
        }
      });
      els.input.focus();
    }
    if (els.search) {
      var timer = null;
      els.search.addEventListener('input', function () {
        clearTimeout(timer);
        var q = els.search.value.trim();
        timer = setTimeout(function () { refreshSessions(q); }, 220);
      });
    }

    // ---- 模型 / 深度思考弹出菜单 ----
    syncModelUI();
    if (els.modelTrigger && els.modelMenu) {
      els.modelTrigger.addEventListener('click', function (e) {
        e.stopPropagation();
        closeSessionMenu();
        closeMessageMenu();
        var openNow = els.modelMenu.hidden;
        els.modelMenu.hidden = !openNow;
        els.modelTrigger.setAttribute('aria-expanded', openNow ? 'true' : 'false');
      });
      els.modelMenu.addEventListener('click', function (e) { e.stopPropagation(); });
      if (els.modelOptionList) {
        els.modelOptionList.addEventListener('click', function (e) {
          var btn = e.target.closest('.menu-option');
          if (!btn) { return; }
          state.modelId = Number(btn.getAttribute('data-model-id')) || 0;
          syncModelUI();
          closeModelMenu();
          AI.toast('已切换模型：' + currentModelName() + '（仅本次会话有效）');
        });
      }
      if (els.deepSwitch) {
        els.deepSwitch.addEventListener('click', function (e) {
          e.stopPropagation();
          state.deepThinking = !state.deepThinking;
          try { localStorage.setItem('ai-deep-thinking', state.deepThinking ? '1' : '0'); } catch (err) { /* ignore */ }
          syncModelUI();
        });
      }
      if (els.reasoningEffort) {
        els.reasoningEffort.addEventListener('click', function (e) {
          var btn = e.target.closest('button[data-effort]');
          if (!btn) { return; }
          state.reasoningEffort = btn.getAttribute('data-effort');
          try { localStorage.setItem('ai-reasoning-effort', state.reasoningEffort); } catch (err) { /* ignore */ }
          syncModelUI();
        });
      }
    }

    // ---- 会话列表点击 / 三个点菜单 ----
    if (els.sessionList) {
      els.sessionList.addEventListener('click', function (e) {
        var menuBtn = e.target.closest('[data-session-menu]');
        if (menuBtn) {
          e.stopPropagation();
          openSessionMenu(Number(menuBtn.getAttribute('data-session-menu')), menuBtn);
          return;
        }
        var item = e.target.closest('.session-item');
        if (item) {
          closeSessionMenu();
          closeMessageMenu();
          closeModelMenu();
          openSession(Number(item.getAttribute('data-id')));
          app.classList.remove('drawer-open');
        }
      });
    }
    if (els.sessionMenu) {
      els.sessionMenu.addEventListener('click', function (e) {
        e.stopPropagation();
        var btn = e.target.closest('[data-menu-act]');
        if (!btn) { return; }
        var act = btn.getAttribute('data-menu-act');
        if (act === 'export') {
          var sub = els.sessionMenu.querySelector('.ctx-submenu');
          var arrow = btn.querySelector('.ctx-arrow');
          if (sub) { sub.hidden = !sub.hidden; }
          var expanded = sub && !sub.hidden;
          btn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
          if (arrow) { arrow.classList.toggle('open', !!expanded); }
          return;
        }
        var sid = state.menuSessionId;
        closeSessionMenu();
        handleSessionMenuAction(sid, act);
      });
    }
    if (els.messageMenu) {
      els.messageMenu.addEventListener('click', function (e) {
        e.stopPropagation();
        var btn = e.target.closest('[data-msg-act]');
        if (!btn) { return; }
        var act = btn.getAttribute('data-msg-act');
        var mid = state.menuMessageId;
        closeMessageMenu();
        if (act === 'copy') { copyMessage(mid); }
        else if (act === 'delete') { deleteMessage(mid); }
        else if (act === 'edit') {
          if (Number(mid) === latestUserMessageId()) { editMessage(mid); }
          else { AI.toast('只能编辑最近一条消息'); }
        }
      });
    }
    document.addEventListener('click', function () {
      closeModelMenu();
      closeSessionMenu();
      closeMessageMenu();
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        closeModelMenu();
        closeSessionMenu();
        closeMessageMenu();
      }
    });
    window.addEventListener('resize', function () {
      closeModelMenu();
      closeSessionMenu();
      closeMessageMenu();
    });

    var newBtn = document.getElementById('new-session');
    if (newBtn) { newBtn.addEventListener('click', newSession); }
    var collapseBtn = document.getElementById('collapse-sidebar');
    if (collapseBtn) {
      collapseBtn.addEventListener('click', function () {
        app.classList.toggle('collapsed');
        try { localStorage.setItem('ai-sidebar-collapsed', app.classList.contains('collapsed') ? '1' : '0'); } catch (e) { /* ignore */ }
      });
    }
    if (localStorage.getItem('ai-sidebar-collapsed') === '1') { app.classList.add('collapsed'); }
    var menuBtn = document.getElementById('open-drawer');
    if (menuBtn) { menuBtn.addEventListener('click', function () { app.classList.add('drawer-open'); }); }
    if (els.drawerMask) { els.drawerMask.addEventListener('click', function () { app.classList.remove('drawer-open'); }); }

    if (els.messages) {
      els.messages.addEventListener('scroll', function () {
        var nearBottom = els.messages.scrollHeight - els.messages.scrollTop - els.messages.clientHeight < 80;
        state.autoScroll = nearBottom;
      });

      // 用户消息：单击进入编辑（仅最近一条），长按弹出复制/编辑/删除菜单
      els.messages.addEventListener('click', function (e) {
        if (state.suppressUserClick) {
          state.suppressUserClick = false;
          return;
        }
        if (Date.now() - (state.longPressAt || 0) < 700) { return; }
        if (e.target.closest('button, a')) { return; }
        var userEl = e.target.closest('.msg.user');
        if (!userEl) { return; }
        var mid = Number(userEl.getAttribute('data-id') || 0);
        if (mid <= 0 || state.streaming) { return; }
        if (mid === latestUserMessageId()) { editMessage(mid); }
        else { AI.toast('只能编辑最近一条消息'); }
      });

      els.messages.addEventListener('pointerdown', function (e) {
        if (e.pointerType === 'mouse' && e.button !== 0) { return; }
        state.suppressUserClick = false;
        if (e.target.closest('button, a')) { return; }
        var userEl = e.target.closest('.msg.user');
        if (!userEl) { return; }
        var mid = Number(userEl.getAttribute('data-id') || 0);
        if (mid <= 0) { return; }
        var px = e.clientX;
        var py = e.clientY;
        if (state.pressTimer) { clearTimeout(state.pressTimer); }
        state.pressStartX = px;
        state.pressStartY = py;
        state.pressMsgId = mid;
        state.pressTimer = setTimeout(function () {
          state.pressTimer = null;
          if (!document.body.contains(userEl)) { return; }
          state.longPressAt = Date.now();
          state.suppressUserClick = true;
          openMessageMenu(mid, px, py);
        }, 520);
      });

      els.messages.addEventListener('pointermove', function (e) {
        if (!state.pressTimer) { return; }
        if (Math.abs(e.clientX - state.pressStartX) > 10 || Math.abs(e.clientY - state.pressStartY) > 10) {
          clearTimeout(state.pressTimer);
          state.pressTimer = null;
        }
      });

      function cancelUserPress() {
        if (state.pressTimer) {
          clearTimeout(state.pressTimer);
          state.pressTimer = null;
        }
      }
      els.messages.addEventListener('pointerup', cancelUserPress);
      els.messages.addEventListener('pointercancel', cancelUserPress);

      els.messages.addEventListener('contextmenu', function (e) {
        if (e.target.closest('button, a')) { return; }
        var userEl = e.target.closest('.msg.user');
        if (!userEl) { return; }
        e.preventDefault();
        cancelUserPress();
        var mid = Number(userEl.getAttribute('data-id') || 0);
        if (mid <= 0) { return; }
        state.longPressAt = Date.now();
        state.suppressUserClick = true;
        openMessageMenu(mid, e.clientX, e.clientY);
      });
    }

    window.addEventListener('beforeunload', function (e) {
      if (state.streaming) {
        e.preventDefault();
        e.returnValue = '';
      }
    });

    // ---- 初始化 ----
    refreshSessions().catch(function () { /* ignore */ });
    var last = Number(localStorage.getItem('ai-last-session') || 0);
    if (state.sessionId) {
      openSession(state.sessionId).catch(function () { newSession(); });
    } else if (last) {
      openSession(last).catch(function () { newSession(); });
    } else {
      renderMessages();
    }
  }

  // ---------------------------------------------------------------
  // 启动
  // ---------------------------------------------------------------
  document.addEventListener('DOMContentLoaded', function () {
    AI.enhanceSelects();
    initLogin();
    initChat();
  });
})();
