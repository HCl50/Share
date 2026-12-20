<?php
/**
 * 网页安装向导（/install 或 /install.php）
 *
 * 部署流程：上传全部文件 → 访问 /install → 按指引完成配置。
 * 四步：环境检查 → 站点与数据库 → 管理员密码 → 执行安装。
 *
 * 安全约定：
 *  - 安装成功后写入 storage/install.lock；之后访问安装页一律 403；
 *  - 检测到已有 .env 也视为已安装并锁定，避免覆盖生产配置；
 *  - 所有 POST 校验 CSRF；数据库密码只存在服务端 session，不输出到 HTML；
 *  - 不把 PDO 堆栈吐到页面，详细错误只写 storage/logs/install-*.log。
 */

// 防止被重复包含时重复声明
if (defined('AI_INSTALLER_BOOTED')) {
    return;
}
define('AI_INSTALLER_BOOTED', true);

$INSTALL_ROOT = __DIR__;
$INSTALL_STORAGE = $INSTALL_ROOT . '/storage';
$INSTALL_ENV = $INSTALL_ROOT . '/.env';
$INSTALL_LOCK = $INSTALL_STORAGE . '/install.lock';
$INSTALL_MIGRATION = $INSTALL_ROOT . '/migrations/001_init.sql';

/** 应用所在子目录，例如 /share；根目录部署返回空串 */
function install_base_path()
{
    $script = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', (string) $_SERVER['SCRIPT_NAME']) : '';
    $dir = rtrim(dirname($script), '/');
    if ($dir === '.' || $dir === '/') {
        return '';
    }
    if (substr($dir, -7) === '/public') {
        $dir = substr($dir, 0, -7);
    }
    return $dir;
}

/** 带子目录前缀的直链（静态资源等，不经过 index.php） */
function install_url($path = '/')
{
    $base = install_base_path();
    $path = '/' . ltrim((string) $path, '/');
    if ($path === '/') {
        return $base === '' ? '/' : $base . '/';
    }
    return $base . $path;
}

/** 安装完成后的应用路由链接（统一走 index.php?r=...，不依赖 rewrite） */
function install_route_url($path = '/')
{
    $base = install_base_path();
    $path = (string) $path;
    $qpos = strpos($path, '?');
    $route = $qpos === false ? $path : substr($path, 0, $qpos);
    $query = $qpos === false ? '' : substr($path, $qpos + 1);
    $route = '/' . ltrim($route, '/');
    $url = $base . '/index.php?r=' . rawurlencode($route);
    if ($query !== '') {
        $url .= '&' . $query;
    }
    return $url;
}

$installBasePath = install_base_path();

$installHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('ai_install_session');
    @session_set_cookie_params([
        'lifetime' => 0,
        'path' => $installBasePath === '' ? '/' : $installBasePath . '/',
        'secure' => $installHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    @session_start();
}

if (!headers_sent()) {
    header('Content-Type: text/html; charset=utf-8');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}

// =====================================================================
// 工具函数
// =====================================================================

function install_h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function install_log($message, array $context = [])
{
    global $INSTALL_STORAGE;
    $dir = $INSTALL_STORAGE . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $line = '[' . gmdate('Y-m-d H:i:s') . '] ' . $message;
    if ($context) {
        $line .= ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    @file_put_contents($dir . '/install-' . gmdate('Y-m-d') . '.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function install_base_url()
{
    $base = install_base_path();
    $path = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/install', PHP_URL_PATH);
    $path = '/' . trim((string) $path, '/');
    if ($path === $base . '/install' || $path === '/install') {
        return $base . '/install';
    }
    return $base . '/install.php';
}

function install_redirect($url)
{
    header('Location: ' . $url, true, 302);
    exit;
}

/** 检测安装是否已锁定：锁文件或已有 .env 任一存在即视为已配置 */
function install_is_installed()
{
    global $INSTALL_ENV, $INSTALL_LOCK;
    return is_file($INSTALL_LOCK) || is_file($INSTALL_ENV);
}

function install_parse_env($file)
{
    $result = [];
    if (!is_file($file) || !is_readable($file)) {
        return $result;
    }
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return $result;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $pos));
        $val = trim(substr($line, $pos + 1));
        if ($val !== '' && ($val[0] === '"' || $val[0] === "'")) {
            $val = trim($val, $val[0]);
        }
        $result[$key] = $val;
    }
    return $result;
}

function install_env_quote($value)
{
    $value = (string) $value;
    if ($value === '') {
        return '""';
    }
    if (preg_match('/^[A-Za-z0-9_\.\/:\-\@\+%]+$/', $value)) {
        return $value;
    }
    if (strpos($value, "'") === false) {
        return "'" . $value . "'";
    }
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
}

function install_build_env(array $cfg, $encryptionKey)
{
    $lines = [];
    $lines[] = '# 由 install.php 生成于 ' . gmdate('Y-m-d H:i:s') . ' UTC，请勿提交到 Git';
    $lines[] = 'APP_ENV=production';
    $lines[] = 'APP_URL=' . install_env_quote($cfg['app_url']);
    $lines[] = 'APP_ENCRYPTION_KEY=' . $encryptionKey;
    $lines[] = 'APP_TIMEZONE=UTC';
    $lines[] = '';
    $lines[] = 'DB_HOST=' . install_env_quote($cfg['db_host']);
    $lines[] = 'DB_PORT=' . (int) $cfg['db_port'];
    $lines[] = 'DB_NAME=' . install_env_quote($cfg['db_name']);
    $lines[] = 'DB_USER=' . install_env_quote($cfg['db_user']);
    $lines[] = 'DB_PASS=' . install_env_quote($cfg['db_pass']);
    $lines[] = '';
    $lines[] = 'SESSION_NAME=ai_owner_session';
    $lines[] = 'SESSION_LIFETIME=604800';
    $lines[] = '';
    $lines[] = 'RP_ID=' . install_env_quote($cfg['rp_id']);
    $lines[] = 'RP_NAME=' . install_env_quote($cfg['rp_name']);
    $lines[] = 'TRUSTED_ORIGINS=' . install_env_quote($cfg['trusted_origins']);
    return implode("\n", $lines) . "\n";
}

/** 环境检查项；required=false 的项失败不阻断安装 */
function install_checks()
{
    global $INSTALL_ROOT, $INSTALL_STORAGE, $INSTALL_ENV, $INSTALL_MIGRATION;
    $checks = [];
    $add = function ($label, $ok, $required, $detail = '') use (&$checks) {
        $checks[] = [
            'label' => $label,
            'ok' => (bool) $ok,
            'required' => (bool) $required,
            'detail' => (string) $detail,
        ];
    };

    $add('PHP 版本 ≥ 8.1', version_compare(PHP_VERSION, '8.1.0', '>='), true, '当前 ' . PHP_VERSION);

    $extensions = [
        'pdo_mysql' => 'PDO MySQL',
        'curl' => 'cURL',
        'mbstring' => 'mbstring',
        'openssl' => 'OpenSSL',
        'sodium' => 'Sodium',
        'json' => 'JSON',
    ];
    foreach ($extensions as $ext => $name) {
        $loaded = extension_loaded($ext);
        $add('PHP 扩展 ' . $name, $loaded, true, $loaded ? '已启用' : '未启用');
    }

    $argon = defined('PASSWORD_ARGON2ID') && function_exists('password_hash');
    $add('Argon2id 密码哈希', $argon, true, $argon ? '可用' : '需要 PHP 的 libargon2 支持');

    $vendor = is_file($INSTALL_ROOT . '/vendor/autoload.php');
    $add('vendor/autoload.php', $vendor, true, $vendor ? '已上传依赖' : '请上传 vendor 目录或在服务器执行 composer install');

    $migration = is_readable($INSTALL_MIGRATION);
    $add('migrations/001_init.sql', $migration, true, $migration ? '可读' : '找不到迁移文件');

    $envExists = is_file($INSTALL_ENV);
    $add('.env 可写入', !$envExists && is_writable($INSTALL_ROOT), true,
        $envExists ? '.env 已存在，安装向导将保持锁定' : (is_writable($INSTALL_ROOT) ? '项目根目录可写' : '项目根目录不可写，请检查属主与权限'));

    $storageWritable = is_dir($INSTALL_STORAGE) && is_writable($INSTALL_STORAGE);
    $add('storage/ 可写', $storageWritable, true, $storageWritable ? '可写' : '请给 web 用户 storage 写权限（chmod -R 775 storage）');

    foreach (['logs', 'sessions'] as $sub) {
        $dir = $INSTALL_STORAGE . '/' . $sub;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $ok = is_dir($dir) && is_writable($dir);
        $add('storage/' . $sub . ' 可写', $ok, true, $ok ? '可写' : '不可写');
    }

    $procOpen = function_exists('proc_open');
    $add('在线更新（proc_open，可选）', $procOpen, false,
        $procOpen ? '可用（还需服务器安装 git 与 bash）' : '已禁用，不影响安装；之后可在服务器手动执行 bash bin/update.sh');

    return $checks;
}

function install_checks_pass(array $checks)
{
    foreach ($checks as $check) {
        if ($check['required'] && !$check['ok']) {
            return false;
        }
    }
    return true;
}

/**
 * 校验并归一化站点/数据库配置。
 * @return array{ok:bool,errors:array,warnings:array,config:array}
 */
function install_build_config(array $input)
{
    $errors = [];
    $warnings = [];

    $appUrl = rtrim(trim((string) ($input['app_url'] ?? '')), '/');
    $origin = '';
    $host = '';
    $scheme = '';
    if ($appUrl === '') {
        $errors[] = '站点地址 APP_URL 不能为空';
    } elseif (!preg_match('#^https?://#i', $appUrl)) {
        $errors[] = 'APP_URL 必须以 http:// 或 https:// 开头';
    } else {
        $parts = parse_url($appUrl);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            $errors[] = 'APP_URL 格式不正确';
        } else {
            $scheme = strtolower($parts['scheme']);
            $host = strtolower($parts['host']);
            if (!empty($parts['path']) && $parts['path'] !== '/') {
                // 允许子目录部署，例如 https://example.com/share
                $normPath = '/' . trim((string) $parts['path'], '/');
                if (strpos($normPath, '..') !== false) {
                    $errors[] = 'APP_URL 的子目录路径不能包含 ..';
                }
            }
            if (!empty($parts['query']) || !empty($parts['fragment'])) {
                $errors[] = 'APP_URL 不能包含查询参数或锚点';
            }
            $port = isset($parts['port']) ? (int) $parts['port'] : 0;
            $isDefaultPort = $port === 0 || ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
            $origin = $scheme . '://' . $host . ($isDefaultPort ? '' : ':' . $port);
        }
    }

    if ($scheme === 'http' && $host !== '' && !in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        $warnings[] = '当前 APP_URL 为 http，公网环境下通行密钥不可用，只能使用密码登录；建议使用 HTTPS。';
    }
    if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) && !in_array($host, ['127.0.0.1', '::1'], true)) {
        $warnings[] = '使用 IP 地址时通行密钥通常不可用；建议绑定域名。';
    }

    $rpId = strtolower(trim((string) ($input['rp_id'] ?? '')));
    if ($rpId === '') {
        $rpId = $host;
    }
    if ($rpId === '') {
        $errors[] = 'RP_ID 不能为空';
    } elseif (strpos($rpId, '://') !== false || strpos($rpId, '/') !== false || strpos($rpId, ':') !== false) {
        $errors[] = 'RP_ID 必须是裸域名（不带协议、端口或路径）';
    } elseif ($host !== '' && $rpId !== $host) {
        $errors[] = 'RP_ID 必须与 APP_URL 的域名一致（' . $host . '）';
    }

    $rpName = trim((string) ($input['rp_name'] ?? ''));
    if ($rpName === '') {
        $rpName = '私人助手';
    }

    $originsRaw = trim((string) ($input['trusted_origins'] ?? ''));
    $origins = [];
    if ($originsRaw !== '') {
        foreach (explode(',', $originsRaw) as $item) {
            $item = rtrim(trim($item), '/');
            if ($item === '') {
                continue;
            }
            if (!preg_match('#^https?://[^/]+$#i', $item)) {
                $errors[] = 'TRUSTED_ORIGINS 中的来源格式不正确：' . $item;
                continue;
            }
            $origins[] = $item;
        }
    }
    if ($origin !== '' && !in_array($origin, $origins, true)) {
        array_unshift($origins, $origin);
    }
    $origins = array_values(array_unique($origins));

    $dbHost = trim((string) ($input['db_host'] ?? '127.0.0.1'));
    if ($dbHost === '') {
        $dbHost = '127.0.0.1';
    }
    $dbPort = (int) ($input['db_port'] ?? 3306);
    if ($dbPort < 1 || $dbPort > 65535) {
        $errors[] = '数据库端口必须在 1-65535 之间';
        $dbPort = 3306;
    }
    $dbName = trim((string) ($input['db_name'] ?? ''));
    if ($dbName === '') {
        $errors[] = '数据库名不能为空';
    } elseif (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $dbName)) {
        $errors[] = '数据库名只能包含字母、数字、下划线与中划线';
    }
    $dbUser = trim((string) ($input['db_user'] ?? ''));
    if ($dbUser === '') {
        $errors[] = '数据库用户名不能为空';
    }
    $dbPass = (string) ($input['db_pass'] ?? '');
    if (strpbrk($dbPass, "\r\n") !== false) {
        $errors[] = '数据库密码不能包含换行';
    }
    $createDb = !empty($input['create_db']);

    return [
        'ok' => !$errors,
        'errors' => $errors,
        'warnings' => $warnings,
        'config' => [
            'app_url' => $appUrl,
            'origin' => $origin,
            'rp_id' => $rpId,
            'rp_name' => $rpName,
            'trusted_origins' => implode(',', $origins),
            'db_host' => $dbHost,
            'db_port' => $dbPort,
            'db_name' => $dbName,
            'db_user' => $dbUser,
            'db_pass' => $dbPass,
            'create_db' => $createDb,
        ],
    ];
}

