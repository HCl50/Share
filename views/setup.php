<?php
/**
 * 一次性初始化页：只能设置密码；设置完成后该入口永久 404。
 * 不接受任何 URL 参数（不做 next/回跳，避免被诱导）。
 */
?>
<?php \App\Core\View::partial('partials/head', ['title' => '首次配置', 'theme' => ['preset' => 'ink', 'mode' => 'system', 'accent' => '#16181d'], 'csrf' => $csrf]); ?>
<div class="auth-wrap">
  <div class="auth-card">
    <h1>首次配置</h1>
    <p class="sub">设置主人密码，完成后本页面将永久关闭</p>

    <?php foreach (($flashes ?? []) as $flash): ?>
      <div class="flash <?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
    <?php endforeach; ?>

    <form method="post" action="<?= e(url('/setup')) ?>">
      <?= csrf_field() ?>
      <div class="field">
        <label for="password">密码（至少 12 位）</label>
        <input class="input" type="password" id="password" name="password" minlength="12" required autofocus autocomplete="new-password">
        <div class="strength"><i id="strength-bar"></i></div>
        <p class="hint" id="strength-text">建议混合大小写、数字与符号，但不强制。</p>
      </div>
      <div class="field">
        <label for="password_confirm">再输入一次</label>
        <input class="input" type="password" id="password_confirm" name="password_confirm" minlength="12" required autocomplete="new-password">
      </div>
      <button class="btn btn-primary" type="submit">完成初始化</button>
    </form>
  </div>
</div>
<script>
(function () {
  var input = document.getElementById('password');
  var bar = document.getElementById('strength-bar');
  var text = document.getElementById('strength-text');
  if (!input) { return; }
  input.addEventListener('input', function () {
    var v = input.value;
    var score = 0;
    if (v.length >= 12) { score++; }
    if (/[a-z]/.test(v) && /[A-Z]/.test(v)) { score++; }
    if (/[0-9]/.test(v)) { score++; }
    if (/[^A-Za-z0-9]/.test(v)) { score++; }
    var pct = Math.min(100, score * 25);
    bar.style.width = pct + '%';
    var labels = ['太短', '弱', '一般', '不错', '很强'];
    text.textContent = '强度：' + labels[Math.max(0, score)] + '（建议混合大小写、数字与符号，但不强制）';
  });
})();
</script>
</body>
</html>
