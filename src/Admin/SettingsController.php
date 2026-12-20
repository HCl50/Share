<?php
/**
 * 设置页：system_prompt / API / 默认与辅助模型。
 */

namespace App\Admin;

use App\Auth\OwnerAuth;
use App\Auth\RateLimiter;
use App\Core\CSRF;
use App\Core\DB;
use App\Core\Response;
use App\Core\Session;
use App\Core\Sodium;
use App\Core\Updater;
use App\Core\View;
use App\Model\ModelRepo;

class SettingsController
{
    public function index()
    {
        OwnerAuth::requireLogin();
        $settings = ModelRepo::settings(true);
        ModelRepo::ensureSettingsColumns();
        list($aux, $auxFallback) = ModelRepo::auxModel();
        list($titleModel, $titleFallback) = ModelRepo::titleModel();
        $apiKeyMasked = Sodium::mask(ModelRepo::apiKey());
        View::render('admin/settings', [
            'csrf' => CSRF::token(),
            'settings' => $settings,
            'models' => ModelRepo::all(true),
            'auxModel' => $aux,
            'auxFallback' => $auxFallback,
            'titleModel' => $titleModel,
            'titleFallback' => $titleFallback,
            'apiKeyMasked' => $apiKeyMasked,
            'attempts' => RateLimiter::recent(50),
            'passkeyCount' => (int) DB::scalar('SELECT COUNT(*) FROM webauthn_credentials'),
            'version' => Updater::info(),
            'theme' => $this->themePayload($settings),
        ]);
    }

    /** 触发 bin/update.sh 从 GitHub 拉取并覆盖更新（.env、storage 等本地文件受保护） */
    public function update()
    {
        OwnerAuth::requireLogin();
        // 更新可能耗时较长，先释放 session 锁，避免阻塞同一会话的其它请求
        Session::close();
        $result = Updater::runUpdate();
        app_log('update', (!empty($result['ok']) ? '在线更新：' : '在线更新失败：') . (string) ($result['message'] ?? ''), [
            'old' => isset($result['old_commit']) ? $result['old_commit'] : '',
            'new' => isset($result['new_commit']) ? $result['new_commit'] : '',
            'updated' => !empty($result['updated']),
        ]);
        Response::json($result);
    }

    public function saveSystemPrompt()
    {
        OwnerAuth::requireLogin();
        $prompt = trim((string) ($_POST['system_prompt'] ?? ''));
        if ($prompt === '') {
            Session::flash('error', 'system prompt 不能为空');
            Response::redirect('/admin/settings');
            return;
        }
        DB::exec(
            'UPDATE settings SET system_prompt = ?, system_prompt_version = system_prompt_version + 1, system_prompt_updated_at = ?, updated_at = ? WHERE id = 1',
            [$prompt, DB::now(), DB::now()]
        );
        ModelRepo::settings(true);
        Session::flash('success', 'system prompt 已保存（版本号已 +1，下一条消息立即生效）');
        Response::redirect('/admin/settings');
    }

    public function saveApi()
    {
        OwnerAuth::requireLogin();
        $baseUrl = trim((string) ($_POST['base_url'] ?? ''));
        $timeout = max(10, min(600, (int) ($_POST['request_timeout'] ?? 300)));
        $apiKeyInput = isset($_POST['api_key']) ? trim((string) $_POST['api_key']) : '';
        $clearKey = !empty($_POST['clear_api_key']);

        if ($baseUrl !== '' && !preg_match('#^https?://#i', $baseUrl)) {
            Session::flash('error', 'Base URL 必须以 http:// 或 https:// 开头');
            Response::redirect('/admin/settings');
            return;
        }

        $settings = ModelRepo::settings(true);
        $encrypted = $settings['api_key_encrypted'];
        if ($clearKey) {
            $encrypted = null;
        } elseif ($apiKeyInput !== '' && strpos($apiKeyInput, '****') === false) {
            $encrypted = Sodium::encrypt($apiKeyInput);
        }

        DB::exec(
            'UPDATE settings SET base_url = ?, api_key_encrypted = ?, request_timeout = ?, updated_at = ? WHERE id = 1',
            [$baseUrl, $encrypted, $timeout, DB::now()]
        );
        ModelRepo::settings(true);
        Session::flash('success', 'API 设置已保存');
        Response::redirect('/admin/settings');
    }

    public function saveModels()
    {
        OwnerAuth::requireLogin();
        ModelRepo::ensureSettingsColumns();
        $defaultId = (int) ($_POST['default_model_id'] ?? 0);
        $auxId = (int) ($_POST['aux_model_id'] ?? 0);
        $titleId = (int) ($_POST['title_model_id'] ?? 0);
        if ($defaultId > 0 && ModelRepo::find($defaultId)) {
            ModelRepo::setDefault($defaultId);
        }
        ModelRepo::setAux($auxId > 0 && ModelRepo::find($auxId) ? $auxId : 0);
        ModelRepo::setTitleModel($titleId > 0 && ModelRepo::find($titleId) ? $titleId : 0);
        $msg = '模型选择已保存';
        if ($auxId <= 0) {
            $msg .= '（辅助模型回退为默认对话模型）';
        }
        if ($titleId <= 0) {
            $msg .= '（标题模型回退为辅助模型）';
        }
        Session::flash('success', $msg);
        Response::redirect('/admin/settings');
    }

    public function saveSiteName()
    {
        OwnerAuth::requireLogin();
        $name = trim((string) ($_POST['site_name'] ?? ''));
        if ($name === '') {
            Session::flash('error', '站点名称不能为空');
            Response::redirect('/admin/settings');
            return;
        }
        ModelRepo::ensureSettingsColumns();
        DB::exec('UPDATE settings SET site_name = ?, updated_at = ? WHERE id = 1', [mb_substr($name, 0, 100), DB::now()]);
        ModelRepo::settings(true);
        Session::flash('success', '站点名称已保存');
        Response::redirect('/admin/settings');
    }

    private function themePayload($settings)
    {
        return [
            'preset' => $settings ? $settings['theme_preset'] : 'ink',
            'mode' => $settings ? $settings['theme_mode'] : 'system',
            'accent' => $settings ? $settings['accent_color'] : '#16181d',
        ];
    }
}
