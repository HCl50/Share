<?php
/** @var array $models */
/** @var array $settings */
?>
<?php \App\Core\View::partial('partials/head', ['title' => '模型管理', 'theme' => $theme, 'csrf' => $csrf, 'adminScripts' => true, 'page' => 'models']); ?>
<?php \App\Core\View::partial('partials/admin_nav', ['active' => 'models']); ?>
<main class="admin-main">
  <h1>模型管理</h1>
  <p class="page-sub">模型 ID 必须与上游一致；上下文窗口用于 70% / 90% 压缩阈值判断。</p>

  <section class="card">
    <div class="chart-head">
      <h2 id="model-form-title">添加模型</h2>
      <button class="btn" id="import-models" type="button">从 /v1/models 导入</button>
    </div>
    <form id="model-form">
      <div class="row">
        <div class="field">
          <label>模型 ID</label>
          <input class="input" name="model_id" required placeholder="deepseek-chat">
        </div>
        <div class="field">
          <label>显示名称</label>
          <input class="input" name="display_name" placeholder="DeepSeek Chat">
        </div>
      </div>
      <div class="row">
        <div class="field">
          <label>上下文窗口（tokens）</label>
          <input class="input" name="context_window" type="number" min="1024" value="32768">
        </div>
        <div class="field">
          <label>输入单价（$/百万 token，可空）</label>
          <input class="input" name="price_in" type="number" step="0.0001" min="0">
        </div>
        <div class="field">
          <label>输出单价（$/百万 token，可空）</label>
          <input class="input" name="price_out" type="number" step="0.0001" min="0">
        </div>
        <div class="field" style="max-width:120px">
          <label>排序</label>
          <input class="input" name="sort_order" type="number" value="0">
        </div>
      </div>
      <div class="row" style="gap:20px;align-items:center">
        <label class="hint" style="display:flex;align-items:center;gap:6px"><input type="checkbox" name="enabled" checked> 启用</label>
        <label class="hint" style="display:flex;align-items:center;gap:6px"><input type="checkbox" name="supports_reasoning"> 推理模型</label>
      </div>
      <div class="card-actions">
        <button class="btn btn-primary" type="submit">保存模型</button>
        <button class="btn" id="model-cancel" type="button" hidden>取消编辑</button>
      </div>
    </form>
  </section>

  <section class="card">
    <h2>已配置模型</h2>
    <div class="table-wrap">
      <table class="data">
        <thead>
        <tr>
          <th>模型 ID</th><th>显示名</th><th>窗口</th><th>推理</th><th>输入/输出单价</th><th>状态</th><th>操作</th>
        </tr>
        </thead>
        <tbody>
        <?php if (!$models): ?>
          <tr><td colspan="7" class="empty">还没有模型，先添加一个或从上游导入。</td></tr>
        <?php endif; ?>
        <?php foreach ($models as $m): ?>
          <?php
          $isDefault = (int) $settings['default_model_id'] === (int) $m['id'];
          $isAux = (int) $settings['aux_model_id'] === (int) $m['id'];
          $isTitle = (int) ($settings['title_model_id'] ?? 0) === (int) $m['id'];
          ?>
          <tr data-model-id="<?= e($m['model_id']) ?>"
              data-display-name="<?= e($m['display_name']) ?>"
              data-window="<?= (int) $m['context_window'] ?>"
              data-reasoning="<?= (int) $m['supports_reasoning'] ?>"
              data-price-in="<?= $m['price_in'] === null ? '' : e($m['price_in']) ?>"
              data-price-out="<?= $m['price_out'] === null ? '' : e($m['price_out']) ?>"
              data-enabled="<?= (int) $m['enabled'] ?>"
              data-sort="<?= (int) $m['sort_order'] ?>">
            <td><?= e($m['model_id']) ?></td>
            <td><?= e($m['display_name']) ?></td>
            <td class="num"><?= number_format((int) $m['context_window']) ?></td>
            <td><?= (int) $m['supports_reasoning'] === 1 ? '是' : '否' ?></td>
            <td><?= $m['price_in'] === null || $m['price_out'] === null ? '—' : ('$' . e($m['price_in']) . ' / $' . e($m['price_out'])) ?></td>
            <td>
              <?= (int) $m['enabled'] === 1 ? '<span class="badge badge-ok">启用</span>' : '<span class="badge">停用</span>' ?>
              <?php if ($isDefault): ?><span class="badge">默认</span><?php endif; ?>
              <?php if ($isAux): ?><span class="badge">辅助</span><?php endif; ?>
              <?php if ($isTitle): ?><span class="badge">标题</span><?php endif; ?>
            </td>
            <td style="white-space:nowrap">
              <button class="btn btn-sm" type="button" data-edit-model="<?= (int) $m['id'] ?>">编辑</button>
              <button class="btn btn-sm btn-danger" type="button" data-delete-model="<?= (int) $m['id'] ?>">删除</button>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
</main>
</body>
</html>
