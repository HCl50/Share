<?php
/** @var array $models */
/** @var array|null $defaultModel */
/** @var array $sessions */
$openId = isset($_GET['session']) ? (int) $_GET['session'] : 0;
$defaultId = $defaultModel ? (int) $defaultModel['id'] : 0;
?>
<?php \App\Core\View::partial('partials/head', ['title' => '私人助手', 'theme' => $theme, 'csrf' => $csrf, 'page' => 'chat']); ?>
<div class="app" id="chat-app" data-session-id="<?= $openId ?>">
  <aside class="sidebar" id="sidebar">
    <div class="sidebar-head">
      <div class="sidebar-brand">
        <strong class="hide-collapsed">私人助手</strong>
        <button class="icon-btn" id="collapse-sidebar" title="折叠侧栏" aria-label="折叠侧栏">≣</button>
      </div>
      <button class="btn btn-sm hide-collapsed" id="new-session" type="button" style="width:100%">+ 新建会话</button>
      <div class="session-search hide-collapsed">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        <input class="input" id="session-search" type="search" placeholder="搜索会话与消息…" aria-label="搜索会话">
      </div>
    </div>
    <div class="session-list" id="session-list">
      <?php if (!$sessions): ?>
        <div class="empty" style="padding:12px">还没有会话</div>
      <?php endif; ?>
      <?php foreach ($sessions as $s): ?>
        <div class="session-item<?= $openId === (int) $s['id'] ? ' active' : '' ?>" data-id="<?= (int) $s['id'] ?>">
          <?php if ((int) $s['pinned'] === 1): ?><span class="pin">★</span><?php endif; ?>
          <span class="title"><?= e($s['title']) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="sidebar-foot">
      <a href="<?= e(url('/admin/settings')) ?>"><span class="ico">⚙</span><span class="hide-collapsed">设置</span></a>
      <a href="<?= e(url('/admin/models')) ?>"><span class="ico">◈</span><span class="hide-collapsed">模型</span></a>
      <a href="<?= e(url('/admin/memories')) ?>"><span class="ico">✦</span><span class="hide-collapsed">记忆</span></a>
      <a href="<?= e(url('/admin/passkeys')) ?>"><span class="ico">⌘</span><span class="hide-collapsed">通行密钥</span></a>
      <a href="<?= e(url('/admin/appearance')) ?>"><span class="ico">◐</span><span class="hide-collapsed">外观</span></a>
      <a href="<?= e(url('/admin/stats')) ?>"><span class="ico">▤</span><span class="hide-collapsed">数据总览</span></a>
    </div>
  </aside>
  <div class="drawer-mask" id="drawer-mask"></div>

  <main class="main">
    <header class="chat-top">
      <button class="icon-btn" id="open-drawer" title="打开侧栏" aria-label="打开侧栏" style="display:none">☰</button>
      <div class="session-title" id="session-title">新会话</div>
      <div class="top-actions" id="top-actions" style="visibility:hidden">
        <select class="input select model-select" id="model-select" title="仅本次会话临时切换，刷新后回到默认模型" aria-label="临时切换模型">
          <?php foreach ($models as $m): ?>
            <option value="<?= (int) $m['id'] ?>" <?= (int) $m['id'] === $defaultId ? 'selected' : '' ?>><?= e($m['display_name']) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-sm" data-session-act="rename" type="button">重命名</button>
        <button class="btn btn-sm" data-session-act="pin" type="button">置顶</button>
        <a class="btn btn-sm" id="export-md" href="#" title="导出为 Markdown">MD</a>
        <a class="btn btn-sm" id="export-json" href="#" title="导出为 JSON">JSON</a>
        <button class="btn btn-sm" data-session-act="clear" type="button">清空</button>
        <button class="btn btn-sm btn-danger" data-session-act="delete" type="button">删除</button>
      </div>
    </header>

    <div class="messages" id="messages"></div>

    <div class="composer-wrap">
      <div class="composer-inner">
        <div id="notice" style="display:none"></div>
        <div class="composer">
          <textarea id="input" rows="1" placeholder="给助手发消息…" aria-label="消息输入框"></textarea>
          <button class="btn btn-primary" id="send" type="button">发送</button>
          <button class="btn" id="stop" type="button" hidden>停止</button>
        </div>
        <div class="composer-hint">Enter 发送 · Shift+Enter 换行 · 纯文本对话</div>
      </div>
    </div>
  </main>
</div>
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
