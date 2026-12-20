<?php
/**
 * 交互式初始化：建表 + 设置初始密码。
 * 只能在命令行运行（不是 Web 入口）。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not Found');
}

require dirname(__DIR__) . '/src/Core/bootstrap.php';

use App\Auth\OwnerAuth;
use App\Auth\PasswordAuth;
use App\Core\Config;
use App\Core\DB;

function ask($prompt)
{
    fwrite(STDOUT, $prompt);
    $line = fgets(STDIN);
    return $line === false ? '' : trim($line);
}

/** 隐藏回显读取密码；stty 不可用时退化为明文并提示 */
function askHidden($prompt)
{
    fwrite(STDOUT, $prompt);
    $isWindows = stripos(PHP_OS, 'WIN') === 0;
    if (!$isWindows) {
        @shell_exec('stty -echo 2>/dev/null');
    }
    $line = fgets(STDIN);
    if (!$isWindows) {
        @shell_exec('stty echo 2>/dev/null');
        fwrite(STDOUT, PHP_EOL);
    }
    return $line === false ? '' : trim($line);
}

fwrite(STDOUT, "== 私人 AI 聊天站 · 初始化 ==\n\n");

// 1. 扩展检查
$missing = [];
foreach (['pdo_mysql', 'curl', 'mbstring', 'openssl', 'sodium', 'json'] as $ext) {
    if (!extension_loaded($ext)) {
        $missing[] = $ext;
    }
}
if (!defined('PASSWORD_ARGON2ID')) {
    $missing[] = 'argon2id (libargon2)';
}
if ($missing) {
    fwrite(STDERR, "缺少 PHP 扩展：\n  - " . implode("\n  - ", $missing) . "\n请先安装后重试。\n");
    exit(1);
}

// 2. 数据库连接
$envFile = dirname(__DIR__) . '/.env';
if (!is_file($envFile)) {
    fwrite(STDERR, "未找到 .env 配置文件。\n");
    fwrite(STDERR, "推荐：配置好 Web 服务器后，在浏览器访问 /install（或 /install.php）使用安装向导。\n");
    fwrite(STDERR, "或：复制 .env.example 为 .env，填写 APP_URL / DB_* / APP_ENCRYPTION_KEY 后再运行本脚本。\n");
    exit(1);
}
try {
    DB::pdo();
    fwrite(STDOUT, "数据库连接成功：" . Config::db()['name'] . "\n");
} catch (\Throwable $e) {
    fwrite(STDERR, "数据库连接失败：" . $e->getMessage() . "\n");
    if (stripos($e->getMessage(), '1045') !== false || stripos($e->getMessage(), 'Access denied') !== false) {
        fwrite(STDERR, "请检查 .env 中的 DB_USER / DB_PASS / DB_HOST 是否正确；不要使用无密码的 root，\n");
        fwrite(STDERR, "虚拟主机或面板环境中通常需要单独创建数据库账号并授权。\n");
    } else {
        fwrite(STDERR, "请检查 .env 中的 DB_* 配置。\n");
    }
    exit(1);
}

// 3. 建表（已存在则跳过）
$migration = dirname(__DIR__) . '/migrations/001_init.sql';
if (!is_file($migration)) {
    fwrite(STDERR, "找不到 migrations/001_init.sql\n");
    exit(1);
}
$sql = file_get_contents($migration);
try {
    DB::pdo()->exec($sql);
    fwrite(STDOUT, "数据表已就绪（CREATE TABLE IF NOT EXISTS）。\n");
} catch (\Throwable $e) {
    // 托管型 MySQL / MariaDB 可能没有 ngram parser：去掉 WITH PARSER 重试，
    // 应用会自动探测并降级为 LIKE 检索（中文召回会下降，但不会报错）。
    if (stripos($e->getMessage(), 'ngram') !== false) {
        fwrite(STDOUT, "当前数据库不支持 ngram parser，正在降级建表（检索将使用 LIKE 方案）。\n");
        try {
            DB::pdo()->exec(str_replace(' WITH PARSER ngram', '', $sql));
            fwrite(STDOUT, "已用降级方案建表。\n");
        } catch (\Throwable $e2) {
            fwrite(STDERR, "执行迁移失败：" . $e2->getMessage() . "\n");
            exit(1);
        }
    } else {
        fwrite(STDERR, "执行迁移失败：" . $e->getMessage() . "\n");
        exit(1);
    }
}

// 4. 密码
$owner = OwnerAuth::owner();
if ($owner !== null && !empty($owner['password_hash'])) {
    fwrite(STDOUT, "\nowner 已存在，跳过密码设置。\n");
    fwrite(STDOUT, "如需重置密码，请执行：php bin/reset-password.php\n");
    exit(0);
}

fwrite(STDOUT, "\n请设置主人密码（至少 12 位，输入时不回显）：\n");
$pw1 = askHidden('密码：');
if (mb_strlen($pw1) < PasswordAuth::MIN_LENGTH) {
    fwrite(STDERR, "密码长度不足 12 位，已取消。\n");
    exit(1);
}
$pw2 = askHidden('再次输入：');
if ($pw1 !== $pw2) {
    fwrite(STDERR, "两次输入不一致，已取消。\n");
    exit(1);
}

try {
    PasswordAuth::setPassword($pw1);
} catch (\Throwable $e) {
    fwrite(STDERR, "保存密码失败：" . $e->getMessage() . "\n");
    exit(1);
}

fwrite(STDOUT, "\n完成。请用浏览器打开 " . Config::appUrl() . "/login 登录，\n");
fwrite(STDOUT, "然后到「设置 → API」填写 Base URL 与 API Key，并在「模型」页添加模型或从 /v1/models 导入。\n");
