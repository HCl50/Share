<?php
/**
 * 本地 token 估算（不调用 API 数 token，避免每轮多一次网络往返）。
 *
 * 启发式：
 *  - 中日韩字符按 1 字 ≈ 1 token（BPE 对中文通常是 1~2 字/token，这里取值偏保守，
 *    宁可高估提前压缩，也不要低估导致 413）；
 *  - 其它字符按 3.6 字符 ≈ 1 token；
 *  - 每条消息额外 4 token 的结构开销。
 */

namespace App\Chat;

class TokenEstimator
{
    public static function text($text)
    {
        $text = (string) $text;
        if ($text === '') {
            return 0;
        }
        $cjk = preg_match_all('/[\x{3040}-\x{30ff}\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}\x{ac00}-\x{d7af}\x{ff00}-\x{ffef}]/u', $text);
        $cjk = $cjk === false ? 0 : $cjk;
        $otherChars = max(0, mb_strlen($text, 'UTF-8') - $cjk);
        return (int) ceil($cjk + $otherChars / 3.6);
    }

    public static function messages(array $messages)
    {
        $total = 3;
        foreach ($messages as $m) {
            $content = isset($m['content']) ? $m['content'] : '';
            if (is_array($content)) {
                // 兼容多段 content（本项目纯文本，仅防御）
                $content = json_encode($content, JSON_UNESCAPED_UNICODE);
            }
            $total += 4 + self::text($content);
        }
        return $total;
    }

    public static function request(array $messages)
    {
        return self::messages($messages) + 8;
    }

    /** 上下文窗口（模型未配置时给 32k 兜底） */
    public static function window(array $model)
    {
        $w = isset($model['context_window']) ? (int) $model['context_window'] : 0;
        return $w > 0 ? $w : 32768;
    }

    public static function ratio($tokens, array $model)
    {
        return $tokens / max(1, self::window($model));
    }
}
