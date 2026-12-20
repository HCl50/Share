<?php
/**
 * SSE 流式控制器。
 *
 * 关键实现：
 *  - 先做完参数校验与上下文拼装，再发送 SSE 头：这样「没有模型/没有 Key」
 *    这类错误仍能返回标准 JSON，前端不必解析半截流；
 *  - 每收到一个 delta 就 echo + flush，PHP 端关闭 output_buffering / 清空 ob 栈，
 *    否则 Nginx 或 PHP 会攒满缓冲区才吐，首字延迟会非常难看；
 *  - 无论正常结束、用户点停止、还是上游报错，已收到的内容都会落库并标记 interrupted；
 *  - 用户停止靠 storage/sessions/stop_<id>.flag 通知流式进程（PHP-FPM 多进程间
 *    不能共享内存，文件是最简单可靠的信号）。
 */

namespace App\Chat;

use App\Core\Config;
use App\Core\DB;
use App\Core\Response;
use App\Core\Session;
use App\Memory\MemoryService;
use App\Model\ApiException;
use App\Model\ModelRepo;
use App\Model\OpenAIClient;
use App\Stats\UsageService;

class StreamController
{
    private $startedAt;
    private $firstTokenMs = 0;
    private $content = '';
    private $memoryHits = 0;
    private $compacted = false;
    private $needsSummary = false;
    private $notice = '';
    private $sessionId = 0;

    public function complete()
    {
        $input = json_input();
        $content = trim((string) ($input['content'] ?? ''));
        $sessionId = (int) ($input['session_id'] ?? 0);
        $parentId = isset($input['parent_id']) && $input['parent_id'] !== '' ? (int) $input['parent_id'] : null;

        if ($content === '') {
            Response::error('消息不能为空', 'empty_message', 422);
            return;
        }
        if (mb_strlen($content) > 20000) {
            Response::error('单条消息过长（上限 20000 字）', 'message_too_long', 422);
            return;
        }

        $model = ModelRepo::resolveForRequest($input['model_id'] ?? null);
        if (!$model) {
            Response::error('还没有可用的模型，请先到「设置 → 模型」添加', 'no_model', 400);
            return;
        }
        if (trim(ModelRepo::baseUrl()) === '') {
            Response::error('尚未配置 API Base URL，请先到「设置 → API」填写', 'missing_base_url', 400);
            return;
        }

        $session = null;
        if ($sessionId > 0) {
            $session = ChatService::session($sessionId);
            if (!$session) {
                Response::error('会话不存在', 'not_found', 404);
                return;
            }
        }
        if (!$session) {
            $session = ChatService::createSession('新会话');
            $sessionId = (int) $session['id'];
        }
        $this->sessionId = $sessionId;
        $isFirstMessage = ChatService::messageCount($sessionId) === 0;

        $userMessageId = ChatService::insertUserMessage($sessionId, $content, $parentId);
        ChatService::touchSession($sessionId);

        try {
            $context = ChatService::buildContext($sessionId, $userMessageId, $content, $model);
        } catch (\Throwable $e) {
            app_log('chat', '上下文拼装失败：' . $e->getMessage());
            Response::error('上下文准备失败，请稍后重试', 'context_failed', 500);
            return;
        }

        $this->startedAt = microtime(true);
        $this->memoryHits = $context['memory_hits'];
        $this->compacted = $context['compacted'];
        $this->needsSummary = !empty($context['notice']) && strpos($context['notice'], '滚动摘要') !== false;
        $this->notice = $context['notice'];

        $this->startStream();
        $this->emit([
            'session_id' => $sessionId,
            'user_message_id' => $userMessageId,
            'model' => ['id' => (int) $model['id'], 'name' => $model['display_name']],
            'memory_hits' => $this->memoryHits,
            'notice' => $this->notice,
            'compacted' => $this->compacted,
            'ratio' => round($context['ratio'], 4),
        ], 'meta');

        $this->runGeneration(
            $sessionId,
            $userMessageId,
            $context['messages'],
            $model,
            false,
            $this->reasoningOptions($input),
            $isFirstMessage ? $content : null
        );
    }

