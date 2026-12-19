<?php
/**
 * 命令行重置密码（唯一的找回通道）。
 * 仅 php_sapi_name() === 'cli' 可执行；必须能在服务器本地登录后运行。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not Found');
}

require dirname(__DIR__) . '/src/Core/bootstrap.php';

use App\Auth\OwnerAuth;
use App\Auth\PasswordAuth;
use App\Core\DB;

function hidden($prompt)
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

fwrite(STDOUT, "== 重置主人密码 ==\n\n");

if (!OwnerAuth::exists()) {
    fwrite(STDERR, "尚未初始化，请先运行 php bin/setup.php\n");
    exit(1);
}
if (!defined('PASSWORD_ARGON2ID')) {
    fwrite(STDERR, "当前 PHP 未启用 Argon2id（需要 libargon2 支持）。\n");
    exit(1);
}

$pw1 = hidden('新密码：');
if (mb_strlen($pw1) < PasswordAuth::MIN_LENGTH) {
    fwrite(STDERR, "密码长度不足 12 位，已取消。\n");
    exit(1);
}
$pw2 = hidden('再次输入：');
if ($pw1 !== $pw2) {
    fwrite(STDERR, "两次输入不一致，已取消。\n");
    exit(1);
}

try {
    PasswordAuth::setPassword($pw1);
    // 顺手清除失败计数，避免刚重置完还被锁 15 分钟
    DB::exec('DELETE FROM login_attempts');
    app_log('auth', '通过命令行重置了主人密码');
} catch (\Throwable $e) {
    fwrite(STDERR, "重置失败：" . $e->getMessage() . "\n");
    exit(1);
}

fwrite(STDOUT, "密码已重置，登录失败计数已清空。\n");
