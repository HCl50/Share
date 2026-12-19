<?php
/**
 * 记忆总服务：串起「抽取 → 归一化 → 两级去重 → 落库 → 归档」。
 *
 * 全部异步执行（回复结束后），任何失败只写日志，不影响聊天。
 * 去重三级策略见 Deduper 的注释；这里负责流程编排与数据库副作用。
 */

namespace App\Memory;

use App\Core\DB;

class MemoryService
{
    /** 每轮取最近 N=6 条消息给抽取器 */
    public const EXTRACT_WINDOW = 6;

    public static function processExchange($sessionId, $userMessageId, $assistantMessageId)
    {
        try {
            $rows = DB::all(
                'SELECT role, content FROM messages WHERE session_id = ? AND compacted = 0 ORDER BY id DESC LIMIT ' . self::EXTRACT_WINDOW,
                [(int) $sessionId]
            );
            if (!$rows) {
                return;
            }
            $rows = array_reverse($rows);
            $transcript = [];
            foreach ($rows as $r) {
                $transcript[] = ['role' => $r['role'], 'content' => mb_substr($r['content'], 0, 2000)];
            }

            $settings = DB::one('SELECT system_prompt FROM settings WHERE id = 1');
            $items = Extractor::extract($transcript, $settings ? $settings['system_prompt'] : '');
            if (!$items) {
                self::archiveStale();
                return;
            }

            $existing = DB::all(
                'SELECT * FROM memories WHERE archived = 0 AND superseded_by IS NULL ORDER BY updated_at DESC, id DESC LIMIT 300'
            );

            foreach ($items as $item) {
                self::persist($item, $existing, (int) $sessionId, (int) $userMessageId, (int) $assistantMessageId);
            }
        } catch (\Throwable $e) {
            app_log('memory', '记忆写入流程失败：' . $e->getMessage());
        }

        self::archiveStale();
    }

    private static function persist(array $item, array &$existing, $sessionId, $userMessageId, $assistantMessageId)
    {
        $content = trim($item['content']);
        $hash = Deduper::hash($content);
        if (DB::scalar('SELECT id FROM memories WHERE norm_hash = ? AND archived = 0 LIMIT 1', [$hash])) {
            // 一级去重：hash 完全相同，直接跳过
            return;
        }

        $keywords = trim((string) ($item['keywords'] ?? ''));
        if ($keywords === '') {
            $keywords = implode(' ', Retriever::extractKeywords($content));
        }
        $keywords = mb_substr(preg_replace('/\s+/u', ' ', $keywords), 0, 500);
        $category = $item['category'];
        $importance = (int) $item['importance'];

        $cands = Deduper::candidates($content, $existing);
        // 手动新增/编辑的记忆优先级高于自动流程：自动抽取不得改写或替代它们
        $cands = array_values(array_filter($cands, function ($c) {
            return empty($c['row']['manual']);
        }));
        $decision = Deduper::decide($item, $cands);

        if ($decision === 'SAME' && $cands) {
            DB::exec('UPDATE memories SET last_used_at = ?, updated_at = ? WHERE id = ?', [
                DB::now(), DB::now(), (int) $cands[0]['row']['id'],
            ]);
            return;
        }

        $now = DB::now();
        DB::exec(
            'INSERT INTO memories (content, keywords, norm_hash, category, source_session_id, source_message_id, importance, superseded_by, archived, manual, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NULL, 0, 0, ?, ?)',
            [$content, $keywords, $hash, $category, $sessionId, $assistantMessageId ?: $userMessageId, $importance, $now, $now]
        );
        $newId = DB::lastInsertId();

        if ($decision === 'UPDATE') {
            foreach ($cands as $c) {
                DB::exec('UPDATE memories SET superseded_by = ?, updated_at = ? WHERE id = ?', [
                    $newId, $now, (int) $c['row']['id'],
                ]);
            }
        }

        $newRow = DB::one('SELECT * FROM memories WHERE id = ?', [$newId]);
        if ($newRow) {
            $existing[] = $newRow;
        }
    }