    /** 重试：同模型或换模型重跑，产生新的分支 */
    public function regenerate()
    {
        $input = json_input();
        $messageId = (int) ($input['message_id'] ?? 0);
        $msg = ChatService::message($messageId);
        if (!$msg) {
            Response::error('消息不存在', 'not_found', 404);
            return;
        }
        if ($msg['role'] === 'assistant') {
            $userMsg = ChatService::message((int) $msg['parent_id']);
        } else {
            $userMsg = $msg;
        }
        if (!$userMsg || $userMsg['role'] !== 'user') {
            Response::error('找不到对应的用户消息', 'invalid_message', 422);
            return;
        }

        $model = ModelRepo::resolveForRequest($input['model_id'] ?? null);
        if (!$model) {
            Response::error('还没有可用的模型', 'no_model', 400);
            return;
        }
        $sessionId = (int) $userMsg['session_id'];
        $this->sessionId = $sessionId;

        try {
            $context = ChatService::buildContext($sessionId, (int) $userMsg['id'], $userMsg['content'], $model);
        } catch (\Throwable $e) {
            app_log('chat', '重试上下文失败：' . $e->getMessage());
            Response::error('上下文准备失败，请稍后重试', 'context_failed', 500);
            return;
        }

        $this->startedAt = microtime(true);
        $this->memoryHits = $context['memory_hits'];
        $this->compacted = $context['compacted'];
        $this->needsSummary = false;
        $this->notice = $context['notice'];

        $this->startStream();
        $this->emit([
            'session_id' => $sessionId,
            'user_message_id' => (int) $userMsg['id'],
            'mode' => 'regenerate',
            'model' => ['id' => (int) $model['id'], 'name' => $model['display_name']],
            'memory_hits' => $this->memoryHits,
            'notice' => $this->notice,
            'compacted' => $this->compacted,
        ], 'meta');

        $this->runGeneration(
            $sessionId,
            (int) $userMsg['id'],
            $context['messages'],
            $model,
            true,
            $this->reasoningOptions($input),
            null
        );
    }

    /** @return array{deep:bool,effort:string} */
    private function reasoningOptions(array $input)
    {
        $deep = !empty($input['deep_thinking'])
            && !in_array($input['deep_thinking'], ['0', 0, false, 'false'], true);
        $effort = isset($input['reasoning_effort']) ? strtolower(trim((string) $input['reasoning_effort'])) : 'medium';
        if (!in_array($effort, ['low', 'medium', 'high'], true)) {
            $effort = 'medium';
        }
        return ['deep' => $deep, 'effort' => $effort];
    }

    private function runGeneration($sessionId, $parentUserId, array $messages, array $model, $isRegenerate, array $reasoning = [], $titleSource = null)
    {
        set_time_limit(600);
        $this->clearStaleStopFlag();
        $this->content = '';
        $this->firstTokenMs = 0;

        $payload = [
            'model' => $model['model_id'],
            'messages' => $messages,
            'temperature' => 0.8,
            'max_tokens' => max(512, min(8192, (int) (TokenEstimator::window($model) * 0.25))),
        ];
        if (!empty($reasoning['deep'])) {
            // OpenAI 兼容规范：思考强度 low / medium / high；未开启深度思考时不传，保持普通回复
            $payload['reasoning_effort'] = $reasoning['effort'];
        }

        $status = 'success';
        $errorCode = '';
        $usage = [];
        $attempt = 0;

        while (true) {
            $attempt++;
            try {
                $client = OpenAIClient::fromSettings();
                $result = $client->stream(
                    $payload,
                    function ($delta) {
                        if ($this->firstTokenMs === 0) {
                            $this->firstTokenMs = (int) round((microtime(true) - $this->startedAt) * 1000);
                            $this->emit(['first_token_ms' => $this->firstTokenMs], 'first_token');
                        }
                        $this->content .= $delta;
                        $this->emit(['delta' => $delta]);
                    },
                    function ($u) use (&$usage) {
                        $usage = $u;
                    },
                    function () {
                        return $this->clientAborted();
                    }
                );
                if (!empty($result['usage'])) {
                    $usage = $result['usage'];
                }
                if (!empty($result['aborted'])) {
                    $status = 'interrupted';
                }
                break;
            } catch (ApiException $e) {
                if ($e->errorCode === 'prompt_too_long' && $attempt === 1) {
                    // Reactive Compact：从最早的消息开始剥离后重试一次
                    $trimmed = CompactService::reactiveTrim($payload['messages'], 0, $model);
                    if (count($trimmed) < count($payload['messages'])) {
                        $payload['messages'] = $trimmed;
                        $this->content = '';
                        $this->firstTokenMs = 0;
                        $this->compacted = true;
                        $this->emit(['notice' => '上下文过长已自动裁剪，正在重试'], 'notice');
                        continue;
                    }
                }
                $status = $e->errorCode === 'timeout' ? 'timeout' : 'error';
                $errorCode = $e->errorCode;
                $this->emit(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], 'error');
                break;
            } catch (\Throwable $e) {
                app_log('chat', '生成失败：' . $e->getMessage());
                $status = 'error';
                $errorCode = 'server_error';
                $this->emit(['error' => ['code' => 'server_error', 'message' => '生成失败，请稍后重试']], 'error');
                break;
            }
        }

        $latencyMs = (int) round((microtime(true) - $this->startedAt) * 1000);
        if ($status === 'success' && trim($this->content) === '') {
            // 成功结束却没有任何内容：多半是上游没有按 SSE 返回，明确报错而不是存一条空消息
            $status = 'error';
            $errorCode = 'empty_response';
            $this->emit(['error' => ['code' => 'empty_response', 'message' => '上游没有返回任何内容，请检查模型与 Base URL']], 'error');
        }
        $interrupted = $status !== 'success';
        $assistantId = 0;

