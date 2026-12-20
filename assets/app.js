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
  // 登录页：密码 + Conditional UI 通行密钥
  // ---------------------------------------------------------------
  function initLogin() {
    var btn = document.getElementById('passkey-btn');
    if (!btn) { return; }
    var errorBox = document.getElementById('login-error');
    var busy = false;

    function showError(msg) {
      if (!errorBox) { window.alert(msg); return; }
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

    var state = {
      sessionId: app.getAttribute('data-session-id') ? Number(app.getAttribute('data-session-id')) : 0,
      sessions: [],
      messages: [],
      children: {},
      modelId: 0,
      streaming: false,
      abort: null,
      branch: {},
      autoScroll: true
    };

    var els = {
      sessionList: document.getElementById('session-list'),
      search: document.getElementById('session-search'),
      messages: document.getElementById('messages'),
      input: document.getElementById('input'),
      send: document.getElementById('send'),
      stop: document.getElementById('stop'),
      title: document.getElementById('session-title'),
      model: document.getElementById('model-select'),
      notice: document.getElementById('notice'),
      topActions: document.getElementById('top-actions'),
      drawerMask: document.getElementById('drawer-mask')
    };
    if (els.model && els.model.value) { state.modelId = Number(els.model.value); }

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
        return '<div class="session-item' + (Number(s.id) === state.sessionId ? ' active' : '') + '" data-id="' + s.id + '">'
          + (s.pinned == 1 ? '<span class="pin">★</span>' : '')
          + '<span class="title">' + AI.escape(s.title) + '</span>'
          + '</div>';
      }).join('');
      els.sessionList.querySelectorAll('.session-item').forEach(function (item) {
        item.addEventListener('click', function () {
          openSession(Number(item.getAttribute('data-id')));
          app.classList.remove('drawer-open');
        });
      });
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
      if (els.topActions) { els.topActions.style.visibility = 'visible'; }
      if (data.compact_fused) { setNotice('本会话自动压缩已熔断，正在使用滑动窗口保底。'); }
      else { setNotice(''); }
      var md = document.getElementById('export-md');
      var json = document.getElementById('export-json');
      if (md) { md.href = AI.url('/export/' + id + '?format=md'); }
      if (json) { json.href = AI.url('/export/' + id + '?format=json'); }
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
    function messageHtml(msg) {
      var time = AI.fmtTime(msg.created_at);
      var actions = '<div class="msg-actions">'
        + '<button data-act="copy" data-id="' + msg.id + '">复制</button>'
        + (msg.role === 'user' ? '<button data-act="edit" data-id="' + msg.id + '">编辑</button>' : '')
        + (msg.role === 'assistant' ? '<button data-act="retry" data-id="' + msg.id + '">重试</button>' : '')
        + '<button data-act="delete" data-id="' + msg.id + '">删除</button>'
        + '</div>';

      var siblings = siblingsOf(msg);
      var branchNav = '';
      if (siblings.length > 1) {
        var idx = siblings.findIndex(function (s) { return s.id === msg.id; });
        branchNav = '<span class="branch-nav">'
          + '<button data-act="prev-branch" data-parent="' + (msg.parent_id || 0) + '">‹</button>'
          + (idx + 1) + '/' + siblings.length
          + '<button data-act="next-branch" data-parent="' + (msg.parent_id || 0) + '">›</button>'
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
        + '<div class="meta">' + (msg.role === 'user' ? '主人' : (msg.role === 'assistant' ? '助手' : '系统')) + ' · ' + time + flags + branchNav + '</div>'
        + body + actions + '</div>';
    }

    function renderMessages() {
      if (!els.messages) { return; }
      var path = buildPath();
      var systemRows = state.messages.filter(function (m) { return m.role === 'system'; });
      var html = systemRows.map(function (m) {
        var isSummary = String(m.content).indexOf('[上下文摘要]') === 0;
        if (isSummary) {
          return '<div class="msg system" data-id="' + m.id + '"><details><summary style="cursor:pointer;font-size:12px;color:var(--fg-muted)">已压缩上下文摘要（点击展开）</summary><div class="body">' + AI.escape(m.content) + '</div></details></div>';
        }
        return '<div class="msg system" data-id="' + m.id + '"><div class="meta">系统 · ' + AI.fmtTime(m.created_at) + '</div><div class="body">' + AI.escape(m.content) + '</div></div>';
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
      var temp = document.createElement('div');
      temp.className = 'notice-line';
      temp.textContent = text;
      temp.style.position = 'fixed';
      temp.style.left = '50%';
      temp.style.bottom = '96px';
      temp.style.transform = 'translateX(-50%)';
      temp.style.zIndex = '80';
      document.body.appendChild(temp);
      setTimeout(function () { temp.remove(); }, 1200);
    }

    async function editMessage(id) {
      var msg = state.messages.find(function (m) { return m.id === id; });
      if (!msg) { return; }
      var content = window.prompt('编辑消息（会创建新分支，旧分支保留）', msg.content);
      if (content === null || content.trim() === '') { return; }
      try {
        var res = await AI.api('/messages/' + id, { method: 'PATCH', body: { content: content.trim() } });
        await refreshMessages();
        await stream('/chat/regenerate', { message_id: res.message_id, model_id: state.modelId });
      } catch (e) {
        setNotice(e.message);
      }
    }

    async function deleteMessage(id) {
      if (!window.confirm('删除这条消息？')) { return; }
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

      // 乐观渲染：挂到当前活动分支的叶子后面
      var path = buildPath();
      var parentId = path.length ? path[path.length - 1].id : null;
      var tempUser = { id: -Date.now(), parent_id: parentId, role: 'user', content: text, created_at: new Date().toISOString() };
      var tempAi = { id: -Date.now() - 1, parent_id: tempUser.id, role: 'assistant', content: '', created_at: new Date().toISOString() };
      state.messages.push(tempUser, tempAi);
      renderMessages();
      renderThinking();

      await stream('/chat/complete', { session_id: state.sessionId, content: text, model_id: state.modelId || null, parent_id: parentId });
    }

    function renderThinking() {
      var thread = els.messages.querySelector('.thread');
      if (!thread) { return; }
      var node = document.createElement('div');
      node.className = 'msg assistant';
      node.id = 'thinking-placeholder';
      node.innerHTML = '<div class="meta">助手</div><div class="thinking"><span class="dot"></span><span class="dot"></span><span class="dot"></span><span id="thinking-text">正在思考…</span></div>';
      thread.appendChild(node);
      scrollToBottom();
      var started = performance.now();
      state.thinkingTimer = setInterval(function () {
        var el = document.getElementById('thinking-text');
        if (el) { el.textContent = '正在思考… ' + ((performance.now() - started) / 1000).toFixed(1) + 's'; }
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

    async function stream(url, payload) {
      setStreaming(true);
      setNotice('');
      var controller = new AbortController();
      state.abort = controller;
      var aiNode = null;
      var buffer = '';
      var content = '';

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
          aiNode.innerHTML = '<div class="meta">助手 · 生成中</div><div class="body streaming-cursor"><div class="md"></div></div>';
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
              var metaEl = aiNode ? aiNode.querySelector('.meta') : null;
              if (metaEl) { metaEl.textContent = '助手 · 首字 ' + obj.first_token_ms + 'ms'; }
              if (state.thinkingTimer) { clearInterval(state.thinkingTimer); state.thinkingTimer = null; }
            } else if (evt === 'notice') {
              setNotice(obj.notice || '');
            } else if (evt === 'error') {
              setNotice((obj.error && obj.error.message) || '生成失败');
            } else if (evt === 'done') {
              stopThinking();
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
        if (e.name !== 'AbortError') { setNotice(e.message || '网络异常，请重试'); }
      } finally {
        stopThinking();
        setStreaming(false);
        state.abort = null;
        try {
          await refreshMessages();
          await refreshSessions();
        } catch (e) { /* ignore */ }
        if (els.input) { els.input.focus(); }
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
      await stream('/chat/regenerate', { message_id: id, model_id: state.modelId || null });
    }

    // ---- 会话操作 ----
    async function sessionAction(act) {
      if (!state.sessionId) { return; }
      try {
        if (act === 'rename') {
          var current = els.title ? els.title.textContent : '';
          var title = window.prompt('重命名会话', current);
          if (title === null || title.trim() === '') { return; }
          await AI.api('/sessions/' + state.sessionId, { method: 'PATCH', body: { title: title.trim() } });
          if (els.title) { els.title.textContent = title.trim(); }
        } else if (act === 'pin') {
          var session = state.sessions.find(function (s) { return Number(s.id) === state.sessionId; });
          var pinned = session && Number(session.pinned) === 1 ? 0 : 1;
          await AI.api('/sessions/' + state.sessionId, { method: 'PATCH', body: { pinned: pinned } });
        } else if (act === 'clear') {
          if (!window.confirm('清空该会话的全部消息？此操作不可撤销。')) { return; }
          await AI.api('/sessions/' + state.sessionId + '/clear', { method: 'POST', body: {} });
          await refreshMessages();
        } else if (act === 'delete') {
          if (!window.confirm('删除该会话？')) { return; }
          await AI.api('/sessions/' + state.sessionId, { method: 'DELETE' });
          newSession();
        }
        await refreshSessions();
        if (act === 'pin') { renderSessions(); }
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
    if (els.model) {
      els.model.addEventListener('change', function () {
        state.modelId = Number(els.model.value) || 0;
        setNotice('已临时切换模型，仅本次会话有效（刷新后回到默认模型）。');
        setTimeout(function () { setNotice(''); }, 2600);
      });
    }
    if (els.search) {
      var timer = null;
      els.search.addEventListener('input', function () {
        clearTimeout(timer);
        var q = els.search.value.trim();
        timer = setTimeout(function () { refreshSessions(q); }, 220);
      });
    }
    document.querySelectorAll('[data-session-act]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        sessionAction(btn.getAttribute('data-session-act'));
      });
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
    initLogin();
    initChat();
  });
})();
