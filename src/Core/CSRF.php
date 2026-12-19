<?php
/**
 * CSRF 防护。
 *
 * 所有非 GET/HEAD 请求（包括 SSE 的 POST）都必须带 token：
 *  - 普通表单：隐藏字段 _csrf；
 *  - fetch / XHR：请求头 X-CSRF-Token。
 * 采用 hash_equals 常量时间比较，失败直接 419。
 */

namespace App\Core;

class CSRF
{
    public static function token()
    {
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    public static function field()
    {
        return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8') . '">';
    }

    public static function check()
    {
        $token = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? $_SERVER['HTTP_X_CSRF_TOKEN'] : '';
        if ($token === '' && isset($_POST['_csrf'])) {
            $token = $_POST['_csrf'];
        }
        $expected = isset($_SESSION['_csrf']) ? $_SESSION['_csrf'] : '';
        return $expected !== '' && $token !== '' && hash_equals($expected, $token);
    }

    public static function enforce()
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        if (!self::check()) {
            Response::json(['error' => ['code' => 'csrf_failed', 'message' => '页面已过期，请刷新后重试']], 419);
            exit;
        }
    }
}
