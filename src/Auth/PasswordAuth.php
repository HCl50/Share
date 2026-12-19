<?php
/**
 * 密码认证。
 *
 * - 只接受密码，没有账号名（单人站）；
 * - Argon2id 哈希；最少 12 位；
 * - 校验时先用 hash_equals 比较哈希串（常量时间），再 password_verify，
 *   避免通过响应时间差探测「密码是否存在」。
 */

namespace App\Auth;

use App\Core\DB;

class PasswordAuth
{
    public const MIN_LENGTH = 12;

    public static function hash($password)
    {
        if (mb_strlen((string) $password) < self::MIN_LENGTH) {
            throw new AuthException('密码至少需要 ' . self::MIN_LENGTH . ' 位');
        }
        if (!defined('PASSWORD_ARGON2ID')) {
            throw new AuthException('当前 PHP 未启用 Argon2id（需要 libargon2 支持），请升级/重新编译 PHP');
        }
        $hash = password_hash((string) $password, PASSWORD_ARGON2ID);
        if ($hash === false) {
            throw new AuthException('密码哈希失败，请检查 PHP 是否支持 Argon2id');
        }
        return $hash;
    }

    public static function verify($password, $storedHash)
    {
        if (!is_string($storedHash) || $storedHash === '') {
            // 不存在密码时也执行一次校验，保持耗时一致
            password_verify((string) $password, '$argon2id$v=19$m=65536,t=4,p=1$AAAAAAAAAAAAAAAAAAAAAA$AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA');
            return false;
        }
        if (!password_verify((string) $password, $storedHash)) {
            return false;
        }
        // 用存储的哈希作为盐重新派生一次，再用 hash_equals 做常量时间比较，
        // 避免外部基于字符串比较时序做探测（PHP 的 crypt 支持 argon2/bcrypt 格式）。
        $derived = @crypt((string) $password, $storedHash);
        if (is_string($derived) && $derived !== '' && $derived[0] === '$') {
            return hash_equals($storedHash, $derived);
        }
        return true;
    }

    /** 首次初始化或命令行重置 */
    public static function setPassword($password)
    {
        $hash = self::hash($password);
        $now = DB::now();
        $owner = OwnerAuth::owner();
        if ($owner === null) {
            DB::exec('INSERT INTO owner (id, password_hash, password_updated_at, created_at, updated_at) VALUES (1, ?, ?, ?, ?)', [$hash, $now, $now, $now]);
            DB::exec('INSERT IGNORE INTO settings (id, system_prompt, updated_at) VALUES (1, ?, ?)', [self::defaultSystemPrompt(), $now]);
        } else {
            DB::exec('UPDATE owner SET password_hash = ?, password_updated_at = ?, updated_at = ? WHERE id = 1', [$hash, $now, $now]);
        }
        return true;
    }

    public static function defaultSystemPrompt()
    {
        return "你是一个可信赖的私人 AI 助手，服务的对象只有一位主人。\n"
            . "请用简洁、准确、可执行的中文回答；遇到不确定的信息要明确说明。\n"
            . "记住主人长期稳定的偏好与项目背景，不要把一次性的寒暄当成记忆。";
    }
}
