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

    <button class="btn" id="passkey-btn" type="button" <?= empty($hasPasskey) ? 'disabled title="尚未绑定通行密钥，请先用密码登录后在设置中绑定"' : '' ?>>
      使用通行密钥登录
    </button>
    <p class="hint" style="margin-top:14px">通行密钥需要 HTTPS 与稳定域名（localhost 例外）。</p>
  </div>
</div>
</body>
</html>
