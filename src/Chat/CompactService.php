<?php
/**
 * 上下文压缩（略激进的 token 策略）。
 *
 * 触发点：估算用量 ≥ 窗口 70% 就压缩，不等超窗；≥90% 做九段式结构化摘要。
 * 顺序从轻到重：
 *   1. Snip：把早期超长 assistant 回复在「本次请求」里替换为 [内容已折叠]（不动数据库）；
 *   2. 滚动摘要：窗口外最早的若干轮交给 aux 模型生成前情提要，写回 sessions.summary，
 *      原消息标 compacted=1 但不物理删除（前端可展开）；
 *   3. Autocompact：九段式摘要 + 一条 system 消息替换整段历史；
 *   4. Reactive：上游 413/prompt_too_long 时从最早的消息反向剥离直到放得下。
 *
 * 熔断：连续失败 3 次 → 本会话停止自动压缩，只保留滑动窗口，前端显示灰色提示。
 */

namespace App\Chat;

use App\Core\DB;
use App\Model\OpenAIClient;

class CompactService
{
    public const PRE_RATIO = 0.70;
    public const HARD_RATIO = 0.90;
    public const KEEP_ROUNDS = 20;      // 至少保留最近 20 轮原文
    public const FAIL_LIMIT = 3;
    public const SUMMARY_MIN_CHARS = 400;

    /**
     * 请求前预处理。
     *
     * @param array $session 会话行
     * @param array $model 模型行
     * @param int $fixedTokens system_prompt + 记忆注入 的估算 token
     * @param array $history 数据库消息（含刚插入的 user 消息），元素含 id/role/content
     * @return array{history:array,compacted:bool,needs_summary:bool,notice:string,ratio:float}
     */
    public static function prepare(array $session, array $model, $fixedTokens, array $history)
    {
        $window = TokenEstimator::window($model);
        $protectedId = $history ? (int) $history[count($history) - 1]['id'] : 0;
        $tokens = $fixedTokens + TokenEstimator::messages($history);
        $ratio = $tokens / max(1, $window);
        $compacted = false;
        $needsSummary = false;
        $notice = '';

        $fused = (int) $session['compact_fail_count'] >= self::FAIL_LIMIT;

        if ($fused) {
            $history = self::slidingWindow($history, 10);
            $history = self::fitBudget($history, $fixedTokens, (int) ($window * 0.88));
            $notice = '本会话自动压缩已熔断（连续失败 3 次），当前使用滑动窗口保底。';
            return ['history' => $history, 'compacted' => false, 'needs_summary' => false, 'notice' => $notice, 'ratio' => $ratio];
        }

        if ($ratio >= self::HARD_RATIO) {
            $ok = self::autoCompact($session, $model, $protectedId, $history);
            if ($ok) {
                // 链上除最新一条（受保护）外都已标记 compacted，本次请求只保留这一条原文
                $history = $history ? [end($history)] : [];
                $compacted = true;
                $notice = '上下文已达窗口 90%，已自动生成结构化摘要。';
            } else {
                $history = self::slidingWindow($history, self::KEEP_ROUNDS);
                $notice = '上下文压缩失败，已临时裁剪较早消息。';
            }
        } elseif ($ratio >= self::PRE_RATIO) {
            // 70%~90%：轻量 snip + 标记「回复后做滚动摘要」
            $history = self::snip($history);
            $needsSummary = true;
            $notice = '上下文接近窗口上限，已折叠较早的长回复，并将在回复后生成滚动摘要。';
        }

        // 兜底：即使 snip 后仍超 88%，丢最早的消息（保留 system）
        $history = self::fitBudget($history, $fixedTokens, (int) ($window * 0.88));

        return ['history' => $history, 'compacted' => $compacted, 'needs_summary' => $needsSummary, 'notice' => $notice, 'ratio' => $ratio];
    }

