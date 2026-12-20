<?php
/**
 * 后台导航。$active 由各页面传入。
 */
$active = isset($active) ? $active : '';
$items = [
    'settings' => ['/admin/settings', '设置'],
    'models' => ['/admin/models', '模型'],
    'memory' => ['/admin/memories', '记忆'],
    'passkeys' => ['/admin/passkeys', '通行密钥'],
    'appearance' => ['/admin/appearance', '外观'],
    'stats' => ['/admin/stats', '数据总览'],
];
?>
<nav class="admin-nav">
  <span class="brand"><?= e(site_name()) ?></span>
  <a href="<?= e(url('/chat')) ?>">← 聊天</a>
  <?php foreach ($items as $key => $item): ?>
    <a href="<?= e(url($item[0])) ?>" class="<?= $active === $key ? 'active' : '' ?>"><?= e($item[1]) ?></a>
  <?php endforeach; ?>
  <span class="spacer"></span>
  <form method="post" action="<?= e(url('/logout')) ?>" style="margin:0">
    <?= csrf_field() ?>
    <button class="btn btn-ghost btn-sm" type="submit">退出</button>
  </form>
</nav>
