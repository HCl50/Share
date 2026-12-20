<?php
/**
 * OpenAI 兼容 API 客户端（Base URL 可配置，兼容 DeepSeek / 通义 / 豆包 / vLLM）。
 *
 * 约定：
 *  - 所有请求走 /v1 前缀（配置里写不写 /v1 都行，这里统一归一化）；
 *  - 非流式请求失败重试 1 次，指数退避；流式由 CurlStream 自行处理中断；
 *  - 错误统一抛 ApiException，由上层转成可读提示。
 */

namespace App\Model;

class OpenAIClient
{
    private $baseUrl;
    private $apiKey;
    private $timeout;

    public function __construct($baseUrl, $apiKey, $timeout = 300)
    {
        $base = rtrim(trim((string) $baseUrl), '/');
        if ($base === '') {
            throw new ApiException('尚未配置 Base URL，请先到「设置 → API」填写', 'missing_base_url');
        }
        // 允许用户填到 /v1 或直接填根路径
        $base = preg_replace('#/v1(/chat/completions|/models)?$#', '', $base);
        $this->baseUrl = rtrim($base, '/') . '/v1';
        $this->apiKey = (string) $apiKey;
        $this->timeout = max(10, (int) $timeout);
    }

    public static function fromSettings()
    {
        $s = ModelRepo::settings(true);
        if (!$s) {
            throw new ApiException('尚未完成初始化', 'not_initialized');
        }
        return new self($s['base_url'], ModelRepo::apiKey(), (int) $s['request_timeout']);
    }

    private function headers()
    {
        $h = ['Content-Type: application/json', 'Accept: application/json'];
        if ($this->apiKey !== '') {
            $h[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        return $h;
    }

    /**
     * 非流式对话。
     * @return array{content:string,usage:array,finish_reason:string,raw:array}
     */
    public function chat(array $payload, $retry = true)
    {
        $payload['stream'] = false;
        unset($payload['stream_options']);
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                return $this->request($this->baseUrl . '/chat/completions', $payload);
            } catch (ApiException $e) {
                if (!$retry || $attempt >= 2 || !$e->retryable) {
                    throw $e;
                }
                usleep((int) (1000000 * pow(2, $attempt - 1)));
            }
        }
    }

