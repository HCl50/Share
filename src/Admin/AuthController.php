<?php
/**
 * 认证入口：登录页 / 登录 / 登出 / 首次初始化 / 通行密钥断言。
 */

namespace App\Admin;

use App\Auth\AuthException;
use App\Auth\OwnerAuth;
use App\Auth\PasskeyAuth;
use App\Auth\PasswordAuth;
use App\Auth\RateLimiter;
use App\Core\Config;
use App\Core\CSRF;
use App\Core\Response;
use App\Core\Session;
use App\Core\Url;
use App\Core\View;

class AuthController
{
    public function showLogin()
    {
        if (!OwnerAuth::exists()) {
            Response::redirect('/setup');
            return;
        }
        if (OwnerAuth::isLoggedIn()) {
            Response::redirect('/chat');
            return;
        }
        View::render('login', [
            'csrf' => CSRF::token(),
            'next' => $this->safeNext(isset($_GET['next']) ? $_GET['next'] : ''),
            'hasPasskey' => (int) \App\Core\DB::scalar('SELECT COUNT(*) FROM webauthn_credentials') > 0,
        ]);
    }

    public function login()
    {
        if (!OwnerAuth::exists()) {
            Response::redirect('/setup');
            return;
        }
        $next = $this->safeNext(isset($_POST['next']) ? $_POST['next'] : '');
        $password = isset($_POST['password']) ? (string) $_POST['password'] : '';
        $status = RateLimiter::status();

        if ($status['locked']) {
            RateLimiter::record(false);
            Session::flash('error', '尝试次数过多，已锁定；请 ' . ceil($status['retry_after'] / 60) . ' 分钟后再试');
            Response::redirect('/login');
            return;
        }
        if ($status['sleep'] > 0) {
            sleep((int) $status['sleep']);
        }

        $owner = OwnerAuth::owner();
        if (PasswordAuth::verify($password, $owner['password_hash'])) {
            RateLimiter::record(true);
            OwnerAuth::login();
            Response::redirect($next ?: '/chat');
            return;
        }

        RateLimiter::record(false);
        Session::flash('error', '密码不正确');
        Response::redirect('/login');
    }

    public function logout()
    {
        OwnerAuth::logout();
        Response::redirect('/login');
    }

    // ---------------------------------------------------------------
    // 首次初始化（owner 表为空时唯一入口，设完之后永久 404）
    // ---------------------------------------------------------------

    public function showSetup()
    {
        if (OwnerAuth::exists()) {
            $this->notFound();
            return;
        }
        View::render('setup', ['csrf' => CSRF::token()]);
    }

    public function setup()
    {
        if (OwnerAuth::exists()) {
            $this->notFound();
            return;
        }
        $password = isset($_POST['password']) ? (string) $_POST['password'] : '';
        $confirm = isset($_POST['password_confirm']) ? (string) $_POST['password_confirm'] : '';
        if ($password !== $confirm) {
            Session::flash('error', '两次输入的密码不一致');
            Response::redirect('/setup');
            return;
        }
        try {
            PasswordAuth::setPassword($password);
        } catch (AuthException $e) {
            Session::flash('error', $e->getMessage());
            Response::redirect('/setup');
            return;
        }
        Session::flash('success', '初始化完成，请使用刚设置的密码登录');
        Response::redirect('/login');
    }

    private function notFound()
    {
        Response::html('<!doctype html><meta charset="utf-8"><title>404</title>'
            . '<div style="font:15px/1.6 -apple-system,\'PingFang SC\',sans-serif;max-width:560px;margin:15vh auto;padding:0 24px">'
            . '<h1 style="font-size:18px">404</h1><p>页面不存在。</p></div>', 404);
    }

    // ---------------------------------------------------------------
    // 通行密钥登录断言
    // ---------------------------------------------------------------

    public function passkeyBegin()
    {
        if (!OwnerAuth::exists()) {
            Response::error('尚未初始化', 'not_initialized', 409);
            return;
        }
        try {
            Response::json(PasskeyAuth::beginAssertion());
        } catch (AuthException $e) {
            Response::error($e->getMessage(), 'passkey_unavailable', 400);
        } catch (\Throwable $e) {
            app_log('passkey', 'begin 失败：' . $e->getMessage());
            Response::error('通行密钥暂不可用，请使用密码登录', 'passkey_error', 500);
        }
    }

    public function passkeyFinish()
    {
        $payload = json_input();
        try {
            PasskeyAuth::finishAssertion($payload);
            Response::json(['ok' => true, 'redirect' => Url::to('/chat')]);
        } catch (AuthException $e) {
            RateLimiter::record(false);
            Response::error($e->getMessage(), 'passkey_failed', 400);
        } catch (\Throwable $e) {
            app_log('passkey', 'finish 失败：' . $e->getMessage());
            RateLimiter::record(false);
            Response::error('通行密钥校验失败，请改用密码登录', 'passkey_error', 500);
        }
    }

    private function safeNext($next)
    {
        $next = (string) $next;
        if ($next === '' || strpos($next, '/') !== 0 || strpos($next, '//') === 0) {
            return '/chat';
        }
        return $next;
    }
}
