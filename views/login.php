<?php
/** @var array $flashes */
?>
<?php \App\Core\View::partial('partials/head', ['title' => '登录', 'theme' => ['preset' => 'ink', 'mode' => 'system', 'accent' => '#16181d'], 'csrf' => $csrf]); ?>
<div class="auth-wrap">
  <div class="auth-card">
    <h1>登录</h1>
    <p class="sub">仅限主人访问</p>

    <?php foreach (($flashes ?? []) as $flash): ?>
      <div class="flash <?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
    <?php endforeach; ?>
    <div class="flash error" id="login-error" style="display:none"></div>

    <form method="post" action="<?= e(url('/login')) ?>" autocomplete="on">
      <?= csrf_field() ?>
      <input type="hidden" name="next" value="<?= e($next ?? url('/chat')) ?>">
      <div class="field">
        <label for="password">密码</label>
        <!-- 没有账号名字段；autocomplete=webauthn 让支持的浏览器弹出通行密钥候选（Conditional UI） -->
        <input class="input" type="password" id="password" name="password" autocomplete="webauthn" required autofocus>
      </div>
      <button class="btn btn-primary" type="submit">登录</button>
    </form>

    <button class="btn passkey-apple-btn" id="passkey-btn" type="button" <?= empty($hasPasskey) ? 'disabled title="尚未绑定通行密钥，请先用密码登录后在设置中绑定"' : '' ?>>
      <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M11.182.008C11.148-.03 9.923.023 8.857 1.18c-1.066 1.156-.902 2.482-.878 2.516.024.034 1.52.087 2.475-1.258.955-1.345.762-2.391.728-2.43Zm3.314 11.733c-.048-.096-2.325-1.234-2.113-3.422.212-2.189 1.675-2.789 1.698-2.854.023-.065-.597-.79-1.254-1.157a3.692 3.692 0 0 0-1.563-.434c-.108-.003-.483-.095-1.254.116-.508.139-1.653.589-1.968.607-.316.018-1.256-.522-2.267-.665-.647-.125-1.333.131-1.824.328-.49.196-1.422.754-2.074 2.237-.652 1.482-.311 3.83-.067 4.56.244.729.625 1.924 1.273 2.796.576.984 1.34 1.667 1.659 1.899.319.232 1.219.386 1.843.067.502-.308 1.408-.485 1.766-.472.357.013 1.061.154 1.782.539.571.197 1.111.115 1.652-.105.541-.221 1.324-1.059 2.238-2.758.347-.79.505-1.217.473-1.282Z"/></svg>
      <span>使用Apple通行密钥登录</span>
    </button>
  </div>
</div>
</body>
</html>
