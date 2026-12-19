<?php
/**
 * 用量与统计。
 *
 * 所有聚合都交给 MySQL（GROUP BY DATE / SUM），PHP 只负责补零和拼装，
 * 不在应用层循环十万行。花费按模型单价分别累加，单价缺失的模型不计入总额，
 * 并在返回值里用 cost_available / unpriced_requests 告知前端「—」的原因。
 */

namespace App\Stats;

use App\Core\DB;

class UsageService
{
    public static function log(array $data)
    {
        try {
            DB::exec(
                'INSERT INTO usage_logs (session_id, message_id, model_id, model_name, is_aux, prompt_tokens, completion_tokens, total_tokens, latency_ms, first_token_ms, compacted, memory_hits, status, error_code, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    isset($data['session_id']) ? (int) $data['session_id'] : null,
                    isset($data['message_id']) ? (int) $data['message_id'] : null,
                    isset($data['model_id']) ? (int) $data['model_id'] : null,
                    mb_substr((string) ($data['model_name'] ?? ''), 0, 191),
                    !empty($data['is_aux']) ? 1 : 0,
                    (int) ($data['prompt_tokens'] ?? 0),
                    (int) ($data['completion_tokens'] ?? 0),
                    (int) ($data['total_tokens'] ?? 0),
                    (int) ($data['latency_ms'] ?? 0),
                    (int) ($data['first_token_ms'] ?? 0),
                    !empty($data['compacted']) ? 1 : 0,
                    (int) ($data['memory_hits'] ?? 0),
                    in_array($data['status'] ?? 'success', ['success', 'error', 'timeout', 'interrupted'], true) ? $data['status'] : 'success',
                    mb_substr((string) ($data['error_code'] ?? ''), 0, 64),
                    DB::now(),
                ]
            );
        } catch (\Throwable $e) {
            app_log('usage', '写入用量日志失败：' . $e->getMessage());
        }
    }

    public static function cards()
    {
        $row = DB::one(
            'SELECT
                COALESCE(SUM(l.total_tokens), 0) AS total_tokens,
                COALESCE(SUM(CASE WHEN DATE(l.created_at) = UTC_DATE() THEN l.total_tokens ELSE 0 END), 0) AS today_tokens,
                COUNT(*) AS requests,
                COALESCE(SUM(CASE WHEN m.price_in IS NOT NULL AND m.price_out IS NOT NULL
                    THEN l.prompt_tokens / 1000000 * m.price_in + l.completion_tokens / 1000000 * m.price_out
                    ELSE 0 END), 0) AS cost,
                COALESCE(SUM(CASE WHEN m.price_in IS NULL OR m.price_out IS NULL THEN 1 ELSE 0 END), 0) AS unpriced_requests
             FROM usage_logs l
             LEFT JOIN models m ON m.id = l.model_id'
        );
        return [
            'total_tokens' => (int) $row['total_tokens'],
            'today_tokens' => (int) $row['today_tokens'],
            'sessions' => (int) DB::scalar('SELECT COUNT(*) FROM sessions'),
            'messages' => (int) DB::scalar('SELECT COUNT(*) FROM messages WHERE role <> ?', ['system']),
            'memories' => (int) DB::scalar('SELECT COUNT(*) FROM memories WHERE archived = 0'),
            'cost' => (float) $row['cost'],
            'cost_available' => (int) $row['unpriced_requests'] === 0 || (float) $row['cost'] > 0,
            'unpriced_requests' => (int) $row['unpriced_requests'],
        ];
    }

    /** 每日 token（近 N 天，补零） */
    public static function daily($days)
    {
        $days = max(1, (int) $days);
        $from = gmdate('Y-m-d 00:00:00', time() - ($days - 1) * 86400);
        $rows = DB::all(
            'SELECT DATE(created_at) AS d,
                    SUM(prompt_tokens) AS prompt_tokens,
                    SUM(completion_tokens) AS completion_tokens,
                    SUM(total_tokens) AS total_tokens,
                    COUNT(*) AS requests
             FROM usage_logs
             WHERE created_at >= ?
             GROUP BY DATE(created_at)
             ORDER BY d ASC',
            [$from]
        );
        $map = [];
        foreach ($rows as $r) {
            $map[$r['d']] = $r;
        }
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = gmdate('Y-m-d', time() - $i * 86400);
            $out[] = [
                'date' => $date,
                'prompt_tokens' => isset($map[$date]) ? (int) $map[$date]['prompt_tokens'] : 0,
                'completion_tokens' => isset($map[$date]) ? (int) $map[$date]['completion_tokens'] : 0,
                'total_tokens' => isset($map[$date]) ? (int) $map[$date]['total_tokens'] : 0,
                'requests' => isset($map[$date]) ? (int) $map[$date]['requests'] : 0,
            ];
        }
        return $out;
    }

    /** 按模型占比 Top6 + 其他 */
    public static function byModel($days)
    {
        $days = max(1, (int) $days);
        $from = gmdate('Y-m-d 00:00:00', time() - ($days - 1) * 86400);
        $rows = DB::all(
            "SELECT COALESCE(m.display_name, NULLIF(l.model_name, ''), '未知模型') AS name,
                    SUM(l.total_tokens) AS tokens
             FROM usage_logs l
             LEFT JOIN models m ON m.id = l.model_id
             WHERE l.created_at >= ?
             GROUP BY name
             ORDER BY tokens DESC",
            [$from]
        );
        $total = 0;
        foreach ($rows as $r) {
            $total += (int) $r['tokens'];
        }
        $top = array_slice($rows, 0, 6);
        $other = 0;
        foreach (array_slice($rows, 6) as $r) {
            $other += (int) $r['tokens'];
        }
        $out = [];
        foreach ($top as $r) {
            $out[] = ['name' => $r['name'], 'tokens' => (int) $r['tokens'], 'ratio' => $total > 0 ? (int) $r['tokens'] / $total : 0];
        }
        if ($other > 0) {
            $out[] = ['name' => '其他', 'tokens' => $other, 'ratio' => $total > 0 ? $other / $total : 0];
        }
        return $out;
    }

    public static function health($days)
    {
        $days = max(1, (int) $days);
        $from = gmdate('Y-m-d 00:00:00', time() - ($days - 1) * 86400);
        $row = DB::one(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(compacted), 0) AS compacted,
                    COALESCE(SUM(CASE WHEN memory_hits > 0 THEN 1 ELSE 0 END), 0) AS memory_hits,
                    COALESCE(AVG(CASE WHEN first_token_ms > 0 THEN first_token_ms END), 0) AS avg_first_token,
                    COALESCE(SUM(CASE WHEN status <> 'success' THEN 1 ELSE 0 END), 0) AS failures
             FROM usage_logs WHERE created_at >= ?",
            [$from]
        );
        $total = max(1, (int) $row['total']);
        return [
            'compact_count' => (int) $row['compacted'],
            'memory_hit_rate' => round((int) $row['memory_hits'] / $total, 4),
            'avg_first_token_ms' => (int) round((float) $row['avg_first_token']),
            'failure_rate' => round((int) $row['failures'] / $total, 4),
        ];
    }

    public static function recent($limit = 20)
    {
        $limit = max(1, min(100, (int) $limit));
        return DB::all(
            'SELECT l.*, s.title AS session_title
             FROM usage_logs l
             LEFT JOIN sessions s ON s.id = l.session_id
             ORDER BY l.id DESC LIMIT ' . $limit
        );
    }

    public static function totalLogs()
    {
        return (int) DB::scalar('SELECT COUNT(*) FROM usage_logs');
    }
}
