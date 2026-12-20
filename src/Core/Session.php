<?php
/**
 * 会话。
 *
 * 安全基线：
 *  - Cookie 为 HttpOnly + Secure + SameSite=Strict，前端脚本读不到，
 *    跨站请求不会携带（配合 CSRF Token 双保险）；
 *  - 登录成功后调用 regenerate()（session_regenerate_id(true)），防会话固定；
 *  - 空闲超时默认 7 天，避免长期不关浏览器导致身份永久有效。
 */

namespace App\Core;

class Session
{
    private static $started = false;

    public static function start()
    {
        if (self::$started || session_status() === PHP_SESSION_ACTIVE) {
            self::$started = true;
            return;
        }
        $lifetime = (int) Config::get('SESSION_LIFETIME', 604800);
        $base = Url::base();
        $params = [
            'lifetime' => $lifetime,
            'path' => $base === '' ? '/' : $base . '/',
            'domain' => '',
            'secure' => Config::isHttps(),
            'httponly' => true,
            'samesite' => 'Strict',
        ];
        session_name(Config::sessionName());
        session_set_cookie_params($params);
        ini_set('session.use_strict_mode', '1');
        session_start();
        self::$started = true;

        // 空闲超时
        $now = time();
        if (isset($_SESSION['_last_seen']) && ($now - (int) $_SESSION['_last_seen']) > $lifetime) {
            self::destroy();
            session_start();
            self::$started = true;
        }
        $_SESSION['_last_seen'] = $now;
    }

    public static function get($key, $default = null)
    {
        return isset($_SESSION[$key]) ? $_SESSION[$key] : $default;
    }

    public static function set($key, $value)
    {
        $_SESSION[$key] = $value;
    }

    public static function forget($key)
    {
        unset($_SESSION[$key]);
    }

    public static function pull($key, $default = null)
    {
        $v = self::get($key, $default);
        self::forget($key);
        return $v;
    }

    public static function regenerate()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function destroy()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            }
            session_destroy();
        }
        self::$started = false;
    }

    /** 写入一次性 flash（重定向后展示） */
    public static function flash($type, $message)
    {
        $list = isset($_SESSION['_flash']) ? $_SESSION['_flash'] : [];
        $list[] = ['type' => $type, 'message' => $message];
        $_SESSION['_flash'] = $list;
    }

    public static function flashes()
    {
        $list = isset($_SESSION['_flash']) ? $_SESSION['_flash'] : [];
        unset($_SESSION['_flash']);
        return $list;
    }

    public static function close()
    {
        // 流式响应前必须释放 session 锁，否则 /chat/stop 会被阻塞
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
}
