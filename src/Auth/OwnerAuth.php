<?php
/**
 * 主人身份（全站唯一）。
 */

namespace App\Auth;

use App\Core\DB;
use App\Core\Session;

class OwnerAuth
{
    /** @var array|null */
    private static $owner = null;
    private static $loaded = false;

    public static function owner()
    {
        if (self::$loaded) {
            return self::$owner;
        }
        self::$loaded = true;
        try {
            self::$owner = DB::one('SELECT * FROM owner WHERE id = 1');
        } catch (\Throwable $e) {
            app_log('auth', '读取 owner 失败（可能尚未执行迁移）：' . $e->getMessage());
            self::$owner = null;
        }
        return self::$owner;
    }

    public static function exists()
    {
        return self::owner() !== null;
    }

    public static function hasPassword()
    {
        $o = self::owner();
        return $o !== null && !empty($o['password_hash']);
    }

    public static function isLoggedIn()
    {
        return Session::get('owner_id') === 1 && self::exists();
    }

    public static function login()
    {
        Session::regenerate();
        Session::set('owner_id', 1);
        Session::set('logged_in_at', time());
        self::$owner = null;
        self::$loaded = false;
    }

    public static function logout()
    {
        Session::destroy();
    }

    /**
     * 页面级守卫：未登录 302 到 /login；接口返回 401 JSON。
     */
    public static function requireLogin()
    {
        if (self::isLoggedIn()) {
            return;
        }
        $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/chat';
        if (\App\Core\Response::wantsJson()) {
            \App\Core\Response::error('请先登录', 'unauthorized', 401);
            exit;
        }
        \App\Core\Response::redirect('/login?next=' . rawurlencode($uri));
    }
}
