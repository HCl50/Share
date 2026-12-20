<?php
/** @var array $settings */
$presetMeta = [
    'ink' => ['墨白', ['#fbfbfa', '#16181d', '#6b7280', '#e5e5e2']],
    'graphite' => ['石墨', ['#f2f4f6', '#4b5563', '#22262b', '#dcdfe3']],
    'indigo' => ['靛青', ['#f8f8fd', '#4f46e5', '#1d2033', '#e3e1f0']],
    'sand' => ['暖砂', ['#fbf7f0', '#a4642b', '#2b2620', '#e8dfd0']],
    'pine' => ['松绿', ['#f6f9f6', '#2f6f4f', '#1c2520', '#dde8de']],
    'sakura' => ['樱灰', ['#fcf8f9', '#b25b78', '#2a2226', '#efe2e7']],
];
$quickColors = ['#16181d', '#4f46e5', '#2f6f4f', '#a4642b', '#b25b78', '#dda15e', '#0ea5e9', '#ef4444'];
?>
<?php \App\Core\View::partial('partials/head', ['title' => '外观', 'theme' => $theme, 'csrf' => $csrf, 'adminScripts' => true, 'page' => 'appearance']); ?>
<?php \App\Core\View::partial('partials/admin_nav', ['active' => 'appearance']); ?>
<main class="admin-main" id="appearance-app"
      data-preset="<?= e($settings['theme_preset']) ?>"
      data-mode="<?= e($settings['theme_mode']) ?>"
      data-accent="<?= e($settings['accent_color']) ?>">
  <h1>外观</h1>
  <p class="page-sub">点击即时生效，无需刷新；同时写入本地缓存与数据库，换设备登录也保持一致。</p>

  <section class="card">
    <h2>主题预设</h2>
    <div class="theme-grid">
      <?php foreach ($presetMeta as $key => $meta): ?>
        <div class="theme-card <?= $settings['theme_preset'] === $key ? 'selected' : '' ?>" data-preset="<?= e($key) ?>">
          <div class="chips">
            <?php foreach ($meta[1] as $color): ?>
              <i style="background:<?= e($color) ?>"></i>
            <?php endforeach; ?>
          </div>
          <div class="name"><?= e($meta[0]) ?></div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="card">
    <h2>深浅模式</h2>
    <div class="mode-seg">
      <button type="button" data-mode="system" class="<?= $settings['theme_mode'] === 'system' ? 'active' : '' ?>">跟随系统</button>
      <button type="button" data-mode="light" class="<?= $settings['theme_mode'] === 'light' ? 'active' : '' ?>">浅色</button>
      <button type="button" data-mode="dark" class="<?= $settings['theme_mode'] === 'dark' ? 'active' : '' ?>">深色</button>
    </div>
    <p class="hint" style="margin-top:10px">首屏防白闪脚本在 CSS 加载前执行，深色模式下不会闪白。</p>
  </section>

  <section class="card">
    <h2>强调色</h2>
    <div class="swatches">
      <span class="accent-preview" id="accent-preview" style="background:<?= e($settings['accent_color']) ?>"></span>
      <input class="input accent-hex" id="accent-color-hex" type="text" maxlength="7" value="<?= e($settings['accent_color']) ?>"
             placeholder="#16181d" aria-label="强调色十六进制值" spellcheck="false">
      <?php foreach ($quickColors as $color): ?>
        <button type="button" data-quick-color="<?= e($color) ?>" style="background:<?= e($color) ?>" aria-label="使用 <?= e($color) ?>"></button>
      <?php endforeach; ?>
    </div>
    <p class="hint" style="margin-top:10px">
      在输入框填写十六进制颜色（如 <code>#4f46e5</code>）或点击快捷色块；按钮文字颜色会按相对亮度自动选黑或白（阈值 0.179），并派生 12% 透明度的浅底用于选中态与引用块。
    </p>
  </section>
</main>
</body>
</html>
