<?php
/**
 * 聊天页与会话/消息接口。
 */

namespace App\Admin;

use App\Auth\OwnerAuth;
use App\Chat\ChatService;
use App\Core\CSRF;
use App\Core\DB;
use App\Core\Response;
use App\Core\View;
use App\Model\ModelRepo;

class ChatController
{
    public function index()
    {
        OwnerAuth::requireLogin();
        $settings = ModelRepo::settings();
        View::render('chat', [
            'csrf' => CSRF::token(),
            'models' => ModelRepo::all(true),
            'defaultModel' => ModelRepo::defaultModel(),
            'settings' => $settings,
            'sessions' => ChatService::listSessions(),
            'theme' => $this->themePayload($settings),
        ]);
    }

    public function sessions()
    {
        OwnerAuth::requireLogin();
        $search = isset($_GET['q']) ? (string) $_GET['q'] : '';
        Response::json(['sessions' => ChatService::listSessions($search)]);
    }

    public function createSession()
    {
        OwnerAuth::requireLogin();
        $input = json_input();
        $title = isset($input['title']) ? (string) $input['title'] : '新会话';
        Response::json(['session' => ChatService::createSession($title)]);
    }

    public function updateSession($id)
    {
        OwnerAuth::requireLogin();
        try {
            $data = json_input();
            if (!$data && !empty($_POST)) {
                $data = $_POST;
            }
            Response::json(['session' => ChatService::updateSession((int) $id, $data)]);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 'invalid_request', 422);
        }
    }

    public function deleteSession($id)
    {
        OwnerAuth::requireLogin();
        ChatService::deleteSession((int) $id);
        Response::json(['ok' => true]);
    }

    public function clearSession($id)
    {
        OwnerAuth::requireLogin();
        ChatService::clearSession((int) $id);
        Response::json(['ok' => true]);
    }

    public function messages($id)
    {
        OwnerAuth::requireLogin();
        $session = ChatService::session((int) $id);
        if (!$session) {
            Response::error('会话不存在', 'not_found', 404);
            return;
        }
        $messages = ChatService::messages((int) $id);
        $rows = [];
        foreach ($messages as $m) {
            $rows[] = [
                'id' => (int) $m['id'],
                'parent_id' => $m['parent_id'] ? (int) $m['parent_id'] : null,
                'role' => $m['role'],
                'content' => $m['content'],
                'model_id' => $m['model_id'] ? (int) $m['model_id'] : null,
                'compacted' => (int) $m['compacted'],
                'interrupted' => (int) $m['interrupted'],
                'created_at' => $m['created_at'],
            ];
        }
        // 每个节点的子节点数量，前端据此显示分支切换
        $children = [];
        foreach ($messages as $m) {
            if ($m['parent_id']) {
                $pid = (int) $m['parent_id'];
                $children[$pid] = isset($children[$pid]) ? $children[$pid] + 1 : 1;
            }
        }
        Response::json([
            'session' => [
                'id' => (int) $session['id'],
                'title' => $session['title'],
                'pinned' => (int) $session['pinned'],
                'summary' => $session['summary'],
                'compact_fail_count' => (int) $session['compact_fail_count'],
            ],
            'messages' => $rows,
            'children' => $children,
            'compact_fused' => (int) $session['compact_fail_count'] >= 3,
        ]);
    }

    public function updateMessage($id)
    {
        OwnerAuth::requireLogin();
        $row = ChatService::message((int) $id);
        if (!$row) {
            Response::error('消息不存在', 'not_found', 404);
            return;
        }
        if ($row['role'] !== 'user') {
            Response::error('只能编辑用户消息', 'invalid_message', 422);
            return;
        }
        $latestUserId = (int) DB::scalar(
            "SELECT MAX(id) FROM messages WHERE session_id = ? AND role = 'user'",
            [(int) $row['session_id']]
        );
        if ((int) $id !== $latestUserId) {
            Response::error('只能编辑最近一条消息', 'invalid_message', 422);
            return;
        }
        $input = json_input();
        $content = trim((string) ($input['content'] ?? ''));
        if ($content === '') {
            Response::error('内容不能为空', 'empty_message', 422);
            return;
        }
        $newId = ChatService::editUserMessage((int) $id, $content);
        Response::json(['ok' => true, 'message_id' => $newId]);
    }

    public function deleteMessage($id)
    {
        OwnerAuth::requireLogin();
        ChatService::deleteMessage((int) $id);
        Response::json(['ok' => true]);
    }

    public function export($id)
    {
        OwnerAuth::requireLogin();
        $session = ChatService::session((int) $id);
        if (!$session) {
            Response::error('会话不存在', 'not_found', 404);
            return;
        }
        $format = isset($_GET['format']) ? strtolower((string) $_GET['format']) : 'md';
        $safeName = preg_replace('/[^\p{L}\p{N}\-_]+/u', '-', $session['title']);
        $safeName = trim($safeName, '-') ?: ('session-' . (int) $id);

        if ($format === 'json') {
            $data = ChatService::exportJson((int) $id);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="session-' . (int) $id . '.json"; filename*=UTF-8\'\'' . rawurlencode($safeName) . '.json');
            echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            return;
        }

        $md = ChatService::exportMarkdown((int) $id);
        header('Content-Type: text/markdown; charset=utf-8');
        header('Content-Disposition: attachment; filename="session-' . (int) $id . '.md"; filename*=UTF-8\'\'' . rawurlencode($safeName) . '.md');
        echo $md;
    }

    public function stats()
    {
        OwnerAuth::requireLogin();
        Response::json(['ok' => true]);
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
