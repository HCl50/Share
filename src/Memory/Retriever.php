<?php
/**
 * L3 记忆检索（每轮发消息前同步执行，纯 SQL + 规则，不调模型时 <20ms）。
 *
 * 三路召回：
 *  1) 关键词路：MATCH ... AGAINST BOOLEAN（ngram）；检测不到 ngram 时自动降级 LIKE；
 *  2) 常驻路：category=profile 无条件注入（最多 5 条），保证「主人是谁」永不丢失；
 *  3) 近期高频路：7 天内 last_used_at 且 use_count≥2 的 Top-3。
 *
 * 打分：0.45*相关度 + 0.25*重要性 + 0.20*时间衰减 + 0.10*使用频次。
 * 候选 >6 条才调 aux 模型重排（3 秒超时即回落规则分），省 token。
 */

namespace App\Memory;

use App\Core\DB;

class Retriever
{
    public const TOP_N = 8;

    private const STOPWORDS = [
        '的', '了', '是', '在', '我', '你', '他', '她', '它', '们', '和', '与', '及', '或', '就', '都', '也', '还',
        '要', '会', '能', '可以', '这个', '那个', '怎么', '什么', '为什么', '如何', '请', '帮', '一下', '现在',
        '然后', '但是', '因为', '所以', '如果', '已经', '一个', '我们', '你们', '他们', '自己', '这里', '那里',
        '时候', '问题', '需要', '觉得', '知道', '想', '做', '用', '说', '看', '好', '吧', '吗', '呢', '啊', '呀',
        'the', 'a', 'an', 'and', 'or', 'of', 'to', 'in', 'on', 'for', 'with', 'is', 'are', 'was', 'were',
        'be', 'been', 'it', 'this', 'that', 'these', 'those', 'i', 'you', 'he', 'she', 'we', 'they', 'my',
        'your', 'do', 'does', 'did', 'how', 'what', 'why', 'can', 'could', 'should', 'would', 'please',
        'help', 'me', 'about', 'from', 'at', 'as', 'by', 'not', 'no', 'yes',
    ];

    private static $fulltextSupported = null;

    /** 纯本地关键词提取，3-8 个 */
    public static function extractKeywords($text)
    {
        $text = (string) $text;
        $keywords = [];
        if (preg_match_all('/[A-Za-z][A-Za-z0-9_\-\.\+#]{1,}|[\x{4e00}-\x{9fff}]{2,}/u', $text, $m)) {
            foreach ($m[0] as $raw) {
                $word = trim($raw);
                $lower = mb_strtolower($word, 'UTF-8');
                if (in_array($lower, self::STOPWORDS, true)) {
                    continue;
                }
                if (preg_match('/^[A-Za-z]/', $word)) {
                    if (strlen($word) >= 2) {
                        $keywords[$lower] = true;
                    }
                    continue;
                }
                // 中文长片段：整段 + 2 字切片，兼顾召回与查询长度
                if (mb_strlen($word) <= 6) {
                    $keywords[$word] = true;
                } else {
                    $chars = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
                    $len = count($chars);
                    for ($i = 0; $i < $len - 1; $i += 2) {
                        $bigram = $chars[$i] . $chars[$i + 1];
                        if (!in_array($bigram, self::STOPWORDS, true)) {
                            $keywords[$bigram] = true;
                        }
                    }
                }
            }
        }
        $list = array_keys($keywords);
        // 优先保留较长的词（信息量更大）
        usort($list, function ($a, $b) {
            return mb_strlen($b) <=> mb_strlen($a);
        });
        return array_slice($list, 0, 8);
    }

    public static function retrieve($query)
    {
        $keywords = self::extractKeywords($query);
        $merged = [];

        // ---- 路 1：关键词 ----
        $keywordRows = [];
        if ($keywords) {
            $keywordRows = self::keywordSearch($keywords);
        }
        foreach ($keywordRows as $row) {
            $id = (int) $row['id'];
            $row['_rel'] = isset($row['relevance']) ? (float) $row['relevance'] : 0.6;
            $merged[$id] = $row;
        }

        // ---- 路 2：常驻 profile ----
        $profile = DB::all(
            "SELECT * FROM memories WHERE category = 'profile' AND archived = 0 AND superseded_by IS NULL
             ORDER BY importance DESC, last_used_at DESC, id DESC LIMIT 5"
        );
        foreach ($profile as $row) {
            $id = (int) $row['id'];
            if (!isset($merged[$id])) {
                $row['_rel'] = 0.7;
                $merged[$id] = $row;
            }
        }

        // ---- 路 3：近期高频 ----
        $recent = DB::all(
            'SELECT * FROM memories WHERE archived = 0 AND superseded_by IS NULL
             AND last_used_at IS NOT NULL AND last_used_at >= ? AND use_count >= 2
             ORDER BY use_count DESC, last_used_at DESC LIMIT 3',
            [gmdate('Y-m-d H:i:s', time() - 7 * 86400)]
        );
        foreach ($recent as $row) {
            $id = (int) $row['id'];
            if (!isset($merged[$id])) {
                $row['_rel'] = 0.5;
                $merged[$id] = $row;
            }
        }

        if (!$merged) {
            return [];
        }

        // ---- 规则打分 ----
        $maxRel = 0.0001;
        foreach ($merged as $row) {
            $maxRel = max($maxRel, (float) $row['_rel']);
        }
        $now = time();
        foreach ($merged as $id => $row) {
            $relNorm = min(1.0, ((float) $row['_rel']) / $maxRel);
            $importance = max(1, min(5, (int) $row['importance'])) / 5;
            $created = strtotime($row['created_at'] . ' UTC');
            $days = max(0, ($now - $created) / 86400);
            $recency = exp(-log(2) * $days / 30);
            $freq = min(((int) $row['use_count']) / 10, 1);
            $merged[$id]['_score'] = 0.45 * $relNorm + 0.25 * $importance + 0.20 * $recency + 0.10 * $freq;
        }

        // ---- 条件重排 ----
        $list = array_values($merged);
        if (count($list) > 6) {
            $scores = Reranker::rerank($query, $list, 3);
            if ($scores) {
                $kept = [];
                foreach ($list as $row) {
                    $id = (int) $row['id'];
                    $s = isset($scores[$id]) ? (int) $scores[$id] : 0;
                    if ($s >= 2) {
                        $row['_rerank'] = $s;
                        $kept[] = $row;
                    }
                }
                if ($kept) {
                    $list = $kept;
                }
            }
        }

        // profile 记忆永远优先保留
        usort($list, function ($a, $b) {
            $pa = $a['category'] === 'profile' ? 1 : 0;
            $pb = $b['category'] === 'profile' ? 1 : 0;
            if ($pa !== $pb) {
                return $pb <=> $pa;
            }
            $sa = isset($a['_rerank']) ? $a['_rerank'] : $a['_score'];
            $sb = isset($b['_rerank']) ? $b['_rerank'] : $b['_score'];
            return $sb <=> $sa;
        });

        $final = array_slice($list, 0, self::TOP_N);
        self::markUsed($final);
        return $final;
    }

