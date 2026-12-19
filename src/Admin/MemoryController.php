<?php
/**
 * 记忆管理页：筛选、编辑、删除、置顶、查看替代链、手动新增。
 */

namespace App\Admin;

use App\Auth\OwnerAuth;
use App\Core\CSRF;
use App\Core\Response;
use App\Core\View;
use App\Memory\MemoryService;
use App\Model\ModelRepo;

class MemoryController
{
    public function index()
    {
        OwnerAuth::requireLogin();
        $category = isset($_GET['category']) ? (string) $_GET['category'] : '';
        $archived = isset($_GET['archived']) ? (string) $_GET['archived'] : '0';
        $keyword = isset($_GET['q']) ? (string) $_GET['q'] : '';
        $page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
        $result = MemoryService::listForAdmin($category, $archived, $keyword, $page);
        $settings = ModelRepo::settings(true);
        View::render('admin/memory', [
            'csrf' => CSRF::token(),
            'memories' => $result['rows'],
            'total' => $result['total'],
            'page' => $result['page'],
            'perPage' => $result['per_page'],
            'filters' => ['category' => $category, 'archived' => $archived, 'q' => $keyword],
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
        try {
            $id = MemoryService::adminCreate(json_input());
            Response::json(['ok' => true, 'id' => $id]);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 'invalid_memory', 422);
        }
    }

    public function update($id)
    {
        OwnerAuth::requireLogin();
        $input = json_input();
        try {
            if (!empty($input['pin'])) {
                MemoryService::adminPin((int) $id);
            } elseif (!empty($input['toggle_archive'])) {
                MemoryService::adminToggleArchive((int) $id);
            } else {
                MemoryService::adminUpdate((int) $id, $input);
            }
            Response::json(['ok' => true]);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 'invalid_memory', 422);
        }
    }

    public function delete($id)
    {
        OwnerAuth::requireLogin();
        MemoryService::adminDelete((int) $id);
        Response::json(['ok' => true]);
    }

    public function chain($id)
    {
        OwnerAuth::requireLogin();
        Response::json(['chain' => MemoryService::chain((int) $id)]);
    }
}
