<?php
/**
 * OpenAI 兼容端点的 SSE 流式读取。
 *
 * 为什么不用 openai-php/client：流式需要逐块拿到 delta 并立刻 flush 给前端，
 * 第三方 SDK 往往把整个响应缓冲后才返回，做不到「首字即达」。这里直接用
 * curl 的 WRITEFUNCTION，按行解析 `data: {...}`，每块立即回调。
 *
 * 中断策略：shouldAbort 回调在每块数据后触发（检查连接是否断开、是否有人
 * 点了「停止」），返回 true 即让 curl 以写入错误中止，已收到的内容保留。
 */

namespace App\Model;

class CurlStream
{
    private $url;
    private $headers;
    private $body;
    private $timeout;
    private $connectTimeout = 10;

    private $buffer = '';
    private $content = '';
    private $reasoning = '';
    private $usage = null;
    private $finishReason = null;
    private $aborted = false;
    private $done = false;
    private $httpStatus = 0;
    private $errorBody = '';
    private $streamError = null;

    /** @var callable|null */
    private $onDelta = null;
    /** @var callable|null */
    private $onUsage = null;
    /** @var callable|null */
    private $shouldAbort = null;

    public function __construct($url, array $headers, array $body, $timeout)
    {
        $this->url = $url;
        $this->headers = $headers;
        $this->body = $body;
        $this->timeout = (int) $timeout;
    }

    public function onDelta(callable $cb)
    {
        $this->onDelta = $cb;
        return $this;
    }

    public function onUsage(callable $cb)
    {
        $this->onUsage = $cb;
        return $this;
    }

    public function shouldAbort(callable $cb)
    {
        $this->shouldAbort = $cb;
        return $this;
    }

    public function run()
    {
        $ch = curl_init($this->url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $this->headers,
            CURLOPT_POSTFIELDS => json_encode($this->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $this->httpStatus = (int) $m[1];
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) {
                if ($this->httpStatus >= 400) {
                    // 错误响应一般是 JSON，先攒起来，结束后统一抛
                    $this->errorBody .= $chunk;
                    return strlen($chunk);
                }
                $this->buffer .= $chunk;
                $this->consumeBuffer();
                if ($this->shouldAbort !== null && call_user_func($this->shouldAbort)) {
                    $this->aborted = true;
                    return 0; // 触发 CURLE_WRITE_ERROR，中断传输
                }
                return strlen($chunk);
            },
        ]);

        curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($this->httpStatus >= 400) {
            throw self::mapHttpError($this->httpStatus, $this->errorBody);
        }
        if ($errno === 28) {
            throw new ApiException('上游响应超时，请稍后重试或缩短上下文', 'timeout', 0, true);
        }
        if ($errno === 23 && $this->aborted) {
            // 主动中断：正常返回已收到内容
        } elseif ($errno !== 0) {
            throw new ApiException('连接上游失败：' . $error, 'network_error', 0, true);
        }
        if ($this->streamError !== null) {
            throw $this->streamError;
        }

        $this->consumeBuffer(true);

        return [
            'content' => $this->content,
            'reasoning' => $this->reasoning,
            'usage' => $this->usage,
            'finish_reason' => $this->finishReason,
            'aborted' => $this->aborted,
            'done' => $this->done,
        ];
    }

    public function abort()
    {
        $this->aborted = true;
    }

    private function consumeBuffer($flushTail = false)
    {
        while (($pos = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $pos);
            $this->buffer = substr($this->buffer, $pos + 1);
            $this->handleLine(rtrim($line, "\r"));
        }
        if ($flushTail && trim($this->buffer) !== '') {
            $this->handleLine(rtrim($this->buffer, "\r"));
            $this->buffer = '';
        }
    }

    private function handleLine($line)
    {
        if ($line === '' || (isset($line[0]) && $line[0] === ':')) {
            return; // 心跳或注释
        }
        if (strpos($line, 'data:') !== 0) {
            return;
        }
        $payload = trim(substr($line, 5));
        if ($payload === '') {
            return;
        }
        if ($payload === '[DONE]') {
            $this->done = true;
            return;
        }
        $json = json_decode($payload, true);
        if (!is_array($json)) {
            return;
        }
        if (isset($json['error'])) {
            $msg = is_array($json['error']) ? (string) ($json['error']['message'] ?? '上游返回错误') : (string) $json['error'];
            $this->streamError = new ApiException($msg, 'upstream_error', 0, false);
            return;
        }
        if (isset($json['usage']) && is_array($json['usage'])) {
            $this->usage = $json['usage'];
            if ($this->onUsage !== null) {
                call_user_func($this->onUsage, $this->usage);
            }
        }
        if (!isset($json['choices'][0]) || !is_array($json['choices'][0])) {
            return;
        }
        $choice = $json['choices'][0];
        if (!empty($choice['finish_reason'])) {
            $this->finishReason = (string) $choice['finish_reason'];
        }
        $delta = isset($choice['delta']) && is_array($choice['delta']) ? $choice['delta'] : [];
        $text = isset($delta['content']) ? (string) $delta['content'] : '';
        if (!empty($delta['reasoning_content'])) {
            $this->reasoning .= (string) $delta['reasoning_content'];
        }
        if ($text !== '') {
            $this->content .= $text;
            if ($this->onDelta !== null) {
                call_user_func($this->onDelta, $text);
            }
        }
    }

    public static function mapHttpError($status, $body)
    {
        $raw = json_decode((string) $body, true);
        $message = '上游返回 HTTP ' . $status;
        $code = 'upstream_error';
        if (is_array($raw) && isset($raw['error'])) {
            if (is_array($raw['error'])) {
                $message = (string) ($raw['error']['message'] ?? $message);
                $code = (string) ($raw['error']['code'] ?? $raw['error']['type'] ?? $code);
            } else {
                $message = (string) $raw['error'];
            }
        }
        if ($status === 401 || $status === 403) {
            $message = 'API Key 无效或无权限（HTTP ' . $status . '）';
            $code = 'invalid_api_key';
        } elseif ($status === 404) {
            $message = '接口地址或模型不存在（HTTP 404），请检查 Base URL 与模型 ID';
            $code = 'not_found';
        } elseif ($status === 413) {
            $message = '上下文过长，上游拒绝请求（HTTP 413），已尝试自动裁剪';
            $code = 'prompt_too_long';
        } elseif ($status === 429) {
            $message = '上游限流，请稍后再试（HTTP 429）';
            $code = 'rate_limited';
        } elseif ($status >= 500) {
            $message = '上游服务异常（HTTP ' . $status . '），请稍后重试';
            $code = 'upstream_unavailable';
        }
        return new ApiException($message, $code, $status, $status >= 500 || $status === 429);
    }
}