    /** 早期超长 assistant 回复替换为占位（仅本次请求，不动 DB） */
    public static function snip(array $history)
    {
        $total = count($history);
        $keep = self::KEEP_ROUNDS * 2;
        if ($total <= $keep) {
            return $history;
        }
        $oldCount = $total - $keep;
        for ($i = 0; $i < $oldCount; $i++) {
            if ($history[$i]['role'] === 'assistant' && mb_strlen((string) $history[$i]['content']) > 600) {
                $history[$i]['content'] = '[内容已折叠]';
            }
        }
        return $history;
    }

    private static function slidingWindow(array $history, $rounds)
    {
        $keep = max(2, (int) $rounds * 2);
        if (count($history) <= $keep) {
            return $history;
        }
        return array_slice($history, -$keep);
    }

    /** 从最早的消息开始丢，直到估算不超过预算（system 消息保留） */
    private static function fitBudget(array $history, $fixedTokens, $budget)
    {
        if (!$history) {
            return $history;
        }
        $guard = 0;
        while (count($history) > 2 && ($fixedTokens + TokenEstimator::messages($history)) > $budget && $guard < 500) {
            $guard++;
            $removed = false;
            foreach ($history as $i => $row) {
                if ($row['role'] !== 'system') {
                    array_splice($history, $i, 1);
                    $removed = true;
                    break;
                }
            }
            if (!$removed) {
                break;
            }
        }
        return $history;
    }