    /** importance≤2 且 30 天未被命中 → 归档（不物理删除） */
    public static function archiveStale()
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
        try {
            DB::exec(
                'UPDATE memories SET archived = 1
                 WHERE archived = 0 AND superseded_by IS NULL AND importance <= 2
                   AND ((last_used_at IS NULL AND created_at < ?) OR (last_used_at IS NOT NULL AND last_used_at < ?))',
                [$cutoff, $cutoff]
            );
        } catch (\Throwable $e) {
            app_log('memory', '归档任务失败：' . $e->getMessage());
        }
    }

    // ---------------------------------------------------------------
    // 后台管理
    // ---------------------------------------------------------------

    public static function listForAdmin($category = '', $archived = '', $keyword = '', $page = 1, $perPage = 50)
    {
        $where = [];
        $params = [];
        if ($category !== '') {
            $where[] = 'category = ?';
            $params[] = $category;
        }
        if ($archived !== '' && $archived !== 'all') {
            $where[] = 'archived = ?';
            $params[] = $archived === '1' ? 1 : 0;
        }
        if ($keyword !== '') {
            $where[] = '(content LIKE ? OR keywords LIKE ?)';
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $keyword) . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
        $total = (int) DB::scalar('SELECT COUNT(*) FROM memories ' . $whereSql, $params);
        $page = max(1, (int) $page);
        $offset = ($page - 1) * $perPage;
        $rows = DB::all(
            'SELECT * FROM memories ' . $whereSql . ' ORDER BY archived ASC, importance DESC, updated_at DESC LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset,
            $params
        );
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    public static function adminCreate(array $data)
    {
        $content = trim((string) ($data['content'] ?? ''));
        if ($content === '') {
            throw new \InvalidArgumentException('内容不能为空');
        }
        $category = (string) ($data['category'] ?? 'fact');
        if (!in_array($category, ['profile', 'preference', 'fact', 'project', 'correction'], true)) {
            $category = 'fact';
        }
        $importance = max(1, min(5, (int) ($data['importance'] ?? 5)));
        $keywords = trim((string) ($data['keywords'] ?? ''));
        if ($keywords === '') {
            $keywords = implode(' ', Retriever::extractKeywords($content));
        }
        $now = DB::now();
        DB::exec(
            'INSERT INTO memories (content, keywords, norm_hash, category, source_session_id, source_message_id, importance, superseded_by, archived, manual, created_at, updated_at)
             VALUES (?, ?, ?, ?, NULL, NULL, ?, NULL, 0, 1, ?, ?)',
            [$content, mb_substr($keywords, 0, 500), Deduper::hash($content), $category, $importance, $now, $now]
        );
        return DB::lastInsertId();
    }

    public static function adminUpdate($id, array $data)
    {
        $row = DB::one('SELECT * FROM memories WHERE id = ?', [(int) $id]);
        if (!$row) {
            throw new \InvalidArgumentException('记忆不存在');
        }
        $content = array_key_exists('content', $data) ? trim((string) $data['content']) : $row['content'];
        if ($content === '') {
            throw new \InvalidArgumentException('内容不能为空');
        }
        $category = array_key_exists('category', $data) ? (string) $data['category'] : $row['category'];
        $importance = array_key_exists('importance', $data) ? max(1, min(5, (int) $data['importance'])) : (int) $row['importance'];
        $keywords = array_key_exists('keywords', $data) ? trim((string) $data['keywords']) : $row['keywords'];
        if ($keywords === '') {
            $keywords = implode(' ', Retriever::extractKeywords($content));
        }
        DB::exec(
            'UPDATE memories SET content = ?, keywords = ?, norm_hash = ?, category = ?, importance = ?, manual = 1, updated_at = ? WHERE id = ?',
            [$content, mb_substr($keywords, 0, 500), Deduper::hash($content), $category, $importance, DB::now(), (int) $id]
        );
    }

    public static function adminPin($id)
    {
        DB::exec('UPDATE memories SET importance = 5, manual = 1, archived = 0, updated_at = ? WHERE id = ?', [DB::now(), (int) $id]);
    }

    public static function adminToggleArchive($id)
    {
        DB::exec('UPDATE memories SET archived = 1 - archived, updated_at = ? WHERE id = ?', [DB::now(), (int) $id]);
    }

    public static function adminDelete($id)
    {
        DB::exec('UPDATE memories SET superseded_by = NULL WHERE superseded_by = ?', [(int) $id]);
        DB::exec('DELETE FROM memories WHERE id = ?', [(int) $id]);
    }

    /** 追溯替代链：向前找旧行、向后找新行 */
    public static function chain($id)
    {
        $chain = [];
        $seen = [];
        $current = DB::one('SELECT * FROM memories WHERE id = ?', [(int) $id]);
        while ($current && !isset($seen[(int) $current['id']])) {
            $seen[(int) $current['id']] = true;
            $chain[] = $current;
            $current = $current['superseded_by']
                ? DB::one('SELECT * FROM memories WHERE id = ?', [(int) $current['superseded_by']])
                : null;
        }
        // 找出所有指向链上节点的旧行
        $ids = array_map(function ($r) {
            return (int) $r['id'];
        }, $chain);
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $old = DB::all("SELECT * FROM memories WHERE superseded_by IN ($ph) ORDER BY id ASC", $ids);
            $chain = array_merge($old, $chain);
        }
        return $chain;
    }

    public static function countAll()
    {
        return (int) DB::scalar('SELECT COUNT(*) FROM memories WHERE archived = 0');
    }
}