    private static function keywordSearch(array $keywords)
    {
        if (self::supportsFulltext()) {
            // BOOLEAN MODE：+ 表示必须包含；先 AND 提升精度，空结果再放宽为 OR
            $and = implode(' ', array_map(function ($k) {
                return '+' . self::cleanTerm($k);
            }, $keywords));
            try {
                $rows = DB::all(
                    "SELECT *, MATCH(content, keywords) AGAINST (? IN BOOLEAN MODE) AS relevance
                     FROM memories
                     WHERE archived = 0 AND superseded_by IS NULL
                       AND MATCH(content, keywords) AGAINST (? IN BOOLEAN MODE)
                     ORDER BY relevance DESC LIMIT 10",
                    [$and, $and]
                );
                if ($rows) {
                    return $rows;
                }
                $or = implode(' ', array_map(function ($k) {
                    return self::cleanTerm($k);
                }, $keywords));
                return DB::all(
                    "SELECT *, MATCH(content, keywords) AGAINST (? IN BOOLEAN MODE) AS relevance
                     FROM memories
                     WHERE archived = 0 AND superseded_by IS NULL
                       AND MATCH(content, keywords) AGAINST (? IN BOOLEAN MODE)
                     ORDER BY relevance DESC LIMIT 10",
                    [$or, $or]
                );
            } catch (\Throwable $e) {
                app_log('memory', 'FULLTEXT 查询失败，降级 LIKE：' . $e->getMessage());
                self::$fulltextSupported = false;
            }
        }

        // 降级：多关键词 LIKE OR 查询（能命中中文，只是慢）
        $where = [];
        $params = [];
        foreach ($keywords as $k) {
            $where[] = '(content LIKE ? OR keywords LIKE ?)';
            $like = '%' . self::escapeLike($k) . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sql = 'SELECT * FROM memories WHERE archived = 0 AND superseded_by IS NULL AND ('
            . implode(' OR ', $where)
            . ') ORDER BY importance DESC, use_count DESC LIMIT 10';
        return DB::all($sql, $params);
    }

    /** 探测 memories 表是否真的启用了 ngram parser（托管 MySQL 可能没有） */
    public static function supportsFulltext()
    {
        if (self::$fulltextSupported !== null) {
            return self::$fulltextSupported;
        }
        try {
            $row = DB::one('SHOW CREATE TABLE memories');
            $sql = '';
            if ($row) {
                foreach ($row as $k => $v) {
                    if (stripos((string) $k, 'Create Table') !== false) {
                        $sql = (string) $v;
                        break;
                    }
                }
            }
            self::$fulltextSupported = $sql !== '' && stripos($sql, 'ngram') !== false;
        } catch (\Throwable $e) {
            self::$fulltextSupported = false;
        }
        return self::$fulltextSupported;
    }

    private static function cleanTerm($term)
    {
        // BOOLEAN MODE 的保留符号必须去掉，否则查询语法错误
        return str_replace(['+', '-', '>', '<', '(', ')', '~', '*', '"', '@'], ' ', $term);
    }

    private static function escapeLike($term)
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    private static function markUsed(array $rows)
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['id'];
        }
        if (!$ids) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([DB::now()], $ids);
        DB::exec("UPDATE memories SET use_count = use_count + 1, last_used_at = ? WHERE id IN ($placeholders)", $params);
    }

    public static function formatBlock(array $rows)
    {
        if (!$rows) {
            return '';
        }
        $labels = [
            'profile' => '档案',
            'preference' => '偏好',
            'fact' => '事实',
            'project' => '项目',
            'correction' => '纠正',
        ];
        $lines = [];
        foreach ($rows as $row) {
            $label = isset($labels[$row['category']]) ? $labels[$row['category']] : '记忆';
            $date = substr((string) $row['created_at'], 0, 10);
            $lines[] = '[记忆] ' . $date . ' · ' . $label . '：' . $row['content'];
        }
        return implode("\n", $lines);
    }
}
