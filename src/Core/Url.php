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

    /** 入口脚本地址（例如 /share/index.php 或 /index.php） */
    public static function entry()
    {
        return self::base() . '/index.php';
    }

    /**
     * 生成站内路由地址。
     *
     * 不使用伪静态/rewrite：统一走 index.php?r=/route，任何 Nginx/Apache
     * 只配置普通 PHP 解析即可工作；同时兼容旧的 /share/chat 这种伪静态地址。
     */
    public static function to($path = '/')
    {
        $path = (string) $path;
        $qpos = strpos($path, '?');
        $route = $qpos === false ? $path : substr($path, 0, $qpos);
        $query = $qpos === false ? '' : substr($path, $qpos + 1);
        if ($route === '') {
            $route = '/';
        }
        $route = '/' . ltrim($route, '/');
        $url = self::entry() . '?r=' . rawurlencode($route);
        if ($query !== '') {
            $url .= '&' . $query;
        }
        return $url;
    }

    /** 静态资源直接返回，不经过 index.php；追加文件修改时间禁用旧缓存 */
    public static function asset($path)
    {
        $path = ltrim((string) $path, '/');
        $url = self::base() . '/assets/' . $path;
        $file = dirname(__DIR__, 2) . '/assets/' . $path;
        if (is_file($file)) {
            $mtime = @filemtime($file);
            if ($mtime) {
                $version = (string) $mtime;
                $size = @filesize($file);
                if ($size) { $version .= '-' . $size; }
                $url .= '?v=' . $version;
            }
        }
        return $url;
    }

    /** 当前请求的路由路径（优先取 ?r=，其次兼容伪静态路径） */
    public static function currentPath()
    {
        if (isset($_GET['r']) && is_string($_GET['r']) && $_GET['r'] !== '') {
            $route = '/' . ltrim($_GET['r'], '/');
            return $route === '/index.php' ? '/' : $route;
        }

        $raw = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/';
        $path = parse_url($raw, PHP_URL_PATH);
        $path = '/' . trim((string) $path, '/');
        $base = self::base();
        if ($base !== '' && ($path === $base || strpos($path, $base . '/') === 0)) {
            $path = substr($path, strlen($base));
            $path = '/' . trim((string) $path, '/');
        }
        if ($path === '/index.php') {
            return '/';
        }
        return $path;
    }
}
