<?php
/**
 * 全站 head。
 *
 * 防白闪（FOUC）：在 CSS 之前用内联脚本同步读取 localStorage 并写入
 * html[data-preset]/[data-theme] 与强调色变量。必须同步执行，不能 defer，
 * 否则深色模式下浏览器会先按浅色画一帧，再被脚本改成深色（白闪）。
 */
$theme = isset($theme) && is_array($theme) ? $theme : ['preset' => 'ink', 'mode' => 'system', 'accent' => '#16181d'];
$title = isset($title) ? $title : site_name();
$adminScripts = !empty($adminScripts);
?>
<!doctype html>
<html lang="zh-CN" data-preset="<?= e($theme['preset']) ?>" data-mode="<?= e($theme['mode']) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="<?= e($csrf ?? '') ?>">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?></title>
<script>
/* 主题变量派生 + 首屏防闪烁（同步，早于样式表） */
(function () {
  var server = <?= json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
  function rgb(hex) {
    var h = String(hex || '').replace('#', '');
    if (h.length === 3) { h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2]; }
    return [parseInt(h.slice(0, 2), 16), parseInt(h.slice(2, 4), 16), parseInt(h.slice(4, 6), 16)];
  }
  function accentFg(hex) {
    var c = rgb(hex);
    var v = c.map(function (x) {
      x = x / 255;
      return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4);
    });
    var lum = 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2];
    return lum > 0.179 ? '#111111' : '#ffffff';
  }
  function accentSoft(hex) {
    var c = rgb(hex);
    return 'rgba(' + c[0] + ', ' + c[1] + ', ' + c[2] + ', 0.12)';
  }
  var saved = {};
  try { saved = JSON.parse(localStorage.getItem('ai-theme') || '{}') || {}; } catch (e) { saved = {}; }
  var preset = saved.preset || server.preset || 'ink';
  var mode = saved.mode || server.mode || 'system';
  var accent = /^#[0-9a-fA-F]{6}$/.test(saved.accent || '') ? saved.accent : (server.accent || '#16181d');
  var dark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
  var resolved = mode === 'system' ? (dark ? 'dark' : 'light') : mode;
  var el = document.documentElement;
  el.setAttribute('data-preset', preset);
  el.setAttribute('data-mode', mode);
  el.setAttribute('data-theme', resolved);
  el.style.setProperty('--accent', accent);
  el.style.setProperty('--accent-fg', accentFg(accent));
  el.style.setProperty('--accent-soft', accentSoft(accent));
})();
</script>
<script>window.AI_BASE = <?= json_encode(\App\Core\Url::base(), JSON_UNESCAPED_SLASHES) ?>;</script>
<link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('hljs.css')) ?>">
<script defer src="<?= e(asset('marked.min.js')) ?>"></script>
<script defer src="<?= e(asset('highlight.min.js')) ?>"></script>
<script defer src="<?= e(asset('app.js')) ?>"></script>
<?php if ($adminScripts): ?>
<script defer src="<?= e(asset('admin.js')) ?>"></script>
<?php endif; ?>
</head>
<body data-page="<?= e(isset($page) ? $page : '') ?>">
