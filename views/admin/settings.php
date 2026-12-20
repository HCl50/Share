<?php
/** @var array $settings */
/** @var array $models */
/** @var array|null $auxModel */
/** @var array|null $titleModel */
/** @var array $version */
$siteNameValue = trim((string) ($settings['site_name'] ?? ''));
if ($siteNameValue === '') {
    $siteNameValue = site_name();
}
?>
<?php \App\Core\View::partial('partials/head', ['title' => '设置', 'theme' => $theme, 'csrf' => $csrf, 'adminScripts' => true, 'page' => 'settings']); ?>
<?php \App\Core\View::partial('partials/admin_nav', ['active' => 'settings']); ?>
<main class="admin-main">
  <h1>设置</h1>
  <p class="page-sub">system prompt 全局唯一一份，保存后对已有会话的下一条消息立即生效。</p>

  <?php foreach (($flashes ?? []) as $flash): ?>
    <div class="flash <?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
  <?php endforeach; ?>

  <section class="card" id="update-card">
    <h2>版本与更新</h2>
    <p class="hint" style="margin-bottom:12px">
      当前运行提交：<span class="commit-chip" id="current-commit"><?= e($version['commit'] !== '' ? $version['commit'] : '未知') ?></span>
      <?php if (!empty($version['branch'])): ?><span class="badge"><?= e($version['branch']) ?></span><?php endif; ?>
      <?php if (!empty($version['subject'])): ?><span class="hint"> · <?= e($version['subject']) ?></span><?php endif; ?>
    </p>
    <p class="hint" style="margin-bottom:12px">
      「检查更新」会执行 <code>bin/update.sh</code>，从 GitHub 仓库 <code>HCl50/Share</code> 的 <code>main</code> 分支下载最新文件并覆盖代码（不要求运行目录是 Git 仓库，也不依赖 git 命令）；
      <code>.env</code>、<code>storage/</code>、<code>vendor/</code>、<code>.uploads/</code> 等本地文件不会被覆盖。
    </p>
    <?php if (empty($version['can_update'])): ?>
      <div class="flash error" style="margin-bottom:0"><?= e($version['reason']) ?></div>
    <?php else: ?>
      <div class="card-actions" style="margin-top:0">
        <button class="btn btn-primary" id="check-update" type="button">检查更新</button>
      </div>
    <?php endif; ?>
    <div id="update-result" style="display:none;margin-top:12px"></div>
    <pre id="update-log" class="update-log" style="display:none"></pre>
  </section>

  <section class="card">
    <h2>站点名称</h2>
    <form method="post" action="<?= e(url('/admin/settings/site')) ?>">
      <?= csrf_field() ?>
      <div class="field" style="max-width:420px">
        <label for="site_name">页面左上角显示的站点名称</label>
        <input class="input" id="site_name" name="site_name" maxlength="100" required value="<?= e($siteNameValue) ?>">
        <p class="hint">默认取安装时填写的站点名称（RP_NAME），在这里修改后会立即替换聊天页与后台左上角标题。</p>
      </div>
      <button class="btn btn-primary" type="submit">保存站点名称</button>
    </form>
  </section>

  <section class="card">
    <h2>System Prompt
      <span class="badge">v<?= (int) $settings['system_prompt_version'] ?></span>
      <?php if (!empty($settings['system_prompt_updated_at'])): ?>
        <span class="badge">更新于 <?= e($settings['system_prompt_updated_at']) ?> UTC</span>
      <?php endif; ?>
    </h2>
    <form method="post" action="<?= e(url('/admin/settings/system-prompt')) ?>">
      <?= csrf_field() ?>
      <div class="field">
        <textarea class="textarea" name="system_prompt" rows="8" required><?= e($settings['system_prompt']) ?></textarea>
        <p class="hint">全站共用；记忆注入会紧随其后，历史消息在记忆之后。</p>
      </div>
      <button class="btn btn-primary" type="submit">保存 system prompt</button>
    </form>
  </section>

  <section class="card">
    <h2>模型选择</h2>
    <form method="post" action="<?= e(url('/admin/settings/models')) ?>">
      <?= csrf_field() ?>
      <div class="row">
        <div class="field">
          <label for="default_model_id">默认对话模型</label>
          <select class="input select" id="default_model_id" name="default_model_id">
            <?php foreach ($models as $m): ?>
              <option value="<?= (int) $m['id'] ?>" <?= (int) $settings['default_model_id'] === (int) $m['id'] ? 'selected' : '' ?>>
                <?= e($m['display_name']) ?> · <?= e($m['model_id']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="aux_model_id">辅助模型（记忆抽取 / 去重 / 重排 / 摘要）</label>
          <select class="input select" id="aux_model_id" name="aux_model_id">
            <option value="0" <?= empty($settings['aux_model_id']) ? 'selected' : '' ?>>未配置（回退默认对话模型）</option>
            <?php foreach ($models as $m): ?>
              <option value="<?= (int) $m['id'] ?>" <?= (int) $settings['aux_model_id'] === (int) $m['id'] ? 'selected' : '' ?>>
                <?= e($m['display_name']) ?> · <?= e($m['model_id']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <p class="hint">
            <?php if ($auxFallback): ?>
              当前未单独配置辅助模型，将回退使用默认对话模型（可以用更便宜的小模型来省钱）。
            <?php else: ?>
              当前辅助模型：<?= e($auxModel ? $auxModel['display_name'] : '') ?>。
            <?php endif; ?>
          </p>
        </div>
        <div class="field">
          <label for="title_model_id">会话标题模型（用小模型生成首条消息的标题）</label>
          <select class="input select" id="title_model_id" name="title_model_id">
            <option value="0" <?= empty($settings['title_model_id']) ? 'selected' : '' ?>>未配置（回退辅助模型 / 默认对话模型）</option>
            <?php foreach ($models as $m): ?>
              <option value="<?= (int) $m['id'] ?>" <?= (int) ($settings['title_model_id'] ?? 0) === (int) $m['id'] ? 'selected' : '' ?>>
                <?= e($m['display_name']) ?> · <?= e($m['model_id']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <p class="hint">
            <?php if (!empty($titleFallback)): ?>
              当前未单独配置标题模型，将回退使用辅助模型 / 默认对话模型；建议选一个便宜的小模型。
            <?php else: ?>
              当前标题模型：<?= e($titleModel ? $titleModel['display_name'] : '') ?>。
            <?php endif; ?>
          </p>
        </div>
      </div>
      <button class="btn btn-primary" type="submit">保存模型选择</button>
    </form>
  </section>

  <section class="card">
    <h2>API 设置</h2>
    <form method="post" action="<?= e(url('/admin/settings/api')) ?>">
      <?= csrf_field() ?>
      <div class="field">
        <label for="base_url">Base URL</label>
        <input class="input" id="base_url" name="base_url" type="url" placeholder="https://api.deepseek.com/v1" value="<?= e($settings['base_url']) ?>">
        <p class="hint">兼容 OpenAI 规范即可：DeepSeek / 通义 / 豆包 / 本地 vLLM。写不写 /v1 都可以。</p>
      </div>
      <div class="row">
        <div class="field">
          <label for="api_key">API Key</label>
          <input class="input" id="api_key" name="api_key" type="password" autocomplete="off"
                 placeholder="<?= $apiKeyMasked !== '' ? e($apiKeyMasked) : 'sk-...' ?>">
          <p class="hint">数据库里是 sodium 密文；这里只显示脱敏值，留空表示不修改。</p>
        </div>
        <div class="field" style="max-width:180px">
          <label for="request_timeout">超时（秒）</label>
          <input class="input" id="request_timeout" name="request_timeout" type="number" min="10" max="600" value="<?= (int) $settings['request_timeout'] ?>">
        </div>
      </div>
      <label class="hint" style="display:flex;align-items:center;gap:6px">
        <input type="checkbox" name="clear_api_key" value="1"> 清除已保存的 API Key
      </label>
      <div class="card-actions">
        <button class="btn btn-primary" type="submit">保存 API 设置</button>
      </div>
    </form>
  </section>

  <section class="card">
    <h2>安全入口</h2>
    <p class="hint" style="margin-bottom:12px">
      已绑定 <?= (int) $passkeyCount ?> 枚通行密钥。
      <?php if ($apiKeyMasked === ''): ?>尚未配置 API Key。<?php endif; ?>
    </p>
    <a class="btn" href="<?= e(url('/admin/passkeys')) ?>">管理通行密钥</a>
  </section>

  <section class="card">
    <h2>最近 50 次登录尝试</h2>
    <div class="table-wrap">
      <table class="data">
        <thead><tr><th>时间 (UTC)</th><th>IP</th><th>User-Agent</th><th>结果</th></tr></thead>
        <tbody>
        <?php if (!$attempts): ?>
          <tr><td colspan="4" class="empty">还没有记录。</td></tr>
        <?php endif; ?>
        <?php foreach ($attempts as $a): ?>
          <tr class="<?= (int) $a['success'] === 0 ? 'row-danger' : '' ?>">
            <td><?= e($a['created_at']) ?></td>
            <td><?= e($a['ip']) ?></td>
            <td style="max-width:420px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($a['user_agent']) ?></td>
            <td><?= (int) $a['success'] === 1 ? '成功' : '失败' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
</main>
</body>
</html>
