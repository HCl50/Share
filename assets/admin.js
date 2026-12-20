/* =====================================================================
   后台脚本：外观 / 模型 / 记忆 / 通行密钥 / 数据总览
   ===================================================================== */
(function () {
  'use strict';
  var AI = window.AI;
  if (!AI) { return; }

  function page() {
    return document.body.getAttribute('data-page') || '';
  }

  function reloadSoon(msg) {
    if (!msg) { window.location.reload(); return; }
    AI.alert('提示', msg).then(function () { window.location.reload(); });
  }

  // ---------------------------------------------------------------
  // 外观设置
  // ---------------------------------------------------------------
  function initAppearance() {
    var root = document.getElementById('appearance-app');
    if (!root) { return; }
    var server = {
      preset: root.getAttribute('data-preset') || 'ink',
      mode: root.getAttribute('data-mode') || 'system',
      accent: root.getAttribute('data-accent') || '#16181d'
    };
    // 以 DB 为准同步一次本地缓存，兼顾跨设备一致
    AI.saveTheme(server, true);

    var current = server;
    var saveTimer = null;

    function persist() {
      clearTimeout(saveTimer);
      saveTimer = setTimeout(function () {
        AI.api('/admin/appearance', {
          method: 'POST',
          body: {
            theme_preset: current.preset,
            theme_mode: current.mode,
            accent_color: current.accent
          }
        }).catch(function (e) {
          console.error(e);
        });
      }, 180);
    }

    function selectPreset(preset) {
      current.preset = preset;
      AI.saveTheme(current, true);
      document.querySelectorAll('.theme-card').forEach(function (card) {
        card.classList.toggle('selected', card.getAttribute('data-preset') === preset);
      });
      persist();
    }

    function selectMode(mode) {
      current.mode = mode;
      AI.saveTheme(current, true);
      document.querySelectorAll('.mode-seg button[data-mode]').forEach(function (btn) {
        btn.classList.toggle('active', btn.getAttribute('data-mode') === mode);
      });
      persist();
    }

    document.querySelectorAll('.theme-card').forEach(function (card) {
      card.classList.toggle('selected', card.getAttribute('data-preset') === current.preset);
      card.addEventListener('click', function () { selectPreset(card.getAttribute('data-preset')); });
    });
    document.querySelectorAll('.mode-seg button[data-mode]').forEach(function (btn) {
      btn.classList.toggle('active', btn.getAttribute('data-mode') === current.mode);
      btn.addEventListener('click', function () { selectMode(btn.getAttribute('data-mode')); });
    });

    var hexInput = document.getElementById('accent-color-hex');
    var preview = document.getElementById('accent-preview');
    if (hexInput) {
      hexInput.value = current.accent;
      hexInput.addEventListener('input', function () {
        var value = hexInput.value.trim();
        if (!/^#[0-9a-fA-F]{6}$/.test(value)) { return; }
        current.accent = value.toLowerCase();
        if (preview) { preview.style.background = current.accent; }
        AI.saveTheme(current, true);
        persist();
      });
      hexInput.addEventListener('blur', function () {
        hexInput.value = current.accent;
      });
    }
    document.querySelectorAll('[data-quick-color]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        current.accent = btn.getAttribute('data-quick-color');
        if (hexInput) { hexInput.value = current.accent; }
        if (preview) { preview.style.background = current.accent; }
        AI.saveTheme(current, true);
        persist();
      });
    });
  }

  // ---------------------------------------------------------------
  // 模型管理
  // ---------------------------------------------------------------
  function initModels() {
    var form = document.getElementById('model-form');
    if (!form) { return; }
    var editId = 0;
    var title = document.getElementById('model-form-title');
    var cancelBtn = document.getElementById('model-cancel');

    function resetForm() {
      form.reset();
      editId = 0;
      form.model_id.readOnly = false;
      if (title) { title.textContent = '添加模型'; }
      if (cancelBtn) { cancelBtn.hidden = true; }
    }

    form.addEventListener('submit', async function (e) {
      e.preventDefault();
      var data = {
        model_id: form.model_id.value.trim(),
        display_name: form.display_name.value.trim(),
        context_window: parseInt(form.context_window.value, 10) || 32768,
        supports_reasoning: form.supports_reasoning.checked ? 1 : 0,
        price_in: form.price_in.value === '' ? null : parseFloat(form.price_in.value),
        price_out: form.price_out.value === '' ? null : parseFloat(form.price_out.value),
        enabled: form.enabled.checked ? 1 : 0,
        sort_order: parseInt(form.sort_order.value, 10) || 0
      };
      try {
        if (editId) {
          await AI.api('/admin/models/' + editId, { method: 'PATCH', body: data });
        } else {
          await AI.api('/admin/models', { method: 'POST', body: data });
        }
        reloadSoon(editId ? '已保存' : '已添加');
      } catch (err) {
        AI.alert('操作失败', err.message);
      }
    });

    document.querySelectorAll('[data-edit-model]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var id = btn.getAttribute('data-edit-model');
        var row = btn.closest('tr');
        editId = Number(id);
        form.model_id.value = row.getAttribute('data-model-id');
        form.model_id.readOnly = true;
        form.display_name.value = row.getAttribute('data-display-name');
        form.context_window.value = row.getAttribute('data-window');
        form.supports_reasoning.checked = row.getAttribute('data-reasoning') === '1';
        form.price_in.value = row.getAttribute('data-price-in');
        form.price_out.value = row.getAttribute('data-price-out');
        form.enabled.checked = row.getAttribute('data-enabled') === '1';
        form.sort_order.value = row.getAttribute('data-sort');
        if (title) { title.textContent = '编辑模型：' + row.getAttribute('data-model-id'); }
        if (cancelBtn) { cancelBtn.hidden = false; }
        form.scrollIntoView({ behavior: 'smooth', block: 'center' });
      });
    });
    if (cancelBtn) {
      cancelBtn.addEventListener('click', function () {
        resetForm();
        form.model_id.readOnly = false;
      });
    }

    document.querySelectorAll('[data-delete-model]').forEach(function (btn) {
      btn.addEventListener('click', async function () {
        var okDeleteModel = await AI.confirm('删除模型', '删除这个模型？引用它的默认 / 辅助 / 标题模型设置会被清空。', { danger: true, confirmText: '删除' });
        if (!okDeleteModel) { return; }
        try {
          await AI.api('/admin/models/' + btn.getAttribute('data-delete-model'), { method: 'DELETE' });
          reloadSoon();
        } catch (err) { AI.alert('操作失败', err.message); }
      });
    });

    var importBtn = document.getElementById('import-models');
    if (importBtn) {
      importBtn.addEventListener('click', async function () {
        importBtn.disabled = true;
        importBtn.textContent = '拉取中…';
        try {
          var res = await AI.api('/admin/models/import', { method: 'POST', body: {} });
          reloadSoon('导入完成：新增 ' + res.added + ' 个，跳过 ' + res.skipped + ' 个');
        } catch (err) {
          importBtn.disabled = false;
          importBtn.textContent = '从 /v1/models 导入';
          AI.alert('操作失败', err.message);
        }
      });
    }
  }

  // ---------------------------------------------------------------
  // 记忆管理
  // ---------------------------------------------------------------
  function initMemory() {
    var app = document.getElementById('memory-app');
    if (!app) { return; }
    var dialog = document.getElementById('memory-dialog');
    var form = document.getElementById('memory-form');
    var chainBox = document.getElementById('memory-chain');
    var saveBtn = document.getElementById('memory-save');
    var editId = 0;

    function setEditMode(on) {
      form.style.display = on ? '' : 'none';
      if (saveBtn) { saveBtn.hidden = !on; }
    }

    function openDialog(memory) {
      editId = memory ? memory.id : 0;
      document.getElementById('memory-dialog-title').textContent = memory ? '编辑记忆' : '新增记忆';
      form.content.value = memory ? memory.content : '';
      form.category.value = memory ? memory.category : 'fact';
      form.category.dispatchEvent(new Event('change', { bubbles: true }));
      form.importance.value = memory ? memory.importance : 5;
      form.keywords.value = memory ? memory.keywords : '';
      chainBox.innerHTML = '';
      setEditMode(true);
      dialog.showModal();
    }

    dialog.addEventListener('close', function () {
      setEditMode(true);
      chainBox.innerHTML = '';
    });

    var addBtn = document.getElementById('memory-add');
    if (addBtn) { addBtn.addEventListener('click', function () { openDialog(null); }); }
    var closeBtn = document.getElementById('memory-close');
    if (closeBtn) { closeBtn.addEventListener('click', function () { dialog.close(); }); }

    form.addEventListener('submit', async function (e) {
      e.preventDefault();
      var body = {
        content: form.content.value.trim(),
        category: form.category.value,
        importance: parseInt(form.importance.value, 10) || 3,
        keywords: form.keywords.value.trim()
      };
      if (!body.content) { return; }
      try {
        if (editId) {
          await AI.api('/admin/memories/' + editId, { method: 'PATCH', body: body });
        } else {
          await AI.api('/admin/memories', { method: 'POST', body: body });
        }
        dialog.close();
        reloadSoon();
      } catch (err) { AI.alert('操作失败', err.message); }
    });

    document.querySelectorAll('[data-memory-edit]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var row = btn.closest('tr');
        openDialog({
          id: Number(btn.getAttribute('data-memory-edit')),
          content: row.getAttribute('data-content'),
          category: row.getAttribute('data-category'),
          importance: Number(row.getAttribute('data-importance')),
          keywords: row.getAttribute('data-keywords')
        });
      });
    });

    document.querySelectorAll('[data-memory-pin]').forEach(function (btn) {
      btn.addEventListener('click', async function () {
        try {
          await AI.api('/admin/memories/' + btn.getAttribute('data-memory-pin'), { method: 'PATCH', body: { pin: true } });
          reloadSoon('已置顶为最高重要性');
        } catch (err) { AI.alert('操作失败', err.message); }
      });
    });

    document.querySelectorAll('[data-memory-archive]').forEach(function (btn) {
      btn.addEventListener('click', async function () {
        try {
          await AI.api('/admin/memories/' + btn.getAttribute('data-memory-archive'), { method: 'PATCH', body: { toggle_archive: true } });
          reloadSoon();
        } catch (err) { AI.alert('操作失败', err.message); }
      });
    });

    document.querySelectorAll('[data-memory-delete]').forEach(function (btn) {
      btn.addEventListener('click', async function () {
        var okDeleteMemory = await AI.confirm('删除记忆', '永久删除这条记忆？', { danger: true, confirmText: '删除' });
        if (!okDeleteMemory) { return; }
        try {
          await AI.api('/admin/memories/' + btn.getAttribute('data-memory-delete'), { method: 'DELETE' });
          reloadSoon();
        } catch (err) { AI.alert('操作失败', err.message); }
      });
    });

    document.querySelectorAll('[data-memory-chain]').forEach(function (btn) {
      btn.addEventListener('click', async function () {
        try {
          var res = await AI.api('/admin/memories/' + btn.getAttribute('data-memory-chain') + '/chain');
          var list = res.chain || [];
          chainBox.innerHTML = list.length
            ? list.map(function (m, i) {
              return '<div style="padding:6px 0;border-bottom:1px solid var(--border);font-size:13px">'
                + (i + 1) + '. ' + AI.escape(m.content)
                + (m.superseded_by ? ' <span class="badge">已被替代</span>' : '')
                + '<div class="hint">' + AI.escape(m.created_at) + ' · ' + AI.escape(m.category) + '</div></div>';
            }).join('')
            : '<div class="hint">没有替代链记录。</div>';
          document.getElementById('memory-dialog-title').textContent = '记忆替代链';
          setEditMode(false);
          if (!dialog.open) { dialog.showModal(); }
        } catch (err) { AI.alert('操作失败', err.message); }
      });
    });
  }

  // ---------------------------------------------------------------
  // 通行密钥
  // ---------------------------------------------------------------
  function initPasskeys() {
    var app = document.getElementById('passkeys-app');
    if (!app) { return; }
    var registerBtn = document.getElementById('passkey-register');

    function decodeCreationOptions(publicKey) {
      publicKey.challenge = AI.b64urlToBytes(publicKey.challenge);
      publicKey.user.id = AI.b64urlToBytes(publicKey.user.id);
      if (publicKey.excludeCredentials) {
        publicKey.excludeCredentials = publicKey.excludeCredentials.map(function (c) {
          return { type: c.type, id: AI.b64urlToBytes(c.id), transports: c.transports || [] };
        });
      }
      return publicKey;
    }

    if (registerBtn) {
      registerBtn.addEventListener('click', async function () {
        var name = await AI.prompt('绑定通行密钥', '通行密钥', {
          message: '给这枚通行密钥起个名字（例如 iPhone / MacBook Touch ID）',
          placeholder: '通行密钥名称'
        });
        if (name === null) { return; }
        if (!window.PublicKeyCredential) {
          AI.alert('提示', '当前浏览器不支持通行密钥');
          return;
        }
        registerBtn.disabled = true;
        try {
          var begin = await AI.api('/admin/passkeys/register/begin', { method: 'POST', body: {} });
          var options = decodeCreationOptions(begin.publicKey);
          var cred = await navigator.credentials.create({ publicKey: options });
          if (!cred) { return; }
          var response = cred.response;
          var payload = {
            name: name || '通行密钥',
            credential: {
              id: cred.id,
              rawId: AI.bytesToB64url(cred.rawId),
              type: cred.type,
              response: {
                clientDataJSON: AI.bytesToB64url(response.clientDataJSON),
                attestationObject: AI.bytesToB64url(response.attestationObject),
                transports: response.getTransports ? response.getTransports() : []
              },
              clientExtensionResults: cred.getClientExtensionResults ? cred.getClientExtensionResults() : {}
            }
          };
          await AI.api('/admin/passkeys/register/finish', { method: 'POST', body: payload });
          reloadSoon('通行密钥已绑定');
        } catch (err) {
          registerBtn.disabled = false;
          if (err && err.name !== 'NotAllowedError') { AI.alert('操作失败', err.message || '绑定失败'); }
        }
      });
    }

    document.querySelectorAll('[data-passkey-rename]').forEach(function (btn) {
      btn.addEventListener('click', async function () {
        var current = btn.closest('tr').getAttribute('data-name');
        var name = await AI.prompt('重命名通行密钥', current);
        if (name === null || !name.trim()) { return; }
        try {
          await AI.api('/admin/passkeys/' + btn.getAttribute('data-passkey-rename'), { method: 'PATCH', body: { name: name.trim() } });
          reloadSoon();
        } catch (err) { AI.alert('操作失败', err.message); }
      });
    });

    document.querySelectorAll('[data-passkey-delete]').forEach(function (btn) {
      btn.addEventListener('click', async function () {
        var okDeletePasskey = await AI.confirm('删除通行密钥', '删除这枚通行密钥？', { danger: true, confirmText: '删除' });
        if (!okDeletePasskey) { return; }
        try {
          await AI.api('/admin/passkeys/' + btn.getAttribute('data-passkey-delete'), { method: 'DELETE' });
          reloadSoon();
        } catch (err) { AI.alert('操作失败', err.message); }
      });
    });

    document.querySelectorAll('[data-passkey-clear]').forEach(function (btn) {
      btn.addEventListener('click', async function () {
        var password = await AI.prompt('密码复核', '', {
          message: '这枚密钥被标记为可疑，请输入密码复核',
          inputType: 'password',
          placeholder: '密码'
        });
        if (!password) { return; }
        try {
          await AI.api('/admin/passkeys/' + btn.getAttribute('data-passkey-clear'), {
            method: 'PATCH', body: { clear_suspicious: true, password: password }
          });
          reloadSoon('已复核并清除可疑标记');
        } catch (err) { AI.alert('操作失败', err.message); }
      });
    });
  }

  // ---------------------------------------------------------------
  // 数据总览（手写 SVG，不引入图表库）
  // ---------------------------------------------------------------
  function initStats() {
    var app = document.getElementById('stats-app');
    if (!app) { return; }
    var range = 30;
    var cache = null;
    var tip = document.getElementById('chart-tip');

    function svgEl(name, attrs) {
      var el = document.createElementNS('http://www.w3.org/2000/svg', name);
      Object.keys(attrs || {}).forEach(function (k) { el.setAttribute(k, attrs[k]); });
      return el;
    }

    function renderCards(cards) {
      var box = document.getElementById('metrics');
      var costVal = Number(cards.cost || 0);
      var costText = cards.cost_available
        ? ('$' + (costVal >= 0.01 ? costVal.toFixed(4) : costVal.toFixed(6)))
        : '—';
      var items = [
        ['累计 Token', AI.fmtNumber(cards.total_tokens)],
        ['今日 Token', AI.fmtNumber(cards.today_tokens)],
        ['累计会话数', String(cards.sessions)],
        ['累计消息数', String(cards.messages)],
        ['记忆条目数', String(cards.memories)],
        ['估算总花费', costText]
      ];
      box.innerHTML = items.map(function (it) {
        return '<div class="metric"><div class="label">' + it[0] + '</div><div class="value">' + it[1] + '</div></div>';
      }).join('');
      var note = document.getElementById('cost-note');
      if (note) {
        note.textContent = cards.unpriced_requests > 0
          ? '有 ' + cards.unpriced_requests + ' 次请求的模型未配置单价，未计入总花费'
          : '花费按模型单价分别累加';
      }
    }

    function renderLine(daily) {
      var box = document.getElementById('chart-daily');
      box.innerHTML = '';
      var W = 900, H = 260, P = { l: 46, r: 16, t: 16, b: 28 };
      var max = 1;
      daily.forEach(function (d) { max = Math.max(max, d.prompt_tokens + d.completion_tokens); });
      var svg = svgEl('svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': '每日 Token 折线图' });
      var innerW = W - P.l - P.r, innerH = H - P.t - P.b;
      var n = Math.max(1, daily.length - 1);
      var x = function (i) { return P.l + (daily.length === 1 ? innerW / 2 : innerW * i / n); };
      var y = function (v) { return P.t + innerH * (1 - v / max); };

      // 网格与 Y 轴
      for (var t = 0; t <= 4; t++) {
        var val = max * t / 4;
        var yy = y(val);
        svg.appendChild(svgEl('line', { x1: P.l, y1: yy, x2: W - P.r, y2: yy, stroke: 'var(--border)', 'stroke-width': 1 }));
        var label = svgEl('text', { x: P.l - 8, y: yy + 4, 'text-anchor': 'end', fill: 'var(--fg-muted)', 'font-size': 10 });
        label.textContent = AI.fmtNumber(val);
        svg.appendChild(label);
      }

      // 双层堆叠：prompt 在下，completion 在上（面积 + 折线）
      var promptPath = '', compPath = '', baseline = y(0);
      daily.forEach(function (d, i) {
        promptPath += (i === 0 ? 'M' : 'L') + x(i) + ' ' + y(d.prompt_tokens) + ' ';
      });
      daily.slice().reverse().forEach(function (d, j) {
        var i = daily.length - 1 - j;
        promptPath += 'L' + x(i) + ' ' + baseline + ' ';
      });
      promptPath += 'Z';
      svg.appendChild(svgEl('path', { d: promptPath, fill: 'var(--accent-soft)', stroke: 'var(--accent)', 'stroke-width': 1.5 }));

      // 输出层的堆叠面积：上边界是 prompt+completion，下边界回到 prompt
      var compArea = '';
      daily.forEach(function (d, i) {
        compArea += (i === 0 ? 'M' : 'L') + x(i) + ' ' + y(d.prompt_tokens + d.completion_tokens) + ' ';
      });
      daily.slice().reverse().forEach(function (d, j) {
        var i = daily.length - 1 - j;
        compArea += 'L' + x(i) + ' ' + y(d.prompt_tokens) + ' ';
      });
      compArea += 'Z';
      svg.appendChild(svgEl('path', { d: compArea, fill: 'var(--surface-2)', stroke: 'var(--border)', 'stroke-width': 1 }));

      daily.forEach(function (d, i) {
        compPath += (i === 0 ? 'M' : 'L') + x(i) + ' ' + y(d.prompt_tokens + d.completion_tokens) + ' ';
      });
      svg.appendChild(svgEl('path', { d: compPath, fill: 'none', stroke: 'var(--fg)', 'stroke-width': 1.2, 'stroke-dasharray': '3 3' }));

      // X 轴日期
      var step = Math.ceil(daily.length / 6);
      daily.forEach(function (d, i) {
        if (i % step !== 0 && i !== daily.length - 1) { return; }
        var label = svgEl('text', { x: x(i), y: H - 8, 'text-anchor': 'middle', fill: 'var(--fg-muted)', 'font-size': 10 });
        label.textContent = d.date.slice(5);
        svg.appendChild(label);
      });

      // hover 指示线 + 提示
      var guide = svgEl('line', { x1: 0, y1: P.t, x2: 0, y2: H - P.b, stroke: 'var(--fg-muted)', 'stroke-width': 1, 'stroke-dasharray': '2 3', opacity: 0 });
      svg.appendChild(guide);
      var hit = svgEl('rect', { x: P.l, y: P.t, width: innerW, height: innerH, fill: 'transparent' });
      svg.appendChild(hit);

      hit.addEventListener('mousemove', function (e) {
        var rect = svg.getBoundingClientRect();
        var px = (e.clientX - rect.left) / rect.width * W;
        var idx = Math.round((px - P.l) / (innerW / n));
        idx = Math.max(0, Math.min(daily.length - 1, idx));
        var d = daily[idx];
        guide.setAttribute('x1', x(idx));
        guide.setAttribute('x2', x(idx));
        guide.setAttribute('opacity', 0.7);
        if (tip) {
          tip.style.display = 'block';
          tip.style.left = (e.clientX + 12) + 'px';
          tip.style.top = (e.clientY - 10) + 'px';
          tip.innerHTML = d.date + '<br>输入 ' + AI.fmtNumber(d.prompt_tokens) + ' · 输出 ' + AI.fmtNumber(d.completion_tokens);
        }
      });
      hit.addEventListener('mouseleave', function () {
        guide.setAttribute('opacity', 0);
        if (tip) { tip.style.display = 'none'; }
      });

      box.appendChild(svg);
    }

    function renderRequests(daily) {
      var box = document.getElementById('chart-requests');
      if (!box) { return; }
      var W = 900, H = 190, P = { l: 40, r: 12, t: 12, b: 26 };
      var max = 1;
      daily.forEach(function (d) { max = Math.max(max, d.requests || 0); });
      var svg = svgEl('svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': '每日请求次数' });
      var innerW = W - P.l - P.r, innerH = H - P.t - P.b;
      for (var t = 0; t <= 3; t++) {
        var val = max * t / 3;
        var yy = P.t + innerH * (1 - t / 3);
        svg.appendChild(svgEl('line', { x1: P.l, y1: yy, x2: W - P.r, y2: yy, stroke: 'var(--border)', 'stroke-width': 1 }));
        var label = svgEl('text', { x: P.l - 8, y: yy + 4, 'text-anchor': 'end', fill: 'var(--fg-muted)', 'font-size': 10 });
        label.textContent = String(Math.round(val));
        svg.appendChild(label);
      }
      var slot = innerW / Math.max(1, daily.length);
      var barW = Math.max(2, Math.min(28, slot * 0.55));
      daily.forEach(function (d, i) {
        var h = innerH * (d.requests || 0) / max;
        var x = P.l + slot * i + (slot - barW) / 2;
        var rect = svgEl('rect', { x: x, y: P.t + innerH - h, width: barW, height: Math.max(1, h), rx: 3, fill: 'var(--accent)' });
        var title = svgEl('title', {});
        title.textContent = d.date + '：' + (d.requests || 0) + ' 次';
        rect.appendChild(title);
        svg.appendChild(rect);
      });
      var step = Math.ceil(daily.length / 7);
      daily.forEach(function (d, i) {
        if (i % step !== 0 && i !== daily.length - 1) { return; }
        var lbl = svgEl('text', { x: P.l + slot * i + slot / 2, y: H - 8, 'text-anchor': 'middle', fill: 'var(--fg-muted)', 'font-size': 10 });
        lbl.textContent = d.date.slice(5);
        svg.appendChild(lbl);
      });
      box.innerHTML = '';
      box.appendChild(svg);
    }

    function renderBars(byModel) {      var box = document.getElementById('chart-models');
      if (!byModel.length) {
        box.innerHTML = '<div class="empty">这个时间范围内还没有调用记录。</div>';
        return;
      }
      var W = 900, rowH = 34, H = byModel.length * rowH + 10;
      var svg = svgEl('svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': '模型 Token 占比' });
      var labelW = 170, barMax = W - labelW - 110;
      var max = Math.max.apply(null, byModel.map(function (m) { return m.tokens; })) || 1;
      byModel.forEach(function (m, i) {
        var yy = i * rowH + 8;
        var name = svgEl('text', { x: 0, y: yy + 15, fill: 'var(--fg)', 'font-size': 12 });
        name.textContent = m.name.length > 24 ? m.name.slice(0, 23) + '…' : m.name;
        svg.appendChild(name);
        var bw = Math.max(2, barMax * m.tokens / max);
        svg.appendChild(svgEl('rect', { x: labelW, y: yy + 4, width: barMax, height: 14, rx: 4, fill: 'var(--surface-2)' }));
        svg.appendChild(svgEl('rect', { x: labelW, y: yy + 4, width: bw, height: 14, rx: 4, fill: 'var(--accent)' }));
        var val = svgEl('text', { x: labelW + barMax + 10, y: yy + 16, fill: 'var(--fg-muted)', 'font-size': 11 });
        val.textContent = AI.fmtNumber(m.tokens) + ' · ' + Math.round(m.ratio * 100) + '%';
        svg.appendChild(val);
      });
      box.innerHTML = '';
      box.appendChild(svg);
    }

    function renderHealth(h) {
      var box = document.getElementById('health');
      var items = [
        ['压缩触发次数', String(h.compact_count)],
        ['记忆命中率', (h.memory_hit_rate * 100).toFixed(1) + '%'],
        ['平均首字延迟', h.avg_first_token_ms > 0 ? h.avg_first_token_ms + ' ms' : '—'],
        ['请求失败率', (h.failure_rate * 100).toFixed(1) + '%']
      ];
      box.innerHTML = items.map(function (it) {
        return '<div class="item"><div class="label">' + it[0] + '</div><div class="value">' + it[1] + '</div></div>';
      }).join('');
    }

    function renderRecent(rows) {
      var body = document.getElementById('recent-body');
      if (!rows.length) {
        body.innerHTML = '<tr><td colspan="8" class="empty">还没有请求记录。</td></tr>';
        return;
      }
      body.innerHTML = rows.map(function (r) {
        var bad = r.status !== 'success';
        return '<tr class="' + (bad ? 'row-danger' : '') + (r.session_id ? ' clickable' : '') + '"'
          + (r.session_id ? ' data-session="' + r.session_id + '"' : '') + '>'
          + '<td>' + AI.fmtTime(r.created_at) + '</td>'
          + '<td>' + AI.escape(r.model_name || '—') + '</td>'
          + '<td class="num">' + AI.fmtNumber(r.prompt_tokens) + '</td>'
          + '<td class="num">' + AI.fmtNumber(r.completion_tokens) + '</td>'
          + '<td class="num">' + (r.first_token_ms > 0 ? r.first_token_ms + ' ms' : '—') + '</td>'
          + '<td>' + (r.compacted == 1 ? '是' : '否') + '</td>'
          + '<td class="num">' + r.memory_hits + '</td>'
          + '<td>' + AI.escape(r.status) + (r.error_code ? ' · ' + AI.escape(r.error_code) : '') + '</td>'
          + '</tr>';
      }).join('');
      body.querySelectorAll('tr[data-session]').forEach(function (tr) {
        tr.addEventListener('click', function () {
          window.location.href = AI.url('/chat?session=' + tr.getAttribute('data-session'));
        });
      });
    }

    async function load() {
      try {
        var data = await AI.api('/admin/stats/data?range=' + range);
        cache = data;
        renderCards(data.cards);
        renderLine(data.daily);
        renderBars(data.by_model);
        renderRequests(data.daily);
        renderHealth(data.health);
        renderRecent(data.recent);
      } catch (e) {
        var box = document.getElementById('metrics');
        box.innerHTML = '<div class="empty">加载失败：' + AI.escape(e.message) + '</div>';
      }
    }

    document.querySelectorAll('[data-range]').forEach(function (btn) {
      btn.classList.toggle('active', Number(btn.getAttribute('data-range')) === range);
      btn.addEventListener('click', function () {
        range = Number(btn.getAttribute('data-range'));
        document.querySelectorAll('[data-range]').forEach(function (b) {
          b.classList.toggle('active', Number(b.getAttribute('data-range')) === range);
        });
        load();
      });
    });

    load();
  }

  // ---------------------------------------------------------------
  // 设置：在线更新（触发 bin/update.sh）
  // ---------------------------------------------------------------
  function initSettings() {
    var btn = document.getElementById('check-update');
    if (!btn) { return; }
    var resultBox = document.getElementById('update-result');
    var logBox = document.getElementById('update-log');
    var commitEl = document.getElementById('current-commit');

    btn.addEventListener('click', async function () {
      btn.disabled = true;
      var label = btn.textContent;
      btn.textContent = '正在检查更新…';
      resultBox.style.display = 'block';
      resultBox.className = 'flash';
      resultBox.textContent = '正在从 GitHub 拉取更新，请稍候（可能需要几十秒）…';
      logBox.style.display = 'none';
      logBox.textContent = '';
      try {
        var res = await AI.api('/admin/settings/update', { method: 'POST', body: {} });
        resultBox.className = 'flash ' + (res.ok ? 'success' : 'error');
        resultBox.textContent = res.message || (res.ok ? '更新完成' : '更新失败');
        if (res.new_commit && commitEl) { commitEl.textContent = res.new_commit; }
        if (res.log) {
          logBox.textContent = res.log;
          logBox.style.display = 'block';
        }
        if (res.ok && res.updated) {
          var refresh = document.createElement('a');
          refresh.href = AI.url('/admin/settings');
          refresh.className = 'btn btn-sm';
          refresh.style.marginLeft = '10px';
          refresh.textContent = '刷新页面';
          resultBox.appendChild(refresh);
        }
      } catch (err) {
        resultBox.className = 'flash error';
        resultBox.textContent = err.message || '更新失败';
      } finally {
        btn.disabled = false;
        btn.textContent = label;
      }
    });
  }

  // ---------------------------------------------------------------
  document.addEventListener('DOMContentLoaded', function () {
    var p = page();
    if (p === 'settings') { initSettings(); }
    if (p === 'appearance') { initAppearance(); }
    if (p === 'models') { initModels(); }
    if (p === 'memory') { initMemory(); }
    if (p === 'passkeys') { initPasskeys(); }
    if (p === 'stats') { initStats(); }
  });
})();
