<?php
/** @var array $memories */
/** @var array $filters */
$labels = ['profile' => '档案', 'preference' => '偏好', 'fact' => '事实', 'project' => '项目', 'correction' => '纠正'];
$queryBase = function ($page) use ($filters) {
    return url('/admin/memories?' . http_build_query([
        'category' => $filters['category'],
        'archived' => $filters['archived'],
        'q' => $filters['q'],
        'page' => $page,
    ]));
};
$totalPages = max(1, (int) ceil($total / max(1, $perPage)));
?>
<?php \App\Core\View::partial('partials/head', ['title' => '记忆', 'theme' => $theme, 'csrf' => $csrf, 'adminScripts' => true, 'page' => 'memory']); ?>
<?php \App\Core\View::partial('partials/admin_nav', ['active' => 'memory']); ?>
<main class="admin-main" id="memory-app">
  <h1>记忆</h1>
  <p class="page-sub">L3 全局记忆：跨会话共享。自动抽取的条目可在此编辑、置顶、归档或查看替代链；手动操作优先级更高。</p>

  <section class="card">
    <div class="chart-head">
      <h2>筛选</h2>
      <button class="btn btn-primary" id="memory-add" type="button">+ 手动新增</button>
    </div>
    <form method="get" action="<?= e(entry_url()) ?>" class="row" style="align-items:flex-end">
      <input type="hidden" name="r" value="/admin/memories">
      <div class="field" style="max-width:160px">
        <label>分类</label>
        <select class="input select" name="category">
          <option value="">全部</option>
          <?php foreach ($labels as $key => $label): ?>
            <option value="<?= e($key) ?>" <?= $filters['category'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="max-width:160px">
        <label>归档</label>
        <select class="input select" name="archived">
          <option value="0" <?= $filters['archived'] === '0' ? 'selected' : '' ?>>未归档</option>
          <option value="1" <?= $filters['archived'] === '1' ? 'selected' : '' ?>>已归档</option>
          <option value="all" <?= $filters['archived'] === 'all' ? 'selected' : '' ?>>全部</option>
        </select>
      </div>
      <div class="field">
        <label>关键词</label>
        <input class="input" name="q" value="<?= e($filters['q']) ?>" placeholder="按内容或关键词筛选">
      </div>
      <div class="field" style="max-width:120px">
        <button class="btn" type="submit" style="width:100%">筛选</button>
      </div>
    </form>
  </section>

  <section class="card">
    <h2>共 <?= (int) $total ?> 条</h2>
    <div class="table-wrap">
      <table class="data">
        <thead>
        <tr><th>内容</th><th>分类</th><th>重要性</th><th>命中</th><th>来源</th><th>操作</th></tr>
        </thead>
        <tbody>
        <?php if (!$memories): ?>
          <tr><td colspan="6" class="empty">没有符合条件的记忆。</td></tr>
        <?php endif; ?>
        <?php foreach ($memories as $m): ?>
          <tr data-content="<?= e($m['content']) ?>"
              data-category="<?= e($m['category']) ?>"
              data-importance="<?= (int) $m['importance'] ?>"
              data-keywords="<?= e($m['keywords']) ?>">
            <td style="max-width:420px">
              <?= e($m['content']) ?>
              <?php if ((int) $m['archived'] === 1): ?><span class="badge">已归档</span><?php endif; ?>
              <?php if ((int) $m['manual'] === 1): ?><span class="badge">手动</span><?php endif; ?>
              <?php if (!empty($m['superseded_by'])): ?><span class="badge">已被替代</span><?php endif; ?>
              <div class="hint">关键词：<?= e($m['keywords']) ?></div>
            </td>
            <td><?= e($labels[$m['category']] ?? $m['category']) ?></td>
            <td><?= (int) $m['importance'] ?></td>
            <td class="num"><?= (int) $m['use_count'] ?></td>
            <td class="num">
              <?php if (!empty($m['source_session_id'])): ?>
                <a href="<?= e(url('/chat?session=' . (int) $m['source_session_id'])) ?>">#<?= (int) $m['source_session_id'] ?></a>
              <?php else: ?>—<?php endif; ?>
            </td>
            <td style="white-space:nowrap">
              <button class="btn btn-sm" type="button" data-memory-edit="<?= (int) $m['id'] ?>">编辑</button>
              <button class="btn btn-sm" type="button" data-memory-pin="<?= (int) $m['id'] ?>" title="重要性拉到 5">置顶</button>
              <button class="btn btn-sm" type="button" data-memory-archive="<?= (int) $m['id'] ?>"><?= (int) $m['archived'] === 1 ? '恢复' : '归档' ?></button>
              <button class="btn btn-sm" type="button" data-memory-chain="<?= (int) $m['id'] ?>">替代链</button>
              <button class="btn btn-sm btn-danger" type="button" data-memory-delete="<?= (int) $m['id'] ?>">删除</button>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($totalPages > 1): ?>
      <div class="card-actions">
        <?php if ((int) $page > 1): ?><a class="btn btn-sm" href="<?= e($queryBase($page - 1)) ?>">上一页</a><?php endif; ?>
        <span class="hint">第 <?= (int) $page ?> / <?= $totalPages ?> 页</span>
        <?php if ((int) $page < $totalPages): ?><a class="btn btn-sm" href="<?= e($queryBase($page + 1)) ?>">下一页</a><?php endif; ?>
      </div>
    <?php endif; ?>
  </section>

  <dialog class="modal" id="memory-dialog">
    <h3 id="memory-dialog-title">记忆</h3>
    <form id="memory-form">
      <div class="field">
        <label>内容</label>
        <textarea class="textarea" name="content" rows="3" required></textarea>
      </div>
      <div class="row">
        <div class="field">
          <label>分类</label>
          <select class="input select" name="category">
            <?php foreach ($labels as $key => $label): ?>
              <option value="<?= e($key) ?>"><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field" style="max-width:120px">
          <label>重要性</label>
          <input class="input" name="importance" type="number" min="1" max="5" value="5">
        </div>
      </div>
      <div class="field">
        <label>关键词（空格分隔，可留空自动生成）</label>
        <input class="input" name="keywords">
      </div>
    </form>
    <div id="memory-chain" style="margin-top:12px"></div>
    <div class="actions">
      <button class="btn" type="button" id="memory-close">关闭</button>
      <button class="btn btn-primary" type="submit" form="memory-form" id="memory-save">保存</button>
    </div>
  </dialog>
</main>
</body>
</html>
