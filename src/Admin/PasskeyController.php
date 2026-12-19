<?php
/**
 * 通行密钥管理页（已登录后使用）。
 */

namespace App\Admin;

use App\Auth\AuthException;
use App\Auth\OwnerAuth;
use App\Auth\PasskeyAuth;
use App\Core\CSRF;
use App\Core\DB;
use App\Core\Response;
use App\Core\View;
use App\Model\ModelRepo;

class PasskeyController
{
    public function index()
    {
        OwnerAuth::requireLogin();
        $settings = ModelRepo::settings(true);
        View::render('admin/passkeys', [
            'csrf' => CSRF::token(),
            'credentials' => PasskeyAuth::credentials(),
            'hasPassword' => OwnerAuth::hasPassword(),
            'theme' => [
                'preset' => $settings['theme_preset'],
                'mode' => $settings['theme_mode'],
                'accent' => $settings['accent_color'],
            ],
        ]);
    }

    public function beginRegister()
    {
        OwnerAuth::requireLogin();
        try {
            Response::json(PasskeyAuth::beginRegistration(1));
        } catch (AuthException $e) {
            Response::error($e->getMessage(), 'passkey_unavailable', 400);
        } catch (\Throwable $e) {
            app_log('passkey', '注册 begin 失败：' . $e->getMessage());
            Response::error('无法发起通行密钥注册', 'passkey_error', 500);
        }
    }

    public function finishRegister()
    {
        OwnerAuth::requireLogin();
        $input = json_input();
        $credential = isset($input['credential']) && is_array($input['credential']) ? $input['credential'] : [];
        $name = isset($input['name']) ? (string) $input['name'] : '';
        try {
            $id = PasskeyAuth::finishRegistration($credential, $name, 1);
            Response::json(['ok' => true, 'id' => $id]);
        } catch (AuthException $e) {
            Response::error($e->getMessage(), 'passkey_failed', 400);
        } catch (\Throwable $e) {
            app_log('passkey', '注册 finish 失败：' . $e->getMessage());
            Response::error('通行密钥注册失败', 'passkey_error', 500);
        }
    }

    public function update($id)
    {
        OwnerAuth::requireLogin();
        $input = json_input();
        try {
            if (!empty($input['clear_suspicious'])) {
                PasskeyAuth::clearSuspicious((int) $id, (string) ($input['password'] ?? ''));
                Response::json(['ok' => true, 'cleared' => true]);
                return;
            }
            PasskeyAuth::rename((int) $id, (string) ($input['name'] ?? ''));
            Response::json(['ok' => true]);
        } catch (AuthException $e) {
            Response::error($e->getMessage(), 'passkey_failed', 422);
        }
    }

    public function delete($id)
    {
        OwnerAuth::requireLogin();
        try {
            PasskeyAuth::delete((int) $id);
            Response::json(['ok' => true]);
        } catch (AuthException $e) {
            Response::error($e->getMessage(), 'passkey_failed', 422);
        }
    }
}
