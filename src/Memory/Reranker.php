<?php
/**
 * 记忆重排（只有候选 > 6 条时才花钱调用）。
 *
 * 超时 3 秒即放弃，回落到规则分排序；这样在弱网或上游慢时，
 * 用户不会因为「记忆重排」而多等。
 */

namespace App\Memory;

use App\Model\OpenAIClient;

class Reranker
{
    /**
     * @param array $candidates 每条至少含 id / content / score
     * @return array<int,int> id => 0-3 分
     */
    public static function rerank($query, array $candidates, $timeout = 3)
    {
        $lines = [];
        foreach ($candidates as $c) {
            $lines[] = $c['id'] . ' | ' . mb_substr($c['content'], 0, 120);
        }
        $system = "你是记忆相关性打分器。根据用户当前问题，为每条记忆打 0-3 分：\n"
            . "0=无关，1=弱相关，2=相关，3=高度相关且必须参考。\n"
            . "只输出 JSON 对象：{\"scores\":{\"记忆id\":分数}}，不要解释。";
        $user = "用户问题：\n" . mb_substr((string) $query, 0, 1500) . "\n\n候选记忆（id | 内容）：\n"
            . implode("\n", $lines) . "\n\n请输出 JSON。";

        try {
            $res = OpenAIClient::auxComplete($system, $user, $timeout, 400);
            $text = trim((string) $res['content']);
            $start = strpos($text, '{');
            $end = strrpos($text, '}');
            if ($start === false || $end === false) {
                return [];
            }
            $data = json_decode(substr($text, $start, $end - $start + 1), true);
            if (!is_array($data)) {
                return [];
            }
            if (isset($data['scores']) && is_array($data['scores'])) {
                $data = $data['scores'];
            }
            $scores = [];
            foreach ($data as $id => $score) {
                $scores[(int) $id] = max(0, min(3, (int) $score));
            }
            return $scores;
        } catch (\Throwable $e) {
            app_log('memory', '重排失败回落规则分：' . $e->getMessage());
            return [];
        }
    }
}