        if ($this->content !== '' || $status === 'success') {
            $promptTokens = isset($usage['prompt_tokens']) ? (int) $usage['prompt_tokens'] : TokenEstimator::messages($payload['messages']);
            $completionTokens = isset($usage['completion_tokens']) ? (int) $usage['completion_tokens'] : TokenEstimator::text($this->content);
            $assistantId = ChatService::insertAssistantMessage(
                $sessionId,
                $parentUserId,
                $this->content !== '' ? $this->content : '[未收到内容]',
                (int) $model['id'],
                $promptTokens,
                $completionTokens,
                $interrupted
            );
            $usage = ['prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens];
        }

        ChatService::touchSession($sessionId);

        UsageService::log([
            'session_id' => $sessionId,
            'message_id' => $assistantId ?: null,
            'model_id' => (int) $model['id'],
            'model_name' => $model['model_id'],
            'is_aux' => 0,
            'prompt_tokens' => $usage['prompt_tokens'] ?? 0,
            'completion_tokens' => $usage['completion_tokens'] ?? 0,
            'total_tokens' => ($usage['prompt_tokens'] ?? 0) + ($usage['completion_tokens'] ?? 0),
            'latency_ms' => $latencyMs,
            'first_token_ms' => $this->firstTokenMs,
            'compacted' => $this->compacted,
            'memory_hits' => $this->memoryHits,
            'status' => $status,
            'error_code' => $errorCode,
        ]);

        // 先发出 done 让前端立刻解锁输入框；标题生成在 done 之后单独推送 title 事件，
        // 避免标题模型较慢时界面一直卡在「生成中」。
        $this->emit([
            'done' => true,
            'message_id' => $assistantId,
            'interrupted' => $interrupted,
            'status' => $status,
            'usage' => $usage,
        ], 'done');

        if ($titleSource !== null && $status !== 'error') {
            // 首条用户消息生成会话标题（独立小模型）；失败自动回退首条消息文本
            try {
                ChatService::generateTitle($sessionId, $titleSource);
                $sessionAfter = ChatService::session($sessionId);
                $finalTitle = $sessionAfter ? (string) $sessionAfter['title'] : '';
                if ($finalTitle !== '') {
                    $this->emit(['session_id' => $sessionId, 'session_title' => $finalTitle], 'title');
                }
            } catch (\Throwable $e) {
                app_log('title', '标题写入失败：' . $e->getMessage());
            }
        }

        $this->emitRaw('[DONE]');

        // 先让客户端拿到收尾，再做耗时的记忆抽取 / 滚动摘要
        $this->finishRequest();

        if ($assistantId > 0 && $this->content !== '') {
            try {
                if ($this->needsSummary) {
                    CompactService::rollingSummary($sessionId, $model);
                }
                MemoryService::processExchange($sessionId, $parentUserId, $assistantId);
            } catch (\Throwable $e) {
                app_log('chat', '后处理失败：' . $e->getMessage());
            }
        }
    }

    /** 用户点停止：写信号文件，流式进程读到后中断 curl */
    public function stop()
    {
        $input = json_input();
        $sessionId = (int) ($input['session_id'] ?? 0);
        if ($sessionId <= 0) {
            Response::error('缺少会话 ID', 'invalid_request', 422);
            return;
        }
        $dir = Config::storageDir() . '/sessions';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/stop_' . $sessionId . '.flag', (string) microtime(true));
        Response::json(['ok' => true]);
    }

    private function clientAborted()
    {
        $flag = Config::storageDir() . '/sessions/stop_' . $this->sessionId . '.flag';
        if (is_file($flag)) {
            @unlink($flag);
            return true;
        }
        return connection_aborted() === 1;
    }

    private function clearStaleStopFlag()
    {
        $flag = Config::storageDir() . '/sessions/stop_' . $this->sessionId . '.flag';
        if (is_file($flag)) {
            @unlink($flag);
        }
    }

    private function startStream()
    {
        // 释放 session 锁：否则「停止」请求要等流式请求结束才能进入
        Session::close();
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: text/event-stream; charset=utf-8');
            header('Cache-Control: no-cache, no-transform');
            header('X-Accel-Buffering: no');
            header('Connection: keep-alive');
        }
        // 关闭压缩，避免 Nginx/PHP 攒包
        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
    }

    private function emit(array $payload, $event = null)
    {
        if ($event !== null) {
            echo 'event: ' . $event . "\n";
        }
        echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
        @ob_flush();
        flush();
    }

    private function emitRaw($text)
    {
        echo 'data: ' . $text . "\n\n";
        @ob_flush();
        flush();
    }

    private function finishRequest()
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }
}
