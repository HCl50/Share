<?php
/**
 * 记忆去重（无 Embedding 方案的核心）。
 *
 * 为什么用 Jaccard 而不是向量：
 *  - 单人站的记忆量级通常只有几百条，没必要引入 embedding 服务与向量库；
 *  - 中文按 2-gram 切分后的集合 Jaccard 对「同义改写」有不错的召回，
 *    再叠加一次便宜的 LLM 判定（SAME/UPDATE/DIFF）即可把误判压下去；
 *  - 三级策略花钱从少到多：hash → Jaccard 候选 → LLM 判定。
 */

namespace App\Memory;

use App\Model\OpenAIClient;

class Deduper
{
    private const FILLERS = [
        '嗯', '啊', '呃', '哦', '就是', '其实', '反正', '然后', '那个', '这个',
        '我觉得', '我想', '可能是', '应该是', '大概', '差不多',
    ];

    /** 归一化：去语气词、统一标点、英文小写、压缩空白 */
    public static function normalize($text)
    {
        $text = mb_strtolower(trim((string) $text), 'UTF-8');
        foreach (self::FILLERS as $f) {
            $text = str_replace($f, '', $text);
        }
        // 统一中英文标点为空格，再做空白压缩
        $text = preg_replace('/[[:punct:]\x{3001}\x{3002}\x{FF0C}\x{FF1F}\x{FF01}\x{FF1A}\x{FF1B}\x{300C}\x{300D}\x{300E}\x{300F}\x{FF08}\x{FF09}\x{3010}\x{3011}\x{300A}\x{300B}\x{201C}\x{201D}\x{2018}\x{2019}\x{2026}\x{2014}\x{2013}]+/u', ' ', $text);
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim($text);
    }

    public static function hash($text)
    {
        return sha1(self::normalize($text));
    }

    /** 2-gram 集合（中文按字，英文按词） */
    public static function grams($text)
    {
        $norm = self::normalize($text);
        $set = [];

        // 英文/标识符按词
        if (preg_match_all('/[a-z0-9_\-\.\+#]{2,}/u', $norm, $m)) {
            foreach ($m[0] as $word) {
                $set['w:' . $word] = true;
            }
        }
        // 中文连续片段按 2-gram
        if (preg_match_all('/[\x{4e00}-\x{9fff}]+/u', $norm, $m2)) {
            foreach ($m2[0] as $run) {
                $chars = preg_split('//u', $run, -1, PREG_SPLIT_NO_EMPTY);
                $len = count($chars);
                if ($len === 1) {
                    $set['c:' . $chars[0]] = true;
                    continue;
                }
                for ($i = 0; $i < $len - 1; $i++) {
                    $set['c:' . $chars[$i] . $chars[$i + 1]] = true;
                }
            }
        }
        return array_keys($set);
    }

    public static function jaccard($a, $b)
    {
        $ga = self::grams($a);
        $gb = self::grams($b);
        if (!$ga || !$gb) {
            return 0.0;
        }
        $sa = array_flip($ga);
        $intersection = 0;
        foreach ($gb as $g) {
            if (isset($sa[$g])) {
                $intersection++;
            }
        }
        $union = count($ga) + count($gb) - $intersection;
        return $union > 0 ? $intersection / $union : 0.0;
    }

    /**
     * 从现有记忆中找相似候选（≥0.55，Top 3）。
     * @return array<int,array{row:array,similarity:float}>
     */
    public static function candidates($content, array $rows)
    {
        $scored = [];
        foreach ($rows as $row) {
            $sim = self::jaccard($content, $row['content']);
            if ($sim >= 0.55) {
                $scored[] = ['row' => $row, 'similarity' => $sim];
            }
        }
        usort($scored, function ($a, $b) {
            return $b['similarity'] <=> $a['similarity'];
        });
        return array_slice($scored, 0, 3);
    }

    /**
     * 三级判定：SAME / UPDATE / DIFF。失败时保守返回 DIFF（宁可多一条，不丢信息）。
     */
    public static function decide(array $newItem, array $candidates)
    {
        if (!$candidates) {
            return 'DIFF';
        }
        if (($newItem['category'] ?? '') === 'correction') {
            return 'UPDATE'; // 主人显式纠正，强制替代
        }

        $lines = [];
        foreach ($candidates as $i => $c) {
            $lines[] = ($i + 1) . '. ' . $c['row']['content'];
        }
        $system = "你是记忆去重判定器。比较「新记忆」与「已有记忆」，只输出一个词：\n"
            . "SAME：表达同一事实（可刷新使用时间，不新增）；\n"
            . "UPDATE：新记忆修正/替代了旧记忆（旧的要作废）；\n"
            . "DIFF：是不同事实，可以并存。\n"
            . "不要输出任何解释。";
        $user = "新记忆：" . $newItem['content'] . "\n\n已有记忆：\n" . implode("\n", $lines) . "\n\n判定：";
        try {
            $res = OpenAIClient::auxComplete($system, $user, 15, 10);
            $answer = strtoupper(trim(strip_tags((string) $res['content'])));
            if (strpos($answer, 'SAME') !== false && strpos($answer, 'DIFF') === false) {
                // 防止 "NOT SAME" 之类误判
                return 'SAME';
            }
            if (strpos($answer, 'UPDATE') !== false) {
                return 'UPDATE';
            }
            return 'DIFF';
        } catch (\Throwable $e) {
            app_log('memory', '去重判定失败，按 DIFF 处理：' . $e->getMessage());
            return 'DIFF';
        }
    }
}
