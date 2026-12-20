<?php
/**
 * 响应的统一出口。
 *
 * 约定：业务错误 JSON 结构恒定 {"error":{"code","message"}}，
 * 前端只认这一种结构；HTML 页面错误则渲染可读文案，绝不吐 stack trace。
 */

namespace App\Core;

class Response
{
    public static function json($data, $status = 200)
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function error($message, $code = 'error', $status = 400)
    {
        self::json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    public static function redirect($path, $status = 302)
    {
        $path = (string) $path;
        // 站内路径统一转成 index.php?r=... 形式；已经生成过的站内地址或外部地址原样保留
        if ($path !== '' && $path[0] === '/' && strpos($path, '//') !== 0) {
            $base = Url::base();
            $entryPrefix = $base . '/index.php';
            if (strpos($path, $entryPrefix) !== 0) {
                if ($base !== '' && strpos($path, $base . '/') === 0) {
                    $path = substr($path, strlen($base));
                } elseif ($base !== '' && $path === $base) {
                    $path = '/';
                }
                $path = Url::to($path);
            }
        }
        if (!headers_sent()) {
            header('Location: ' . $path, true, $status);
        }
        exit;
    }

    public static function html($content, $status = 200)
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/html; charset=utf-8');
        }
        echo $content;
    }

    /** 无论前端要不要，输出一段可读的错误页 */
    public static function fatal($message, $status = 500)
    {
        if (self::wantsJson()) {
            self::error($message, 'server_error', $status);
            return;
        }
        self::html('<!doctype html><meta charset="utf-8"><title>出错了</title>'
            . '<div style="font:15px/1.6 -apple-system,\'PingFang SC\',sans-serif;max-width:560px;margin:15vh auto;padding:0 24px;color:#333">'
            . '<h1 style="font-size:18px;font-weight:600">出错了</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p><a href="' . htmlspecialchars(Url::to('/login'), ENT_QUOTES, 'UTF-8') . '" style="color:#555">返回登录</a></p></div>', $status);
    }

    public static function wantsJson()
    {
        $accept = isset($_SERVER['HTTP_ACCEPT']) ? $_SERVER['HTTP_ACCEPT'] : '';
        $path = Url::currentPath();
        return strpos($accept, 'application/json') !== false
            || strpos($path, '/admin/stats/data') !== false
            || strpos($path, '/auth/') === 0
            || strpos($path, '/sessions') === 0
            || strpos($path, '/chat/') === 0
            || strpos($path, '/messages/') === 0;
    }
}
