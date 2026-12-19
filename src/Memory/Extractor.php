<?php
/**
 * L3 记忆抽取器。
 *
 * 只在「跨会话仍然有用」时才写入长期记忆，因此提示词明确排除寒暄、
 * 一次性问答与临时情绪。输出严格 JSON 数组；解析失败重试 1 次，
 * 再失败就丢弃本轮（只记 warning），绝不影响用户聊天。
 */

namespace App\Memory;

use App\Model\ApiException;
use App\Model\OpenAIClient;

class Extractor
{
    private const CATEGORIES = ['profile', 'preference', 'fact', 'project', 'correction'];

    public static function extract(array $transcript, $systemPromptSummary = '')
    {
        $system = "你是一个长期记忆抽取器。你只抽取「跨会话仍然有用」的稳定信息，"
            . "忽略寒暄、一次性问答、临时情绪和助手自己的观点。\n"
            . "输出必须是严格的 JSON 数组（不要 markdown 代码块、不要解释），元素格式：\n"
            . "{\"content\":\"一句话事实\",\"keywords\":\"空格分隔的关键词\",\"category\":\"profile|preference|fact|project|correction\",\"importance\":1-5}\n"
            . "要求：\n"
            . "1. content 用陈述句、第三人称指代主人，例如「主人偏好用 Python 而非 PHP 写脚本」。\n"
            . "2. 一条只表达一个事实，最多 5 条；没有值得记的就输出 []。\n"
            . "3. 主人明确纠正（「我其实用的是 X 不是 Y」）时 category 必须是 correction，并在 content 中写明新事实。\n"
            . "4. importance：1=可有可无，3=一般有用，5=核心身份/长期项目约束。\n";

        $user = "当前全局 system prompt 摘要：\n" . mb_substr((string) $systemPromptSummary, 0, 800) . "\n\n"
            . "最近对话（JSON）：\n" . json_encode($transcript, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n\n请输出 JSON 数组。";

        try {
            $res = OpenAIClient::auxComplete($system, $user, 30, 800);
            $items = self::parse($res['content']);
        } catch (ApiException $e) {
            app_log('memory', '抽取调用失败：' . $e->getMessage());
            return [];
        } catch (\Throwable $e) {
            app_log('memory', '抽取解析失败，准备重试：' . $e->getMessage());
            try {
                $res = OpenAIClient::auxComplete(
                    $system,
                    $user . "\n\n上一次输出无法解析（" . $e->getMessage() . "）。请只输出合法 JSON 数组。",
                    30,
                    800
                );
                $items = self::parse($res['content']);
            } catch (\Throwable $e2) {
                app_log('memory', '抽取重试仍失败，丢弃本轮：' . $e2->getMessage());
                return [];
            }
        }

        $clean = [];
        foreach ($items as $item) {
            if (!is_array($item) || empty($item['content']) || !is_string($item['content'])) {
                continue;
            }
            $content = trim($item['content']);
            if ($content === '' || mb_strlen($content) > 300) {
                continue;
            }
            $category = isset($item['category']) ? (string) $item['category'] : 'fact';
            if (!in_array($category, self::CATEGORIES, true)) {
                $category = 'fact';
            }
            $importance = isset($item['importance']) ? (int) $item['importance'] : 3;
            $importance = max(1, min(5, $importance));
            $keywords = isset($item['keywords']) && is_string($item['keywords'])
                ? trim(preg_replace('/\s+/u', ' ', $item['keywords']))
                : '';
            $clean[] = [
                'content' => $content,
                'keywords' => mb_substr($keywords, 0, 500),
                'category' => $category,
                'importance' => $importance,
            ];
            if (count($clean) >= 5) {
                break;
            }
        }
        return $clean;
    }

    /** 容忍模型输出 ```json 包裹或前后废话 */
    private static function parse($text)
    {
        $text = trim((string) $text);
        if ($text === '') {
            throw new \RuntimeException('空响应');
        }
        $start = strpos($text, '[');
        $end = strrpos($text, ']');
        if ($start === false || $end === false || $end <= $start) {
            throw new \RuntimeException('没有找到 JSON 数组');
        }
        $json = substr($text, $start, $end - $start + 1);
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new \RuntimeException(json_last_error_msg());
        }
        return $data;
    }
}
