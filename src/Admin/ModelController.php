<?php
/**
 * 模型管理页。
 * 页面操作用 fetch + JSON，避免整页刷新。
 */

namespace App\Admin;

use App\Auth\OwnerAuth;
use App\Core\CSRF;
use App\Core\Response;
use App\Core\View;
use App\Model\ApiException;
use App\Model\ModelRepo;
use App\Model\OpenAIClient;

class ModelController
{
    public function index()
    {
        OwnerAuth::requireLogin();
        $settings = ModelRepo::settings(true);
        list($aux, $auxFallback) = ModelRepo::auxModel();
        View::render('admin/models', [
            'csrf' => CSRF::token(),
            'models' => ModelRepo::all(false),
            'settings' => $settings,
            'auxModel' => $aux,
            'auxFallback' => $auxFallback,
            'theme' => [
                'preset' => $settings['theme_preset'],
                'mode' => $settings['theme_mode'],
                'accent' => $settings['accent_color'],
            ],
        ]);
    }

    public function create()
    {
        OwnerAuth::requireLogin();
        $input = json_input();
        try {
            $id = ModelRepo::create($input);
            Response::json(['ok' => true, 'id' => $id]);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 'invalid_model', 422);
        }
    }

    public function update($id)
    {
        OwnerAuth::requireLogin();
        try {
            ModelRepo::update((int) $id, json_input());
            Response::json(['ok' => true]);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 'invalid_model', 422);
        }
    }

    public function delete($id)
    {
        OwnerAuth::requireLogin();
        ModelRepo::delete((int) $id);
        Response::json(['ok' => true]);
    }

    public function import()
    {
        OwnerAuth::requireLogin();
        try {
            $client = OpenAIClient::fromSettings();
            $result = ModelRepo::importFromApi($client);
            Response::json(['ok' => true, 'added' => $result['added'], 'skipped' => $result['skipped']]);
        } catch (ApiException $e) {
            Response::error($e->getMessage(), $e->errorCode, 400);
        } catch (\Throwable $e) {
            app_log('model', '导入失败：' . $e->getMessage());
            Response::error('拉取模型列表失败，请检查 Base URL / API Key', 'import_failed', 500);
        }
    }
}