    /**
     * 九段式结构化摘要，替换整段历史（保护最新一条用户消息）。
     */
    public static function autoCompact(array $session, array $model, $protectedId = 0, array $history = [])
    {
        try {
            $rows = [];
            if ($history) {
                // 只压缩当前活动分支（祖先链）的消息，避免把其它分支的内容混进摘要
                foreach ($history as $row) {
                    if ((int) $row['id'] < (int) $protectedId && $row['role'] !== 'system') {
                        $rows[] = ['id' => (int) $row['id'], 'role' => $row['role'], 'content' => $row['content']];
                    }
                }
            } else {
                $rows = DB::all(
                    'SELECT id, role, content FROM messages WHERE session_id = ? AND compacted = 0 AND role <> ? AND id < ? ORDER BY id ASC',
                    [(int) $session['id'], 'system', (int) $protectedId ?: PHP_INT_MAX]
                );
            }
            if (count($rows) < 4) {
                return false;
            }
            $transcript = self::transcript($rows, 14000);
            $system = "你是对话压缩器。请把下面的聊天记录压缩成一份结构化前情提要，"
                . "必须包含九段：1 目标 / 2 约束 / 3 已完成 / 4 关键决策 / 5 代码或文件变更 / "
                . "6 当前状态 / 7 待办 / 8 已知坑 / 9 用户偏好。\n"
                . "要求：宁长勿短（不少于 400 字），保留具体数字、名称、路径与约束；不要编造。\n"
                . "只输出摘要正文，不要开场白。";
            $res = OpenAIClient::auxComplete($system, $transcript, 60, 2000);
            $summary = trim((string) $res['content']);
            if (mb_strlen($summary) < 100) {
                throw new \RuntimeException('摘要过短');
            }

            $now = DB::now();
            DB::exec('INSERT INTO messages (session_id, parent_id, role, content, compacted, interrupted, created_at) VALUES (?, NULL, ?, ?, 0, 0, ?)', [
                (int) $session['id'], 'system', "[上下文摘要]\n" . $summary, $now,
            ]);
            $ids = array_map(function ($r) {
                return (int) $r['id'];
            }, $rows);
            if ($ids) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                DB::exec("UPDATE messages SET compacted = 1 WHERE id IN ($ph)", $ids);
            }
            DB::exec('UPDATE sessions SET summary = ?, summary_updated_at = ?, compact_fail_count = 0, updated_at = ? WHERE id = ?', [
                $summary, $now, $now, (int) $session['id'],
            ]);
            return true;
        } catch (\Throwable $e) {
            app_log('compact', '九段式压缩失败：' . $e->getMessage());
            self::bumpFailure((int) $session['id']);
            return false;
        }
    }

    /**
     * 滚动摘要（回复结束后异步执行）。
     * 只处理窗口外最早的消息，保留「任务 / 决策 / 未尽事项」三类。
     */
    public static function rollingSummary($sessionId, array $model)
    {
        $session = DB::one('SELECT * FROM sessions WHERE id = ?', [(int) $sessionId]);
        if (!$session) {
            return false;
        }
        if ((int) $session['compact_fail_count'] >= self::FAIL_LIMIT) {
            return false;
        }

        $rows = DB::all(
            'SELECT id, role, content FROM messages WHERE session_id = ? AND compacted = 0 ORDER BY id ASC',
            [(int) $sessionId]
        );
        $keep = self::KEEP_ROUNDS * 2;
        if (count($rows) <= $keep) {
            return false;
        }
        $old = array_slice($rows, 0, count($rows) - $keep);
        if (count($old) < 4) {
            return false;
        }

        try {
            $prev = trim((string) $session['summary']);
            $system = "你是聊天前情提要生成器。把早期对话压缩成 400-600 字的中文摘要，"
                . "必须保留三类信息：任务（要做什么）、决策（已确定的方案与原因）、未尽事项（待办与未解决的问题）。"
                . "不要编造，不要输出标题以外的解释。";
            $user = ($prev !== '' ? "已有摘要：\n" . $prev . "\n\n" : '')
                . "需要压缩的早期对话：\n" . self::transcript($old, 12000);
            $res = OpenAIClient::auxComplete($system, $user, 45, 1200);
            $summary = trim((string) $res['content']);
            if (mb_strlen($summary) < self::SUMMARY_MIN_CHARS * 0.5) {
                throw new \RuntimeException('摘要过短');
            }

            $ids = array_map(function ($r) {
                return (int) $r['id'];
            }, $old);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            DB::exec("UPDATE messages SET compacted = 1 WHERE id IN ($ph)", $ids);
            DB::exec('UPDATE sessions SET summary = ?, summary_updated_at = ?, compact_fail_count = 0 WHERE id = ?', [
                $summary, DB::now(), (int) $sessionId,
            ]);
            return true;
        } catch (\Throwable $e) {
            app_log('compact', '滚动摘要失败：' . $e->getMessage());
            self::bumpFailure((int) $sessionId);
            return false;
        }
    }

    /** 上游 413 后的反应式裁剪：从最早的消息开始剥离，直到估算低于 60% */
    public static function reactiveTrim(array $history, $fixedTokens, array $model)
    {
        $window = TokenEstimator::window($model);
        $budget = (int) ($window * 0.6);
        $history = self::fitBudget($history, $fixedTokens, $budget);
        return $history;
    }

    private static function bumpFailure($sessionId)
    {
        DB::exec('UPDATE sessions SET compact_fail_count = compact_fail_count + 1 WHERE id = ?', [(int) $sessionId]);
        $count = (int) DB::scalar('SELECT compact_fail_count FROM sessions WHERE id = ?', [(int) $sessionId]);
        if ($count === self::FAIL_LIMIT) {
            DB::exec("INSERT INTO messages (session_id, parent_id, role, content, compacted, interrupted, created_at) VALUES (?, NULL, 'system', ?, 0, 0, ?)", [
                (int) $sessionId,
                '[系统提示] 本会话自动压缩连续失败 3 次，已熔断；后续将使用滑动窗口保留最近对话。',
                DB::now(),
            ]);
        }
    }

    private static function transcript(array $rows, $maxChars)
    {
        $out = '';
        foreach ($rows as $r) {
            $text = mb_substr(trim((string) $r['content']), 0, 2000);
            $out .= '[' . $r['role'] . '] ' . $text . "\n";
            if (mb_strlen($out) >= $maxChars) {
                $out = mb_substr($out, 0, $maxChars) . "\n…（后文已截断）";
                break;
            }
        }
        return $out;
    }
}