function install_pdo(array $cfg, $withDatabase = true)
{
    $dsn = 'mysql:host=' . $cfg['db_host'] . ';port=' . (int) $cfg['db_port']
        . ($withDatabase ? ';dbname=' . $cfg['db_name'] : '')
        . ';charset=utf8mb4';
    return new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+00:00'",
    ]);
}

/** 创建数据库（如果勾选了自动创建）并测试最终连接 */
function install_test_database(array &$cfg)
{
    $server = install_pdo($cfg, false);
    $stmt = $server->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
    $stmt->execute([$cfg['db_name']]);
    $exists = (bool) $stmt->fetchColumn();
    if (!$exists) {
        if (empty($cfg['create_db'])) {
            throw new RuntimeException('数据库 `' . $cfg['db_name'] . '` 不存在，请先创建，或勾选「自动创建数据库」');
        }
        $quoted = '`' . str_replace('`', '``', $cfg['db_name']) . '`';
        $server->exec('CREATE DATABASE IF NOT EXISTS ' . $quoted . ' DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }
    $pdo = install_pdo($cfg, true);
    $pdo->query('SELECT 1');
    return $pdo;
}

function install_require_password_lib()
{
    global $INSTALL_ROOT;
    require_once $INSTALL_ROOT . '/src/Auth/AuthException.php';
    require_once $INSTALL_ROOT . '/src/Auth/PasswordAuth.php';
}

// =====================================================================
// 页面渲染
// =====================================================================

function install_head($title, $step = null)
{
    $steps = [1 => '环境检查', 2 => '站点与数据库', 3 => '管理员密码', 4 => '执行安装'];
    ?>
<!doctype html>
<html lang="zh-CN" data-preset="ink" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= install_h($title) ?> · 安装向导</title>
<link rel="stylesheet" href="<?= install_h(install_url('/assets/app.css')) ?>">
<style>
.install-wrap { max-width: 760px; margin: 0 auto; padding: 32px 20px 60px; }
.install-head { display: flex; align-items: baseline; gap: 10px; margin-bottom: 6px; }
.install-head h1 { font-size: 20px; font-weight: 600; margin: 0; }
.install-head .ver { font-size: 12px; color: var(--fg-muted); }
.install-steps { display: flex; gap: 8px; margin: 16px 0 22px; flex-wrap: wrap; }
.install-steps span { padding: 4px 10px; border-radius: 999px; font-size: 12.5px; border: 1px solid var(--border); color: var(--fg-muted); }
.install-steps span.active { background: var(--accent); border-color: var(--accent); color: var(--accent-fg); }
.install-steps span.done { background: var(--accent-soft); color: var(--fg); }
.check-row { display: flex; justify-content: space-between; gap: 12px; padding: 9px 0; border-bottom: 1px solid var(--border); font-size: 13.5px; }
.check-row:last-child { border-bottom: none; }
.check-row .name { flex: 1; }
.check-row .detail { color: var(--fg-muted); font-size: 12px; margin-top: 2px; }
.check-ok { color: var(--success); white-space: nowrap; }
.check-fail { color: var(--danger); white-space: nowrap; }
.check-warn { color: var(--fg-muted); white-space: nowrap; }
.summary-table { width: 100%; border-collapse: collapse; font-size: 13.5px; }
.summary-table td { padding: 7px 0; border-bottom: 1px solid var(--border); vertical-align: top; }
.summary-table tr:last-child td { border-bottom: none; }
.summary-table td:first-child { width: 150px; color: var(--fg-muted); }
.install-footer { margin-top: 24px; text-align: center; font-size: 12px; color: var(--fg-muted); }
</style>
</head>
<body>
<div class="install-wrap">
  <div class="install-head">
    <h1><?= install_h($title) ?></h1>
    <span class="ver">私人 AI 聊天站 · 安装向导</span>
  </div>
  <?php if ($step !== null): ?>
  <div class="install-steps">
    <?php foreach ($steps as $n => $label): ?>
      <?php
      $cls = '';
      if ($step === 'done' || $n < $step) {
          $cls = 'done';
      } elseif ($n === $step) {
          $cls = 'active';
      }
      ?>
      <span class="<?= $cls ?>"><?= $n ?>. <?= install_h($label) ?></span>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
<?php
}

function install_footer()
{
    ?>
  <div class="install-footer">安装向导仅在首次部署时可用，完成后会自动锁定。</div>
</div>
</body>
</html>
<?php
}

function install_render_errors(array $errors)
{
    if (!$errors) {
        return;
    }
    echo '<div class="flash error"><strong>请修正以下问题：</strong><ul style="margin:6px 0 0;padding-left:18px">';
    foreach ($errors as $error) {
        echo '<li>' . install_h($error) . '</li>';
    }
    echo '</ul></div>';
}

function install_render_locked()
{
    global $INSTALL_LOCK, $INSTALL_ENV;
    install_head('安装已锁定', null);
    ?>
    <div class="card">
      <h2>安装向导已锁定</h2>
      <?php if (is_file($INSTALL_LOCK)): ?>
        <p class="hint">检测到 <code>storage/install.lock</code>，系统已完成安装。为安全起见，安装向导不再可用。</p>
      <?php else: ?>
        <p class="hint">检测到已有 <code>.env</code> 配置文件，系统视为已完成配置，安装向导已锁定。</p>
        <p class="hint">如确需重新安装，请先备份数据库与 <code>.env</code>，然后删除 <code>.env</code> 与 <code>storage/install.lock</code> 后再访问本页。</p>
      <?php endif; ?>
      <div class="card-actions">
        <a class="btn btn-primary" href="<?= install_h(install_route_url('/login')) ?>">前往登录</a>
      </div>
    </div>
    <?php
    install_footer();
}

function install_render_step1(array $errors)
{
    $checks = install_checks();
    $pass = install_checks_pass($checks);
    install_head('环境检查', 1);
    install_render_errors($errors);
    ?>
    <div class="card">
      <h2>运行环境</h2>
      <?php foreach ($checks as $check): ?>
        <div class="check-row">
          <div class="name">
            <?= install_h($check['label']) ?>
            <?php if ($check['detail'] !== ''): ?><div class="detail"><?= install_h($check['detail']) ?></div><?php endif; ?>
          </div>
          <div>
            <?php if ($check['ok']): ?>
              <span class="check-ok">通过</span>
            <?php elseif ($check['required']): ?>
              <span class="check-fail">未通过（必填）</span>
            <?php else: ?>
              <span class="check-warn">未启用（可选）</span>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
      <?php if (!$pass): ?>
        <p class="hint" style="margin-top:14px">存在未通过的必填项，请修复后刷新本页重新检测。</p>
      <?php endif; ?>
    </div>
    <div class="card">
      <form method="post" action="">
        <input type="hidden" name="_csrf" value="<?= install_h($_SESSION['install_token']) ?>">
        <input type="hidden" name="step" value="1">
        <div class="card-actions" style="margin-top:0">
          <button class="btn btn-primary" type="submit" <?= $pass ? '' : 'disabled' ?>>下一步：站点与数据库</button>
          <a class="btn" href="<?= install_h(install_base_url()) . '?step=1' ?>">重新检测</a>
        </div>
      </form>
    </div>
    <?php
    install_footer();
}

function install_render_step2(array $errors, array $warnings, array $form, $hasSavedPass)
{
    install_head('站点与数据库', 2);
    install_render_errors($errors);
    if ($warnings) {
        echo '<div class="flash"><strong>提示：</strong><ul style="margin:6px 0 0;padding-left:18px">';
        foreach ($warnings as $w) {
            echo '<li>' . install_h($w) . '</li>';
        }
        echo '</ul></div>';
    }
    ?>
    <div class="card">
      <h2>站点信息</h2>
      <form method="post" action="">
        <input type="hidden" name="_csrf" value="<?= install_h($_SESSION['install_token']) ?>">
        <input type="hidden" name="step" value="2">
        <div class="field">
          <label for="app_url">站点地址 APP_URL</label>
          <input class="input" id="app_url" name="app_url" type="url" required
                 placeholder="https://chat.example.com" value="<?= install_h($form['app_url']) ?>">
          <p class="hint">最终访问地址，可带子目录（例如 https://example.com/share）；通行密钥的 origin 白名单只取协议与域名。</p>
        </div>
        <div class="row">
          <div class="field">
            <label for="rp_name">站点名称 RP_NAME</label>
            <input class="input" id="rp_name" name="rp_name" value="<?= install_h($form['rp_name']) ?>">
          </div>
          <div class="field">
            <label for="rp_id">RP_ID（裸域名）</label>
            <input class="input" id="rp_id" name="rp_id" placeholder="chat.example.com" value="<?= install_h($form['rp_id']) ?>">
            <p class="hint">必须与 APP_URL 的域名一致；localhost 例外。</p>
          </div>
        </div>
        <div class="field">
          <label for="trusted_origins">TRUSTED_ORIGINS（逗号分隔，可留空）</label>
          <input class="input" id="trusted_origins" name="trusted_origins"
                 value="<?= install_h($form['trusted_origins']) ?>">
          <p class="hint">留空时自动使用 APP_URL 的 origin；多个来源用英文逗号分隔。</p>
        </div>

        <h2 style="margin-top:22px">数据库</h2>
        <div class="row">
          <div class="field">
            <label for="db_host">DB_HOST</label>
            <input class="input" id="db_host" name="db_host" value="<?= install_h($form['db_host']) ?>">
          </div>
          <div class="field" style="max-width:140px">
            <label for="db_port">端口</label>
            <input class="input" id="db_port" name="db_port" type="number" min="1" max="65535" value="<?= install_h($form['db_port']) ?>">
          </div>
        </div>
        <div class="row">
          <div class="field">
            <label for="db_name">库名</label>
            <input class="input" id="db_name" name="db_name" required value="<?= install_h($form['db_name']) ?>">
          </div>
          <div class="field">
            <label for="db_user">用户名</label>
            <input class="input" id="db_user" name="db_user" required value="<?= install_h($form['db_user']) ?>">
          </div>
        </div>
        <div class="field">
          <label for="db_pass">密码</label>
          <input class="input" id="db_pass" name="db_pass" type="password" autocomplete="new-password"
                 placeholder="<?= $hasSavedPass ? '已保存，留空则保持不变' : '数据库密码（可留空）' ?>">
          <p class="hint">密码只保存在服务端 session，不会输出到页面。</p>
        </div>
        <label class="hint" style="display:flex;align-items:center;gap:6px">
          <input type="checkbox" name="create_db" value="1" <?= !empty($form['create_db']) ? 'checked' : '' ?>>
          数据库不存在时自动创建（需要账号有 CREATE 权限）
        </label>

        <div class="card-actions">
          <button class="btn btn-primary" type="submit">测试连接并继续</button>
          <a class="btn" href="<?= install_h(install_base_url()) . '?step=1' ?>">上一步</a>
        </div>
      </form>
    </div>
    <?php
    install_footer();
}

function install_render_step3(array $errors)
{
    $cfg = isset($_SESSION['install_config']) && is_array($_SESSION['install_config']) ? $_SESSION['install_config'] : [];
    install_head('管理员密码', 3);
    install_render_errors($errors);
    ?>
    <div class="card">
      <h2>设置主人密码</h2>
      <p class="hint" style="margin-bottom:14px">
        这是全站唯一的登录凭证（也可稍后在设置中绑定通行密钥），没有账号名、没有注册入口。
      </p>
      <table class="summary-table" style="margin-bottom:18px">
        <tr><td>站点地址</td><td><?= install_h($cfg['app_url'] ?? '') ?></td></tr>
        <tr><td>RP_ID</td><td><?= install_h($cfg['rp_id'] ?? '') ?></td></tr>
        <tr><td>数据库</td><td><?= install_h(($cfg['db_host'] ?? '') . ':' . ($cfg['db_port'] ?? '') . ' / ' . ($cfg['db_name'] ?? '')) ?></td></tr>
      </table>
      <form method="post" action="">
        <input type="hidden" name="_csrf" value="<?= install_h($_SESSION['install_token']) ?>">
        <input type="hidden" name="step" value="3">
        <div class="field">
          <label for="password">密码</label>
          <input class="input" id="password" name="password" type="password" required autofocus autocomplete="new-password">
          <div class="strength"><i id="strength-bar"></i></div>
          <p class="hint" id="strength-text">建议混合大小写、数字与符号，但不强制。</p>
        </div>
        <div class="field">
          <label for="password_confirm">再次输入</label>
          <input class="input" id="password_confirm" name="password_confirm" type="password" required autocomplete="new-password">
        </div>
        <div class="card-actions">
          <button class="btn btn-primary" type="submit">保存密码并继续</button>
          <a class="btn" href="<?= install_h(install_base_url()) . '?step=2' ?>">上一步</a>
        </div>
      </form>
    </div>
    <script>
    (function () {
      var input = document.getElementById('password');
      var bar = document.getElementById('strength-bar');
      var text = document.getElementById('strength-text');
      if (!input) { return; }
      input.addEventListener('input', function () {
        var v = input.value, score = 0;
        if (v.length >= 8) { score++; }
        if (/[a-z]/.test(v) && /[A-Z]/.test(v)) { score++; }
        if (/[0-9]/.test(v)) { score++; }
        if (/[^A-Za-z0-9]/.test(v)) { score++; }
        bar.style.width = Math.min(100, score * 25) + '%';
        var labels = ['太短', '弱', '一般', '不错', '很强'];
        text.textContent = '强度：' + labels[Math.max(0, score)] + '（建议混合大小写、数字与符号，但不强制）';
      });
    })();
    </script>
    <?php
    install_footer();
}

function install_render_step4(array $errors)
{
    $cfg = isset($_SESSION['install_config']) && is_array($_SESSION['install_config']) ? $_SESSION['install_config'] : [];
    $warnings = isset($_SESSION['install_warnings']) && is_array($_SESSION['install_warnings']) ? $_SESSION['install_warnings'] : [];
    install_head('执行安装', 4);
    install_render_errors($errors);
    if ($warnings) {
        echo '<div class="flash"><strong>提示：</strong><ul style="margin:6px 0 0;padding-left:18px">';
        foreach ($warnings as $w) {
            echo '<li>' . install_h($w) . '</li>';
        }
        echo '</ul></div>';
    }
    ?>
    <div class="card">
      <h2>确认配置</h2>
      <table class="summary-table">
        <tr><td>站点地址</td><td><?= install_h($cfg['app_url'] ?? '') ?></td></tr>
        <tr><td>通行密钥 RP_ID</td><td><?= install_h($cfg['rp_id'] ?? '') ?></td></tr>
        <tr><td>站点名称</td><td><?= install_h($cfg['rp_name'] ?? '') ?></td></tr>
        <tr><td>允许的 origin</td><td><?= install_h($cfg['trusted_origins'] ?? '') ?></td></tr>
        <tr><td>数据库</td><td><?= install_h(($cfg['db_host'] ?? '') . ':' . ($cfg['db_port'] ?? '') . ' / ' . ($cfg['db_name'] ?? '')) ?>（用户 <?= install_h($cfg['db_user'] ?? '') ?>）</td></tr>
        <tr><td>管理员密码</td><td>已设置（Argon2id 哈希）</td></tr>
        <tr><td>加密密钥</td><td>已生成（32 字节随机密钥）</td></tr>
      </table>
      <p class="hint" style="margin-top:14px">
        点击「开始安装」后将依次：执行数据库迁移 → 写入管理员密码与默认 system prompt → 生成 <code>.env</code> → 写入 <code>storage/install.lock</code>。
        已有的 <code>.env</code> 不会被覆盖（本页会锁定）。
      </p>
      <form method="post" action="">
        <input type="hidden" name="_csrf" value="<?= install_h($_SESSION['install_token']) ?>">
        <input type="hidden" name="step" value="4">
        <div class="card-actions">
          <button class="btn btn-primary" type="submit">开始安装</button>
          <a class="btn" href="<?= install_h(install_base_url()) . '?step=3' ?>">上一步</a>
        </div>
      </form>
    </div>
    <?php
    install_footer();
}

function install_render_done(array $result)
{
    $appUrl = isset($result['app_url']) ? (string) $result['app_url'] : '';
    $ngram = !empty($result['ngram']);
    install_head('安装完成', 'done');
    ?>
    <div class="card">
      <h2>安装完成</h2>
      <div class="flash success" style="margin-bottom:16px">系统已完成初始化，管理员密码、数据库与 <code>.env</code> 均已就绪。</div>
      <table class="summary-table" style="margin-bottom:16px">
        <tr><td>站点地址</td><td><?= install_h($appUrl) ?></td></tr>
        <tr><td>中文全文检索</td><td>
          <?php if ($ngram): ?>
            ngram 已启用
          <?php else: ?>
            当前 MySQL 未启用 ngram，已自动降级为 LIKE 检索（建议配置 <code>ngram_token_size=2</code> 后重新建表）
          <?php endif; ?>
        </td></tr>
        <tr><td>安装锁</td><td><code>storage/install.lock</code> 已生成，安装向导已永久锁定</td></tr>
      </table>
      <?php if (!empty($result['warnings']) && is_array($result['warnings'])): ?>
        <div class="flash"><strong>提示：</strong>
          <ul style="margin:6px 0 0;padding-left:18px">
            <?php foreach ($result['warnings'] as $w): ?><li><?= install_h($w) ?></li><?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>
      <p class="hint" style="margin-bottom:16px">
        下一步：登录后到「设置 → API」填写 Base URL 与 API Key，再到「模型」页添加模型或从 <code>/v1/models</code> 导入。<br>
        出于安全考虑，建议安装完成后删除 <code>install.php</code>（或上传覆盖时不要包含它）。
      </p>
      <div class="card-actions">
        <a class="btn btn-primary" href="<?= install_h(install_route_url('/login')) ?>">前往登录</a>
        <a class="btn" href="<?= install_h(install_route_url('/admin/settings')) ?>">设置（登录后）</a>
      </div>
    </div>
    <?php
    install_footer();
}

// =====================================================================
// 安装执行
// =====================================================================

/**
 * @return array{ok:bool,errors:array,result:array}
 */
function install_perform()
{
    global $INSTALL_ROOT, $INSTALL_ENV, $INSTALL_LOCK, $INSTALL_MIGRATION;

    $errors = [];
    if (empty($_SESSION['install_config']) || empty($_SESSION['install_password_hash']) || empty($_SESSION['install_encryption_key'])) {
        return ['ok' => false, 'errors' => ['安装会话已失效，请从第 1 步重新开始。'], 'result' => []];
    }
    $cfg = $_SESSION['install_config'];
    $passwordHash = $_SESSION['install_password_hash'];
    $encryptionKey = $_SESSION['install_encryption_key'];

    try {
        $pdo = install_pdo($cfg, true);

        // 1. 执行迁移（ngram 不可用时自动降级）
        $sql = @file_get_contents($INSTALL_MIGRATION);
        if ($sql === false) {
            throw new RuntimeException('无法读取 migrations/001_init.sql');
        }
        $ngram = true;
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'ngram') !== false) {
                $ngram = false;
                $pdo->exec(str_replace(' WITH PARSER ngram', '', $sql));
            } else {
                throw $e;
            }
        }
        try {
            $row = $pdo->query('SHOW CREATE TABLE `memories`')->fetch(PDO::FETCH_NUM);
            $ddl = is_array($row) && isset($row[1]) ? (string) $row[1] : '';
            if ($ddl !== '' && stripos($ddl, 'ngram') === false) {
                $ngram = false;
            }
        } catch (Throwable $e) {
            // 检测失败不影响安装，按之前的判断
        }

        // 2. 写入管理员密码与默认 system prompt
        install_require_password_lib();
        $prompt = \App\Auth\PasswordAuth::defaultSystemPrompt();
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $pdo->query('SELECT id FROM owner WHERE id = 1');
        if ($stmt->fetchColumn()) {
            $update = $pdo->prepare('UPDATE owner SET password_hash = ?, password_updated_at = ?, updated_at = ? WHERE id = 1');
            $update->execute([$passwordHash, $now, $now]);
        } else {
            $insert = $pdo->prepare('INSERT INTO owner (id, password_hash, password_updated_at, created_at, updated_at) VALUES (1, ?, ?, ?, ?)');
            $insert->execute([$passwordHash, $now, $now, $now]);
        }
        $settings = $pdo->prepare('INSERT IGNORE INTO settings (id, system_prompt, updated_at) VALUES (1, ?, ?)');
        $settings->execute([$prompt, $now]);
        // 把安装时填写的站点名称写入 settings（旧库无该列时忽略，由 ModelRepo 自动补列后回退 RP_NAME）
        try {
            $site = $pdo->prepare("UPDATE settings SET site_name = ? WHERE id = 1 AND (site_name = '' OR site_name IS NULL)");
            $site->execute([$cfg['rp_name']]);
        } catch (Throwable $e) {
            // ignore
        }

        // 3. 写入 .env（先写临时文件再原子重命名）
        $envContent = install_build_env($cfg, $encryptionKey);
        $tmp = $INSTALL_ROOT . '/.env.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $envContent, LOCK_EX) === false) {
            throw new RuntimeException('无法写入 .env，请检查项目根目录权限');
        }
        @chmod($tmp, 0640);
        if (!@rename($tmp, $INSTALL_ENV)) {
            @unlink($tmp);
            throw new RuntimeException('无法保存 .env，请检查项目根目录权限');
        }
        @chmod($INSTALL_ENV, 0640);

        // 4. 写入安装锁
        if (!is_dir(dirname($INSTALL_LOCK))) {
            @mkdir(dirname($INSTALL_LOCK), 0775, true);
        }
        $lockData = json_encode([
            'installed_at' => gmdate('c'),
            'app_url' => $cfg['app_url'],
            'db_name' => $cfg['db_name'],
            'ngram' => $ngram,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (@file_put_contents($INSTALL_LOCK, $lockData, LOCK_EX) === false) {
            @unlink($INSTALL_ENV); // 回滚 .env，允许修复权限后重试
            throw new RuntimeException('无法写入 storage/install.lock，请检查 storage 目录权限');
        }
        @chmod($INSTALL_LOCK, 0640);

        install_log('安装完成', ['app_url' => $cfg['app_url'], 'db_name' => $cfg['db_name'], 'ngram' => $ngram]);
        return [
            'ok' => true,
            'errors' => [],
            'result' => [
                'app_url' => $cfg['app_url'],
                'ngram' => $ngram,
                'db_name' => $cfg['db_name'],
                'warnings' => isset($_SESSION['install_warnings']) && is_array($_SESSION['install_warnings']) ? $_SESSION['install_warnings'] : [],
            ],
        ];
    } catch (Throwable $e) {
        install_log('安装失败：' . $e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
        return ['ok' => false, 'errors' => ['安装失败：' . $e->getMessage()], 'result' => []];
    }
}

// =====================================================================
// 主流程
// =====================================================================

if (empty($_SESSION['install_token'])) {
    $_SESSION['install_token'] = bin2hex(random_bytes(32));
}
$installCsrf = $_SESSION['install_token'];
$installBase = install_base_url();

// 完成页（需要先处理，因为此时锁文件已存在）
$requestedStep = isset($_GET['step']) ? (string) $_GET['step'] : '';
if ($requestedStep === 'done') {
    if (!empty($_SESSION['install_done'])) {
        $result = isset($_SESSION['install_result']) && is_array($_SESSION['install_result']) ? $_SESSION['install_result'] : [];
        unset($_SESSION['install_done'], $_SESSION['install_result'], $_SESSION['install_step'], $_SESSION['install_config'], $_SESSION['install_warnings'], $_SESSION['install_draft']);
        install_render_done($result);
        exit;
    }
    http_response_code(403);
    install_render_locked();
    exit;
}

if (install_is_installed()) {
    http_response_code(403);
    install_render_locked();
    exit;
}

$isPost = (isset($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'POST');
$postedStep = $isPost ? (int) ($_POST['step'] ?? 0) : 0;
$errors = [];
$warnings = [];

// 所有 POST 必须带 CSRF
if ($isPost) {
    $token = isset($_POST['_csrf']) ? (string) $_POST['_csrf'] : '';
    if ($token === '' || !hash_equals($installCsrf, $token)) {
        http_response_code(419);
        install_head('页面已过期', null);
        echo '<div class="flash error">页面已过期，请返回重新操作。</div>';
        echo '<p><a class="btn" href="' . install_h($installBase) . '">返回安装向导</a></p>';
        install_footer();
        exit;
    }
}

$maxStep = isset($_SESSION['install_step']) ? (int) $_SESSION['install_step'] : 1;
if ($maxStep < 1) {
    $maxStep = 1;
}
if ($maxStep > 4) {
    $maxStep = 4;
}

// ---- 第 1 步：环境检查 ----
if ($isPost && $postedStep === 1) {
    if (install_checks_pass(install_checks())) {
        $_SESSION['install_step'] = max($maxStep, 2);
        install_redirect($installBase . '?step=2');
    }
    $errors[] = '环境检查未通过，请先修复标红的必填项。';
    install_render_step1($errors);
    exit;
}

// ---- 第 2 步：站点与数据库 ----
if ($isPost && $postedStep === 2) {
    $input = $_POST;
    $saved = isset($_SESSION['install_config']) && is_array($_SESSION['install_config']) ? $_SESSION['install_config'] : [];
    $draft = isset($_SESSION['install_draft']) && is_array($_SESSION['install_draft']) ? $_SESSION['install_draft'] : [];
    if (trim((string) ($input['db_pass'] ?? '')) === '') {
        // 密码框不回显；用户留空时沿用本次失败重试/已保存配置里的密码
        if (isset($saved['db_pass']) && $saved['db_pass'] !== '') {
            $input['db_pass'] = $saved['db_pass'];
        } elseif (isset($draft['db_pass']) && $draft['db_pass'] !== '') {
            $input['db_pass'] = $draft['db_pass'];
        }
    }
    $built = install_build_config($input);
    $warnings = $built['warnings'];
    if ($built['ok']) {
        try {
            $cfg = $built['config'];
            install_test_database($cfg);
            if (empty($_SESSION['install_encryption_key'])) {
                $_SESSION['install_encryption_key'] = base64_encode(random_bytes(32));
            }
            $_SESSION['install_config'] = $cfg;
            $_SESSION['install_warnings'] = $warnings;
            $_SESSION['install_step'] = max($maxStep, 3);
            unset($_SESSION['install_password_hash'], $_SESSION['install_draft']);
            install_redirect($installBase . '?step=3');
        } catch (Throwable $e) {
            install_log('数据库校验失败：' . $e->getMessage());
            $msg = $e->getMessage();
            $hint = '';
            if (stripos($msg, '1045') !== false || stripos($msg, 'Access denied') !== false) {
                $hint = '（数据库用户名或密码错误。请使用服务器实际的数据库账号与密码；虚拟主机/面板通常需要在面板中创建数据库与用户，不能使用无密码的 root）';
            }
            $errors[] = '数据库连接/创建失败：' . $msg . $hint;
        }
    } else {
        $errors = $built['errors'];
    }

    // 保存本次草稿（含密码，仅存服务端 session），失败重试时留空也能继续使用
    if (isset($built['config']) && is_array($built['config'])) {
        $_SESSION['install_draft'] = $built['config'];
    }
    $draftForForm = isset($built['config']) && is_array($built['config']) ? $built['config'] : [];

    $form = [
        'app_url' => (string) ($_POST['app_url'] ?? ''),
        'rp_name' => (string) ($_POST['rp_name'] ?? ''),
        'rp_id' => (string) ($_POST['rp_id'] ?? ''),
        'trusted_origins' => (string) ($_POST['trusted_origins'] ?? ''),
        'db_host' => (string) ($_POST['db_host'] ?? ''),
        'db_port' => (string) ($_POST['db_port'] ?? '3306'),
        'db_name' => (string) ($_POST['db_name'] ?? ''),
        'db_user' => (string) ($_POST['db_user'] ?? ''),
        'create_db' => !empty($_POST['create_db']),
        'db_pass' => '',
    ];
    $hasSavedPass = !empty($draftForForm['db_pass']);
    install_render_step2($errors, $warnings, $form, $hasSavedPass);
    exit;
}

// ---- 第 3 步：管理员密码 ----
if ($isPost && $postedStep === 3) {
    if (empty($_SESSION['install_config']) || !is_array($_SESSION['install_config'])) {
        $errors[] = '缺少站点与数据库配置，请先完成第 2 步。';
        $_SESSION['install_step'] = 1;
        install_render_step2($errors, [], [
            'app_url' => '', 'rp_name' => '私人助手', 'rp_id' => '', 'trusted_origins' => '',
            'db_host' => '127.0.0.1', 'db_port' => '3306', 'db_name' => '', 'db_user' => '', 'db_pass' => '', 'create_db' => true,
        ], false);
        exit;
    }
    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['password_confirm'] ?? '');
    if ($password === '') {
        $errors[] = '密码不能为空';
    }
    if ($password !== $confirm) {
        $errors[] = '两次输入的密码不一致';
    }
    if (!$errors) {
        install_require_password_lib();
        try {
            $hash = \App\Auth\PasswordAuth::hash($password);
            $_SESSION['install_password_hash'] = $hash;
            unset($_SESSION['install_done']);
            $_SESSION['install_step'] = max($maxStep, 4);
            install_redirect($installBase . '?step=4');
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }
    install_render_step3($errors);
    exit;
}

// ---- 第 4 步：执行安装 ----
if ($isPost && $postedStep === 4) {
    $attempt = install_perform();
    if ($attempt['ok']) {
        $_SESSION['install_done'] = true;
        $_SESSION['install_result'] = $attempt['result'];
        unset($_SESSION['install_password_hash'], $_SESSION['install_encryption_key'], $_SESSION['install_config'], $_SESSION['install_warnings'], $_SESSION['install_draft']);
        install_redirect($installBase . '?step=done');
    }
    $errors = $attempt['errors'];
    install_render_step4($errors);
    exit;
}

// ---- GET 渲染 ----
if (!$isPost) {
    $requested = isset($_GET['step']) ? (int) $_GET['step'] : $maxStep;
    if ($requested < 1 || $requested > $maxStep) {
        $requested = $maxStep;
    }
    if ($requested <= 1) {
        install_render_step1([]);
        exit;
    }
    if ($requested === 2) {
        $saved = isset($_SESSION['install_config']) && is_array($_SESSION['install_config']) ? $_SESSION['install_config'] : [];
        if (!$saved && isset($_SESSION['install_draft']) && is_array($_SESSION['install_draft'])) {
            $saved = $_SESSION['install_draft'];
        }
        $scheme = $installHttps ? 'https' : 'http';
        $hostHeader = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : 'localhost';
        $defaultUrl = $scheme . '://' . $hostHeader . install_base_path();
        $defaultHost = parse_url($defaultUrl, PHP_URL_HOST);
        $defaultHost = is_string($defaultHost) ? $defaultHost : 'localhost';
        $form = [
            'app_url' => $saved['app_url'] ?? $defaultUrl,
            'rp_name' => $saved['rp_name'] ?? '私人助手',
            'rp_id' => $saved['rp_id'] ?? $defaultHost,
            'trusted_origins' => $saved['trusted_origins'] ?? '',
            'db_host' => $saved['db_host'] ?? '127.0.0.1',
            'db_port' => $saved['db_port'] ?? 3306,
            'db_name' => $saved['db_name'] ?? 'ai_chat',
            'db_user' => $saved['db_user'] ?? 'ai_chat',
            'db_pass' => '',
            'create_db' => array_key_exists('create_db', $saved) ? (bool) $saved['create_db'] : true,
        ];
        $hasSavedPass = !empty($saved['db_pass']);
        install_render_step2([], [], $form, $hasSavedPass);
        exit;
    }
    if ($requested === 3) {
        install_render_step3([]);
        exit;
    }
    if ($requested === 4) {
        install_render_step4([]);
        exit;
    }
}

http_response_code(400);
install_head('请求无效', null);
echo '<div class="flash error">请求无效，请刷新页面重试。</div>';
echo '<p><a class="btn" href="' . install_h($installBase) . '">返回安装向导</a></p>';
install_footer();
