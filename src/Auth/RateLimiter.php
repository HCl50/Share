<?php
/**
 * 登录失败限流。
 *
 * 单人站的密码是唯一凭证，因此策略比多用户站更严：
 *  - 全局（不区分 IP）10 分钟内失败 5 次 → 锁定 15 分钟；
 *  - 第 6 次起额外指数退避 sleep(min(2^(n-5), 8)) 秒，拖慢脚本爆破；
 *  - 锁定期间即使密码正确也直接拒绝；
 *  - 每次尝试都落库（含成功），后台可查最近 50 条。
 */

namespace App\Auth;

use App\Core\DB;

class RateLimiter
{
    public const WINDOW_SECONDS = 600;
    public const MAX_FAILURES = 5;
    public const LOCK_SECONDS = 900;

    public static function status()
    {
        $since = gmdate('Y-m-d H:i:s', time() - self::WINDOW_SECONDS);
        $failures = (int) DB::scalar(
            'SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND created_at >= ?',
            [$since]
        );

        $locked = false;
        $retryAfter = 0;
        if ($failures >= self::MAX_FAILURES) {
            $lastFail = DB::scalar(
                'SELECT MAX(created_at) FROM login_attempts WHERE success = 0 AND created_at >= ?',
                [$since]
            );
            if ($lastFail) {
                $unlockAt = strtotime($lastFail . ' UTC') + self::LOCK_SECONDS;
                if ($unlockAt > time()) {
                    $locked = true;
                    $retryAfter = $unlockAt - time();
                }
            }
        }

        return [
            'failures' => $failures,
            'locked' => $locked,
            'retry_after' => $retryAfter,
            'sleep' => self::backoffSeconds($failures),
        ];
    }

    /** 第 6 次起：2^(n-5) 秒，最多 8 秒 */
    public static function backoffSeconds($failures)
    {
        $attempt = $failures + 1;
        if ($attempt <= 5) {
            return 0;
        }
        return (int) min(pow(2, $attempt - 5), 8);
    }

    public static function record($success)
    {
        DB::exec(
            'INSERT INTO login_attempts (ip, user_agent, success, created_at) VALUES (?, ?, ?, ?)',
            [self::ip(), mb_substr((string) (isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : ''), 0, 255), $success ? 1 : 0, DB::now()]
        );
    }

    public static function ip()
    {
        return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    }

    public static function recent($limit = 50)
    {
        $limit = max(1, min(200, (int) $limit));
        return DB::all('SELECT * FROM login_attempts ORDER BY id DESC LIMIT ' . $limit);
    }
}
