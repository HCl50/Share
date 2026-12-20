<?php
/** @var array $models */
/** @var array|null $defaultModel */
/** @var array $sessions */
$openId = isset($_GET['session']) ? (int) $_GET['session'] : 0;
$defaultId = $defaultModel ? (int) $defaultModel['id'] : 0;
$defaultName = $defaultModel ? (string) $defaultModel['display_name'] : '未配置模型';
?>
<?php \App\Core\View::partial('partials/head', ['title' => site_name(), 'theme' => $theme, 'csrf' => $csrf, 'page' => 'chat']); ?>
<div class="app" id="chat-app" data-session-id="<?= $openId ?>" data-default-model-id="<?= $defaultId ?>">
  <aside class="sidebar" id="sidebar">
    <div class="sidebar-head">
      <div class="sidebar-brand">
        <strong class="hide-collapsed"><?= e(site_name()) ?></strong>
        <button class="icon-btn" id="collapse-sidebar" title="折叠侧栏" aria-label="折叠侧栏">
          <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/></svg>
        </button>
      </div>
      <button class="btn btn-sm hide-collapsed new-session-btn" id="new-session" type="button">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
        <span>新建会话</span>
      </button>
      <div class="session-search hide-collapsed">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        <input class="input" id="session-search" type="text" placeholder="搜索会话与消息…" aria-label="搜索会话">
      </div>
    </div>
    <div class="session-list" id="session-list">
      <?php if (!$sessions): ?>
        <div class="empty" style="padding:12px">还没有会话</div>
      <?php endif; ?>
      <?php foreach ($sessions as $s): ?>
        <div class="session-item<?= $openId === (int) $s['id'] ? ' active' : '' ?>" data-id="<?= (int) $s['id'] ?>">
          <?php if ((int) $s['pinned'] === 1): ?>
            <span class="pin" title="已置顶"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l2.7 5.5 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.8 1-6.1L3.2 9.4l6.1-.9L12 3z"/></svg></span>
          <?php endif; ?>
          <span class="title"><?= e($s['title']) ?></span>
          <button class="session-menu-btn" type="button" data-session-menu="<?= (int) $s['id'] ?>" title="会话选项" aria-label="会话选项">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="5" r="1.7"/><circle cx="12" cy="12" r="1.7"/><circle cx="12" cy="19" r="1.7"/></svg>
          </button>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="sidebar-foot">
      <a href="<?= e(url('/admin/settings')) ?>" title="设置">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h10M18 7h2M4 12h4M12 12h8M4 17h12M20 17h0"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="17" r="2"/></svg>
        <span class="hide-collapsed">设置</span>
      </a>
      <a href="<?= e(url('/admin/models')) ?>" title="模型">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l8 6-8 12L4 9l8-6z"/><path d="M4 9h16"/></svg>
        <span class="hide-collapsed">模型</span>
      </a>
      <a href="<?= e(url('/admin/memories')) ?>" title="记忆">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l1.8 4.6L18.5 9l-4.7 1.4L12 15l-1.8-4.6L5.5 9l4.7-1.4L12 3z"/><path d="M18 15l.9 2.1L21 18l-2.1.9L18 21l-.9-2.1L15 18l2.1-.9L18 15z"/></svg>
        <span class="hide-collapsed">记忆</span>
      </a>
      <a href="<?= e(url('/admin/passkeys')) ?>" title="通行密钥">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="8" cy="12" r="3.5"/><path d="M11.5 12H21M17 12v3M19.5 12v2.5"/></svg>
        <span class="hide-collapsed">通行密钥</span>
      </a>
      <a href="<?= e(url('/admin/appearance')) ?>" title="外观">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8"/><path d="M12 4a8 8 0 010 16z" fill="currentColor" stroke="none"/></svg>
        <span class="hide-collapsed">外观</span>
      </a>
      <a href="<?= e(url('/admin/stats')) ?>" title="数据总览">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 19V10M10 19V5M15 19v-7M20 19V8"/></svg>
        <span class="hide-collapsed">数据总览</span>
      </a>
    </div>
  </aside>
  <div class="drawer-mask" id="drawer-mask"></div>

  <main class="main">
    <header class="chat-top">
      <button class="icon-btn" id="open-drawer" title="打开侧栏" aria-label="打开侧栏" style="display:none">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
      </button>
      <div class="session-title" id="session-title">新会话</div>
      <div class="chat-top-right">
        <button class="model-trigger" id="model-menu-trigger" type="button" aria-haspopup="true" aria-expanded="false" title="模型与思考设置">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h9M17 7h3M4 12h3M11 12h9M4 17h11M19 17h1"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="17" r="2"/></svg>
          <span class="model-trigger-label" id="model-trigger-label"><?= e($defaultName) ?></span>
          <svg class="chev" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 10l5 5 5-5"/></svg>
        </button>

        <div class="popover-menu" id="model-menu" hidden>
          <div class="popover-section">
            <div class="popover-title">模型</div>
            <div class="option-list" id="model-option-list">
              <?php if (!$models): ?>
                <div class="menu-empty">还没有启用模型，请先到「模型」页添加</div>
              <?php endif; ?>
              <?php foreach ($models as $m): ?>
                <button type="button" class="menu-option<?= (int) $m['id'] === $defaultId ? ' selected' : '' ?>"
                        data-model-id="<?= (int) $m['id'] ?>" data-model-name="<?= e($m['display_name']) ?>">
                  <span class="option-text">
                    <span class="option-main"><?= e($m['display_name']) ?></span>
                    <span class="option-sub"><?= e($m['model_id']) ?></span>
                  </span>
                  <?php if ((int) $m['supports_reasoning'] === 1): ?><span class="badge">推理</span><?php endif; ?>
                  <span class="option-check"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7"/></svg></span>
                </button>
              <?php endforeach; ?>
            </div>
          </div>
          <div class="popover-divider"></div>
          <div class="popover-section">
            <div class="menu-row">
              <div>
                <div class="popover-title">深度思考</div>
                <div class="popover-help">开启后按思考强度请求模型</div>
              </div>
              <button type="button" class="switch" id="deep-thinking-switch" role="switch" aria-checked="false" aria-label="深度思考"><span></span></button>
            </div>
            <div class="popover-title" style="margin-top:12px">思考强度</div>
            <div class="segmented" id="reasoning-effort">
              <button type="button" data-effort="low">低</button>
              <button type="button" data-effort="medium" class="active">中</button>
              <button type="button" data-effort="high">高</button>
            </div>
          </div>
        </div>
      </div>
    </header>

    <div class="messages" id="messages"></div>

    <div class="composer-wrap">
      <div class="composer-inner">
        <div id="notice" style="display:none"></div>
        <div class="composer">
          <textarea id="input" rows="1" placeholder="给助手发消息…" aria-label="消息输入框"></textarea>
          <button class="composer-btn composer-btn-primary" id="send" type="button" title="发送" aria-label="发送">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19V5"/><path d="M6 11l6-6 6 6"/></svg>
          </button>
          <button class="composer-btn" id="stop" type="button" title="停止生成" aria-label="停止" hidden>
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="7" width="10" height="10" rx="2" fill="currentColor" stroke="none"/></svg>
          </button>
        </div>
        <div class="composer-hint">Enter 发送 · Shift+Enter 换行 · 纯文本对话</div>
      </div>
    </div>
  </main>
</div>
<div class="ctx-menu" id="session-menu" hidden></div>
<script>
/* 手机端显示抽屉按钮（CSS 已把 <768px 的侧栏变抽屉） */
(function () {
  if (window.innerWidth <= 768) {
    var btn = document.getElementById('open-drawer');
    if (btn) { btn.style.display = 'inline-flex'; }
  }
})();
</script>
</body>
</html>
