<?php
/**
 * 聊天领域服务：会话/消息 CRUD、上下文拼装（记忆注入 + 压缩）、导出。
 *
 * 上下文顺序（与 spec 一致）：
 *   system_prompt → [记忆]… → [前情提要]… → 历史消息
 * 记忆是跨会话共享的 L3，历史消息只来自当前会话的祖先链（L1 独立）。
 */

namespace App\Chat;

use App\Core\DB;
use App\Memory\Retriever;
use App\Model\ModelRepo;
use App\Model\OpenAIClient;

class ChatService
{
    // ---------------------------------------------------------------
    // 会话
    // ---------------------------------------------------------------

    public static function createSession($title = '新会话')
    {
        $now = DB::now();
        DB::exec('INSERT INTO sessions (title, pinned, compact_fail_count, created_at, updated_at) VALUES (?, 0, 0, ?, ?)', [
            mb_substr(trim((string) $title) ?: '新会话', 0, 200), $now, $now,
        ]);
        return self::session(DB::lastInsertId());
    }

    public static function session($id)
    {
        return DB::one('SELECT * FROM sessions WHERE id = ?', [(int) $id]);
    }

    public static function listSessions($search = '')
    {
        $search = trim((string) $search);
        if ($search === '') {
            return DB::all('SELECT * FROM sessions ORDER BY pinned DESC, updated_at DESC, id DESC');
        }
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $search) . '%';
        $keywords = Retriever::extractKeywords($search);
        if ($keywords && Retriever::supportsFulltext()) {
            $term = implode(' ', $keywords);
            try {
                return DB::all(
                    'SELECT DISTINCT s.* FROM sessions s
                     LEFT JOIN messages m ON m.session_id = s.id
                     WHERE s.title LIKE ? OR MATCH(m.content) AGAINST (? IN BOOLEAN MODE)
                     ORDER BY s.pinned DESC, s.updated_at DESC',
                    [$like, $term]
                );
            } catch (\Throwable $e) {
                app_log('chat', '会话全文搜索失败，降级 LIKE：' . $e->getMessage());
            }
        }
        return DB::all(
            'SELECT s.* FROM sessions s WHERE s.title LIKE ?
             OR EXISTS (SELECT 1 FROM messages m WHERE m.session_id = s.id AND m.content LIKE ?)
             ORDER BY s.pinned DESC, s.updated_at DESC',
            [$like, $like]
        );
    }

    public static function updateSession($id, array $data)
    {
        $row = self::session($id);
        if (!$row) {
            throw new \InvalidArgumentException('会话不存在');
        }
        $title = array_key_exists('title', $data) ? trim((string) $data['title']) : $row['title'];
        if ($title === '') {
            $title = '未命名会话';
        }
        $pinned = array_key_exists('pinned', $data) ? (int) (bool) $data['pinned'] : (int) $row['pinned'];
        DB::exec('UPDATE sessions SET title = ?, pinned = ?, updated_at = ? WHERE id = ?', [
            mb_substr($title, 0, 200), $pinned, DB::now(), (int) $id,
        ]);
        return self::session($id);
    }

    public static function deleteSession($id)
    {
        DB::exec('DELETE FROM messages WHERE session_id = ?', [(int) $id]);
        DB::exec('DELETE FROM sessions WHERE id = ?', [(int) $id]);
    }

    public static function clearSession($id)
    {
        DB::exec('DELETE FROM messages WHERE session_id = ?', [(int) $id]);
        DB::exec('UPDATE sessions SET summary = NULL, summary_updated_at = NULL, compact_fail_count = 0, updated_at = ? WHERE id = ?', [
            DB::now(), (int) $id,
        ]);
    }

    // ---------------------------------------------------------------
    // 消息
    // ---------------------------------------------------------------

    public static function messages($sessionId)
    {
        return DB::all(
            'SELECT * FROM messages WHERE session_id = ? ORDER BY id ASC',
            [(int) $sessionId]
        );
    }

    public static function message($id)
    {
        return DB::one('SELECT * FROM messages WHERE id = ?', [(int) $id]);
    }

    public static function latestMessageId($sessionId)
    {
        return (int) DB::scalar('SELECT MAX(id) FROM messages WHERE session_id = ?', [(int) $sessionId]);
    }

    public static function insertUserMessage($sessionId, $content, $parentId = null)
    {
        if ($parentId !== null) {
            $parent = DB::one('SELECT session_id FROM messages WHERE id = ?', [(int) $parentId]);
            if (!$parent || (int) $parent['session_id'] !== (int) $sessionId) {
                $parentId = null;
            }
        }
        if ($parentId === null) {
            $parentId = self::latestMessageId($sessionId) ?: null;
        }
        $now = DB::now();
        DB::exec(
            'INSERT INTO messages (session_id, parent_id, role, content, compacted, interrupted, created_at) VALUES (?, ?, ?, ?, 0, 0, ?)',
            [(int) $sessionId, $parentId ? (int) $parentId : null, 'user', (string) $content, $now]
        );
        return DB::lastInsertId();
    }

    public static function insertAssistantMessage($sessionId, $parentId, $content, $modelId, $promptTokens, $completionTokens, $interrupted)
    {
        DB::exec(
            'INSERT INTO messages (session_id, parent_id, role, content, model_id, prompt_tokens, completion_tokens, compacted, interrupted, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?)',
            [(int) $sessionId, $parentId ? (int) $parentId : null, 'assistant', (string) $content, $modelId ? (int) $modelId : null, (int) $promptTokens, (int) $completionTokens, $interrupted ? 1 : 0, DB::now()]
        );
        return DB::lastInsertId();
    }

    /** 编辑用户消息：新增一条同父分支，旧消息保留可切换 */
    public static function editUserMessage($id, $content)
    {
        $row = self::message($id);
        if (!$row) {
            throw new \InvalidArgumentException('消息不存在');
        }
        $parentId = $row['parent_id'];
        $now = DB::now();
        DB::exec(
            'INSERT INTO messages (session_id, parent_id, role, content, compacted, interrupted, created_at) VALUES (?, ?, ?, ?, 0, 0, ?)',
            [(int) $row['session_id'], $parentId ? (int) $parentId : null, 'user', (string) $content, $now]
        );
        $newId = DB::lastInsertId();
        DB::exec('UPDATE sessions SET updated_at = ? WHERE id = ?', [$now, (int) $row['session_id']]);
        return $newId;
    }

    public static function deleteMessage($id)
    {
        $row = self::message($id);
        if (!$row) {
            return;
        }
        // 把子节点挂到被删节点的父节点，避免出现孤儿分支
        DB::exec('UPDATE messages SET parent_id = ? WHERE parent_id = ?', [$row['parent_id'] ? (int) $row['parent_id'] : null, (int) $id]);
        DB::exec('DELETE FROM messages WHERE id = ?', [(int) $id]);
        DB::exec('UPDATE sessions SET updated_at = ? WHERE id = ?', [DB::now(), (int) $row['session_id']]);
    }

    /** 从叶子沿 parent_id 向上还原祖先链 */
    public static function chain($sessionId, $leafId)
    {
        $rows = [];
        $id = (int) $leafId;
        $guard = 0;
        while ($id > 0 && $guard < 1000) {
            $guard++;
            $row = DB::one('SELECT * FROM messages WHERE id = ? AND session_id = ?', [$id, (int) $sessionId]);
            if (!$row) {
                break;
            }
            $rows[] = $row;
            $id = (int) $row['parent_id'];
        }
        return array_reverse($rows);
    }

    public static function touchSession($sessionId, $firstUserText = null)
    {
        DB::exec('UPDATE sessions SET updated_at = ? WHERE id = ?', [DB::now(), (int) $sessionId]);
    }

    /** 会话里已有的对话消息数（不算 system 压缩摘要） */
    public static function messageCount($sessionId)
    {
        return (int) DB::scalar("SELECT COUNT(*) FROM messages WHERE session_id = ? AND role <> 'system'", [(int) $sessionId]);
    }

    /**
     * 用独立配置的标题模型，根据首条用户消息生成会话标题。
     * 未配置/调用失败时回退为截断的首条消息；只更新仍处于默认标题的会话。
     */
    public static function generateTitle($sessionId, $firstUserText)
    {
        $session = self::session($sessionId);
        if (!$session) {
            return false;
        }
        $text = trim(preg_replace('/\s+/u', ' ', (string) $firstUserText));
        if ($text === '') {
            return false;
        }
        $fallback = mb_substr($text, 0, 30);
        $title = '';
        try {
            list($titleModel, $unused) = ModelRepo::titleModel();
            if (!$titleModel) {
                return false;
            }
            $system = "你是会话标题生成器。根据用户的第一条消息生成一个简短的中文会话标题，"
                . "不超过 16 个字，概括主题即可；不要引号、不要句号、不要解释，只输出标题本身。";
            $user = "用户第一条消息：\n" . mb_substr($text, 0, 1000);
            // 给标题模型足够的时间与输出额度（部分推理模型需要更多 tokens 才会产出正文）
            $res = OpenAIClient::completeWithModel($titleModel, $system, $user, 30, 1024, false);
            $raw = trim((string) ($res['content'] ?? ''));
            if ($raw === '') {
                // 推理模型可能把额度全部用于思考，放宽额度再试一次
                $res = OpenAIClient::completeWithModel($titleModel, $system, $user, 30, 2048, false);
                $raw = trim((string) ($res['content'] ?? ''));
            }
            $raw = preg_replace('/^["\'「『《]+|["\'」』》]+$/u', '', $raw);
            $raw = preg_replace('/[\r\n]+/u', ' ', (string) $raw);
            $title = trim((string) $raw, " \t\n\r\0\x0B。.!！?？:：");
            if ($title === '') {
                app_log('title', '标题模型返回空内容，使用首条消息兜底');
                $title = $fallback;
            }
            $title = mb_substr($title, 0, 30);
        } catch (\Throwable $e) {
            app_log('title', '生成会话标题失败，使用首条消息兜底：' . $e->getMessage());
            $title = $fallback;
        }
        if ($title === '') {
            return false;
        }
        // 用户可能已手动重命名；只在标题仍是默认值时写入
        DB::exec(
            "UPDATE sessions SET title = ?, updated_at = ? WHERE id = ? AND (title IS NULL OR title IN ('新会话', ''))",
            [$title, DB::now(), (int) $sessionId]
        );
        return true;
    }

    // ---------------------------------------------------------------
    // 请求上下文
    // ---------------------------------------------------------------

    /**
     * @return array{messages:array,memory_hits:int,compacted:bool,notice:string,ratio:float,prompt_estimate:int}
     */
    public static function buildContext($sessionId, $userMessageId, $userText, array $model)
    {
        $settings = ModelRepo::settings();
        $systemPrompt = $settings ? (string) $settings['system_prompt'] : '';

        // L3 记忆检索（同步、纯 SQL，不调模型）
        $memories = Retriever::retrieve($userText);
        $memoryBlock = Retriever::formatBlock($memories);

        $summary = '';
        $session = self::session($sessionId);
        if ($session && !empty($session['summary'])) {
            $summary = (string) $session['summary'];
        }

        // L1：只取当前会话的祖先链，绝不跨会话
        $chain = self::chain($sessionId, $userMessageId);
        $history = [];
        foreach ($chain as $row) {
            if ((int) $row['compacted'] === 1) {
                continue;
            }
            if ($row['role'] === 'system') {
                // 压缩摘要/熔断提示由下面的 summary 块或前端展示，不重复塞给模型
                continue;
            }
            $history[] = ['id' => (int) $row['id'], 'role' => $row['role'], 'content' => $row['content']];
        }

        $fixedTokens = TokenEstimator::text($systemPrompt) + TokenEstimator::text($memoryBlock) + TokenEstimator::text($summary) + 12;
        $prepared = CompactService::prepare($session ?: ['id' => $sessionId, 'compact_fail_count' => 0], $model, $fixedTokens, $history);

        // 压缩可能更新了 summary
        $sessionAfter = self::session($sessionId);
        if ($sessionAfter && !empty($sessionAfter['summary'])) {
            $summary = (string) $sessionAfter['summary'];
        }

        $messages = [];
        if ($systemPrompt !== '') {
            $messages[] = ['role' => 'system', 'content' => $systemPrompt];
        }
        if ($memoryBlock !== '') {
            $messages[] = ['role' => 'system', 'content' => "以下是关于主人的长期记忆，供参考；若与当前对话冲突，以当前对话为准：\n" . $memoryBlock];
        }
        if ($summary !== '') {
            $messages[] = ['role' => 'system', 'content' => "以下是本会话的早期前情提要：\n" . $summary];
        }
        foreach ($prepared['history'] as $row) {
            if ($row['role'] === 'system') {
                continue; // 压缩摘要已通过上面的 summary 块注入，避免重复
            }
            $messages[] = ['role' => $row['role'], 'content' => $row['content']];
        }

        return [
            'messages' => $messages,
            'memory_hits' => count($memories),
            'compacted' => $prepared['compacted'],
            'notice' => $prepared['notice'],
            'ratio' => $prepared['ratio'],
            'prompt_estimate' => TokenEstimator::request($messages),
        ];
    }

    // ---------------------------------------------------------------
    // 导出
    // ---------------------------------------------------------------

    public static function exportMarkdown($sessionId)
    {
        $session = self::session($sessionId);
        if (!$session) {
            throw new \InvalidArgumentException('会话不存在');
        }
        $out = '# ' . $session['title'] . "\n\n";
        $out .= '> 导出时间：' . gmdate('Y-m-d H:i:s') . " UTC\n\n";
        if (!empty($session['summary'])) {
            $out .= "## 前情提要\n\n" . $session['summary'] . "\n\n";
        }
        foreach (self::messages($sessionId) as $m) {
            if ($m['role'] === 'system') {
                continue;
            }
            $out .= '## ' . ($m['role'] === 'user' ? '主人' : '助手') . ' · ' . $m['created_at'] . " UTC\n\n";
            $out .= $m['content'] . "\n\n";
        }
        return $out;
    }

    public static function exportJson($sessionId)
    {
        $session = self::session($sessionId);
        if (!$session) {
            throw new \InvalidArgumentException('会话不存在');
        }
        return [
            'session' => [
                'id' => (int) $session['id'],
                'title' => $session['title'],
                'summary' => $session['summary'],
                'created_at' => $session['created_at'],
                'updated_at' => $session['updated_at'],
            ],
            'messages' => array_map(function ($m) {
                return [
                    'id' => (int) $m['id'],
                    'parent_id' => $m['parent_id'] ? (int) $m['parent_id'] : null,
                    'role' => $m['role'],
                    'content' => $m['content'],
                    'model_id' => $m['model_id'] ? (int) $m['model_id'] : null,
                    'compacted' => (int) $m['compacted'],
                    'interrupted' => (int) $m['interrupted'],
                    'created_at' => $m['created_at'],
                ];
            }, self::messages($sessionId)),
        ];
    }
}