    private function request($url, array $payload)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $this->headers(),
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno === 28) {
            throw new ApiException('上游响应超时', 'timeout', 0, true);
        }
        if ($errno !== 0) {
            throw new ApiException('连接上游失败：' . $error, 'network_error', 0, true);
        }
        if ($status >= 400) {
            throw CurlStream::mapHttpError($status, (string) $body);
        }
        $json = json_decode((string) $body, true);
        if (!is_array($json)) {
            throw new ApiException('上游返回了无法解析的内容', 'bad_response', $status, true);
        }
        if (isset($json['error'])) {
            $err = $json['error'];
            $msg = is_array($err) ? (string) ($err['message'] ?? '上游错误') : (string) $err;
            throw new ApiException($msg, 'upstream_error', $status, false);
        }
        $content = '';
        $message = isset($json['choices'][0]['message']) && is_array($json['choices'][0]['message'])
            ? $json['choices'][0]['message'] : [];
        if (isset($message['content'])) {
            $rawContent = $message['content'];
            if (is_string($rawContent)) {
                $content = $rawContent;
            } elseif (is_array($rawContent)) {
                // 兼容多段内容返回：[{type:"text", text:"..."}]
                foreach ($rawContent as $part) {
                    if (is_string($part)) {
                        $content .= $part;
                    } elseif (is_array($part)) {
                        if (isset($part['text']) && is_string($part['text'])) {
                            $content .= $part['text'];
                        } elseif (isset($part['content']) && is_string($part['content'])) {
                            $content .= $part['content'];
                        }
                    }
                }
            }
        }
        return [
            'content' => $content,
            'usage' => isset($json['usage']) && is_array($json['usage']) ? $json['usage'] : [],
            'finish_reason' => isset($json['choices'][0]['finish_reason']) ? (string) $json['choices'][0]['finish_reason'] : '',
            'raw' => $json,
        ];
    }

    /**
     * 流式对话。
     * @param array $payload 必须含 model/messages
     * @return array CurlStream::run() 的返回值
     */
    public function stream(array $payload, callable $onDelta, ?callable $onUsage = null, ?callable $shouldAbort = null)
    {
        $payload['stream'] = true;
        $payload['stream_options'] = ['include_usage' => true];
        $stream = new CurlStream($this->baseUrl . '/chat/completions', $this->headers(), $payload, $this->timeout);
        $stream->onDelta($onDelta);
        if ($onUsage !== null) {
            $stream->onUsage($onUsage);
        }
        if ($shouldAbort !== null) {
            $stream->shouldAbort($shouldAbort);
        }
        return $stream->run();
    }

    /** 拉取模型列表 */
    public function listModels()
    {
        $ch = curl_init($this->baseUrl . '/models');
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $this->headers(),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => min(60, $this->timeout),
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($errno !== 0) {
            throw new ApiException('无法连接模型列表接口，请检查 Base URL 与网络', 'network_error', 0, false);
        }
        if ($status >= 400) {
            throw CurlStream::mapHttpError($status, (string) $body);
        }
        $json = json_decode((string) $body, true);
        if (!is_array($json) || !isset($json['data']) || !is_array($json['data'])) {
            throw new ApiException('模型列表格式不符合 OpenAI 规范', 'bad_response', $status, false);
        }
        return array_values(array_filter($json['data'], function ($m) {
            return is_array($m) && !empty($m['id']);
        }));
    }

    /** 便捷：用辅助模型做一次性文本生成（记忆抽取 / 去重 / 重排 / 摘要） */
    public static function auxComplete($system, $user, $timeout = 30, $maxTokens = 1200)
    {
        list($aux, $fallback) = ModelRepo::auxModel();
        $res = self::completeWithModel($aux, $system, $user, $timeout, $maxTokens);
        $res['aux_fallback'] = $fallback;
        return $res;
    }

    /** 用指定模型做一次性文本生成（辅助任务 / 会话标题生成等） */
    public static function completeWithModel($model, $system, $user, $timeout = 30, $maxTokens = 1200, $retry = true)
    {
        if (!$model) {
            throw new ApiException('尚未配置可用模型', 'no_model');
        }
        $client = self::fromSettings();
        $client->timeout = max(5, (int) $timeout);
        $started = microtime(true);
        $res = $client->chat([
            'model' => $model['model_id'],
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'temperature' => 0.2,
            'max_tokens' => (int) $maxTokens,
        ], $retry);
        $res['model_row'] = $model;

        // 辅助性质调用同样计入用量（is_aux=1），否则设置页「估算花费」会偏低
        $usage = isset($res['usage']) && is_array($res['usage']) ? $res['usage'] : [];
        $promptTokens = isset($usage['prompt_tokens']) ? (int) $usage['prompt_tokens'] : \App\Chat\TokenEstimator::messages([['content' => $system], ['content' => $user]]);
        $completionTokens = isset($usage['completion_tokens']) ? (int) $usage['completion_tokens'] : \App\Chat\TokenEstimator::text($res['content']);
        \App\Stats\UsageService::log([
            'model_id' => (int) ($model['id'] ?? 0),
            'model_name' => $model['model_id'],
            'is_aux' => 1,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $promptTokens + $completionTokens,
            'latency_ms' => (int) round((microtime(true) - $started) * 1000),
            'first_token_ms' => 0,
            'status' => 'success',
        ]);

        return $res;
    }

    public function setQuickTimeout($seconds)
    {
        $this->timeout = max(3, (int) $seconds);
    }
}
