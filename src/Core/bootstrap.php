<?php
/**
 * 应用引导：自动加载、配置、时区、错误处理。
 * 被根目录 index.php 与 bin/*.php 共同引用。
 */

use App\Core\Config;
use App\Core\Response;

// ---- 自动加载 -------------------------------------------------------
$root = dirname(__DIR__, 2);
if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
}
spl_autoload_register(function ($class) use ($root) {
    $prefix = 'App\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = $root . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// ---- 配置与运行环境 -------------------------------------------------
Config::load($root . '/.env');
date_default_timezone_set(Config::get('APP_TIMEZONE', 'UTC'));

$logDir = Config::logDir();
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
$storage = Config::storageDir();
foreach ([$storage . '/logs', $storage . '/sessions'] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
}

error_reporting(E_ALL);
ini_set('display_errors', '0');       // 绝不把堆栈吐给页面
ini_set('log_errors', '1');
ini_set('error_log', $logDir . '/php-error.log');

/**
 * 统一日志：按通道写 storage/logs/<channel>-YYYY-MM-DD.log
 * 只写文件，不返回给前端（面向主人的报错必须是人话）。
 */
function app_log($channel, $message, array $context = [])
{
    $dir = Config::logDir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $line = '[' . gmdate('Y-m-d H:i:s') . '] ' . $message;
    if ($context) {
        $line .= ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    @file_put_contents($dir . '/' . preg_replace('/[^a-z0-9_\-]/i', '_', $channel) . '-' . gmdate('Y-m-d') . '.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}

/** 模板中的转义简写 */
function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** 生成带子目录前缀的站内 URL（根目录部署时等价于原路径） */
function url($path = '/')
{
    return \App\Core\Url::to($path);
}

/** 生成带子目录前缀的静态资源 URL（assets/ 位于项目根目录） */
function asset($path)
{
    return \App\Core\Url::asset($path);
}

/** 入口脚本 URL（用于 GET 表单 action，配合隐藏字段 r 使用） */
function entry_url()
{
    return \App\Core\Url::entry();
}

/** 当前站点名称：优先 settings.site_name，否则回退安装时配置的 RP_NAME */
function site_name()
{
    try {
        return \App\Model\ModelRepo::siteName();
    } catch (\Throwable $e) {
        return \App\Core\Config::rpName() ?: '私人助手';
    }
}

function csrf_field()
{
    return \App\Core\CSRF::field();
}

/** 读取 JSON 请求体（PATCH / fetch 用） */
function json_input()
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/** 统一异常兜底：写日志 + 友好提示 */
set_exception_handler(function ($e) {
    app_log('app', '未捕获异常：' . $e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'trace' => $e->getTraceAsString(),
    ]);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, '错误：' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    Response::fatal('服务暂时不可用，请查看服务器日志');
});

set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    app_log('php', $message . ' @ ' . $file . ':' . $line);
    return true;
});
