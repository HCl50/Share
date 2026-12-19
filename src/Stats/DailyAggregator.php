<?php
/**
 * 按天预聚合。
 *
 * 写入时机：每次打开数据总览页时检查 usage_logs 行数，>10 万才触发，
 * 每次只重算「昨天 + 今天」两天（数据可能还在增长），用 INSERT ... ON DUPLICATE KEY
 * 保证幂等，不在请求链路里做全量重算。
 */

namespace App\Stats;

use App\Core\DB;

class DailyAggregator
{
    public const THRESHOLD = 100000;

    public static function maybeAggregate()
    {
        if (UsageService::totalLogs() <= self::THRESHOLD) {
            return false;
        }
        self::aggregateDay(gmdate('Y-m-d', time() - 86400));
        self::aggregateDay(gmdate('Y-m-d'));
        return true;
    }

    public static function aggregateDay($date)
    {
        $start = $date . ' 00:00:00';
        $end = gmdate('Y-m-d 00:00:00', strtotime($date . ' UTC') + 86400);
        $rows = DB::all(
            'SELECT l.model_id,
                    COALESCE(SUM(l.prompt_tokens), 0) AS prompt_tokens,
                    COALESCE(SUM(l.completion_tokens), 0) AS completion_tokens,
                    COUNT(*) AS requests,
                    COALESCE(SUM(CASE WHEN m.price_in IS NOT NULL AND m.price_out IS NOT NULL
                        THEN l.prompt_tokens / 1000000 * m.price_in + l.completion_tokens / 1000000 * m.price_out
                        ELSE 0 END), 0) AS cost
             FROM usage_logs l
             LEFT JOIN models m ON m.id = l.model_id
             WHERE l.created_at >= ? AND l.created_at < ?
             GROUP BY l.model_id',
            [$start, $end]
        );
        foreach ($rows as $r) {
            DB::exec(
                'INSERT INTO usage_daily (date, model_id, prompt_tokens, completion_tokens, requests, cost)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE prompt_tokens = VALUES(prompt_tokens), completion_tokens = VALUES(completion_tokens),
                    requests = VALUES(requests), cost = VALUES(cost)',
                [
                    $date,
                    (int) ($r['model_id'] ?? 0),
                    (int) $r['prompt_tokens'],
                    (int) $r['completion_tokens'],
                    (int) $r['requests'],
                    (float) $r['cost'],
                ]
            );
        }
    }
}
