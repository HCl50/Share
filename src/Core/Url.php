<?php
/**
 * 子目录部署的 URL 助手。
 *
 * 站点没有独立域名、运行在子文件夹（如 https://example.com/share/）时，
 * 所有内部链接、表单、静态资源、JS 请求都必须带上前缀 /share。
 * 前缀优先取 APP_URL 的路径部分（install.php 会按当前子目录自动填好），
 * 未配置时再根据入口脚本位置推断。
 */

namespace App\Core;

class Url
{
    /** @var string|null */
    private static $base = null;

    /** 应用所在的基础路径：根目录部署返回 ''，子目录部署返回 '/share' 这种形式 */
    public static function base()
    {
        if (self::$base !== null) {
            return self::$base;
        }

        $appUrl = Config::appUrl();
        if ($appUrl !== '') {
            $appPath = parse_url($appUrl, PHP_URL_PATH);
            if (is_string($appPath) && $appPath !== '' && $appPath !== '/') {
                return self::$base = rtrim($appPath, '/');
            }
        }

        // 回退：根据当前入口脚本目录推断（例如 /share/index.php → /share）
        $script = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '';
        $dir = str_replace('\\', '/', dirname($script));
        if ($dir === '/' || $dir === '.' || $dir === '') {
            return self::$base = '';
        }
        // 兼容旧版放在 public/ 下的情况
        if (substr($dir, -7) === '/public') {
            $dir = substr($dir, 0, -7);
        }
        return self::$base = rtrim($dir, '/');
    }

    public static function to($path = '/')
    {
        $base = self::base();
        $path = '/' . ltrim((string) $path, '/');
        if ($path === '/') {
            return $base === '' ? '/' : $base . '/';
        }
        return $base . $path;
    }

    public static function asset($path)
    {
        return self::to('/assets/' . ltrim((string) $path, '/'));
    }

    /** 当前请求路径（已剥离子目录前缀），供路由与 API 判断使用 */
    public static function currentPath()
    {
        $raw = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/';
        $path = parse_url($raw, PHP_URL_PATH);
        $path = '/' . trim((string) $path, '/');
        $base = self::base();
        if ($base !== '' && ($path === $base || strpos($path, $base . '/') === 0)) {
            $path = substr($path, strlen($base));
            $path = '/' . trim((string) $path, '/');
        }
        return $path;
    }
}
