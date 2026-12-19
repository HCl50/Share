<?php
/** @var array $credentials */
/** @var bool $hasPassword */
?>
<?php \App\Core\View::partial('partials/head', ['title' => '通行密钥', 'theme' => $theme, 'csrf' => $csrf, 'adminScripts' => true, 'page' => 'passkeys']); ?>
<?php \App\Core\View::partial('partials/admin_nav', ['active' => 'passkeys']); ?>
<main class="admin-main" id="passkeys-app">
  <h1>通行密钥</h1>
  <p class="page-sub">支持同时绑定多枚（iPhone / MacBook / iPad 的 iCloud 钥匙串）。删除时若密码未设置且只剩最后一枚可用密钥，会被拒绝。</p>

  <section class="card">
    <div class="chart-head">
      <h2>已绑定 <?= count($credentials) ?> 枚</h2>
      <button class="btn btn-primary" id="passkey-register" type="button">+ 绑定新通行密钥</button>
    </div>
    <p class="hint" style="margin-bottom:14px">
      通行密钥强依赖 HTTPS 与稳定域名（localhost 例外）。http 公网环境只能使用密码登录。
      <?php if (!$hasPassword): ?>
        <strong>当前尚未设置密码</strong>，请尽快通过命令行 bin/reset-password.php 设置，避免丢失设备后无法登录。
      <?php endif; ?>
    </p>
    <div class="table-wrap">
      <table class="data">
        <thead><tr><th>名称</th><th>创建时间</th><th>最近使用</th><th>状态</th><th>操作</th></tr></thead>
        <tbody>
        <?php if (!$credentials): ?>
          <tr><td colspan="5" class="empty">还没有绑定通行密钥。</td></tr>
        <?php endif; ?>
        <?php foreach ($credentials as $c): ?>
          <tr data-name="<?= e($c['name']) ?>">
            <td><?= e($c['name']) ?></td>
            <td><?= e($c['created_at']) ?></td>
            <td><?= e($c['last_used_at'] ?: '—') ?></td>
            <td>
              <?php if ((int) $c['suspicious'] === 1): ?>
                <span class="badge badge-danger">可疑：签名计数异常</span>
              <?php else: ?>
                <span class="badge badge-ok">正常</span>
              <?php endif; ?>
            </td>
            <td style="white-space:nowrap">
              <button class="btn btn-sm" type="button" data-passkey-rename="<?= (int) $c['id'] ?>">重命名</button>
              <?php if ((int) $c['suspicious'] === 1): ?>
                <button class="btn btn-sm" type="button" data-passkey-clear="<?= (int) $c['id'] ?>">密码复核</button>
              <?php endif; ?>
              <button class="btn btn-sm btn-danger" type="button" data-passkey-delete="<?= (int) $c['id'] ?>">删除</button>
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
