<?php
/**
 * API Key 加密存储。
 *
 * 使用 sodium_crypto_secretbox（XSalsa20-Poly1305）：
 *  - 24 字节随机 nonce 每次加密重新生成，与密文一起 base64 存储；
 *  - 密钥来自 .env 的 APP_ENCRYPTION_KEY（32 字节 base64），绝不入库；
 *  - 这样即使数据库被拖走，没有 .env 也解不出 sk-... 原文。
 */

namespace App\Core;

class Sodium
{
    private static function key()
    {
        $raw = Config::required('APP_ENCRYPTION_KEY');
        $key = base64_decode($raw, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('APP_ENCRYPTION_KEY 必须是 32 字节密钥的 base64 编码');
        }
        return $key;
    }

    public static function encrypt($plain)
    {
        if ($plain === null || $plain === '') {
            return null;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox((string) $plain, $nonce, self::key());
        return base64_encode($nonce . $cipher);
    }

    public static function decrypt($encoded)
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, self::key());
        return $plain === false ? null : $plain;
    }

    /** 只展示 sk-****abcd，任何接口都不回显原文 */
    public static function mask($plain)
    {
        if ($plain === null || $plain === '') {
            return '';
        }
        $len = strlen($plain);
        $tail = $len > 4 ? substr($plain, -4) : '';
        $head = strpos($plain, 'sk-') === 0 ? 'sk-' : substr($plain, 0, 2);
        return $head . '****' . $tail;
    }
}
