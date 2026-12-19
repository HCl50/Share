<?php
/**
 * 配置加载器。
 *
 * 为什么自己解析 .env：本项目允许 Composer 装 vlucas/phpdotenv，但
 * 「仅密码 + 无依赖」也要能跑起来，因此这里自带一个 40 行的解析器作为兜底，
 * 存在 vendor/autoload.php 时优先用 phpdotenv（两者语义一致：不覆盖已有环境变量）。
 */

namespace App\Core;

class Config
{
    /** @var array<string,string> */
    private static $values = [];
    private static $loaded = false;

    public static function load($file)
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;

        if (class_exists('Dotenv\\Dotenv') && is_file($file)) {
            try {
                $dotenv = \Dotenv\Dotenv::createImmutable(dirname($file), basename($file));
                $dotenv->safeLoad();
            } catch (\Throwable $e) {
                self::parseFile($file);
            }
        } elseif (is_file($file)) {
            self::parseFile($file);
        }

        // phpdotenv 默认写 $_ENV/$_SERVER，不写 getenv，这里统一收敛到内部数组
        foreach (self::envKeys() as $key) {
            $v = getenv($key);
            if ($v === false) {
                $v = isset($_ENV[$key]) ? $_ENV[$key] : (isset($_SERVER[$key]) ? $_SERVER[$key] : null);
            }
            if ($v !== false && $v !== null && $v !== '') {
                self::$values[$key] = (string) $v;
            }
        }
    }

    private static function envKeys()
    {
        return [
            'APP_ENV', 'APP_URL', 'APP_ENCRYPTION_KEY', 'APP_TIMEZONE',
            'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS',
            'SESSION_NAME', 'SESSION_LIFETIME',
            'RP_ID', 'RP_NAME', 'TRUSTED_ORIGINS',
            'LOG_DIR', 'STORAGE_DIR',
        ];
    }

    private static function parseFile($file)
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            $val = trim(substr($line, $pos + 1));
            if ($val !== '' && ($val[0] === '"' || $val[0] === "'")) {
                $quote = $val[0];
                $val = trim($val, $quote);
            } else {
                // 行尾注释
                $hash = strpos($val, ' #');
                if ($hash !== false) {
                    $val = rtrim(substr($val, 0, $hash));
                }
            }
            if (!isset(self::$values[$key])) {
                self::$values[$key] = $val;
            }
        }
    }

    public static function get($key, $default = null)
    {
        if (array_key_exists($key, self::$values)) {
            return self::$values[$key];
        }
        $v = getenv($key);
        if (($v === false || $v === '') && isset($_ENV[$key])) {
            $v = $_ENV[$key];
        }
        return ($v === false || $v === null || $v === '') ? $default : $v;
    }

    public static function required($key)
    {
        $v = self::get($key);
        if ($v === null || $v === '') {
            throw new \RuntimeException('缺少必需的环境变量：' . $key . '（请检查 .env）');
        }
        return $v;
    }

    public static function db()
    {
        return [
            'host' => self::get('DB_HOST', '127.0.0.1'),
            'port' => (int) self::get('DB_PORT', 3306),
            'name' => self::get('DB_NAME', 'ai_chat'),
            'user' => self::get('DB_USER', 'root'),
            'pass' => self::get('DB_PASS', ''),
        ];
    }

    /** 站点根 URL，如 https://chat.example.com */
    public static function appUrl()
    {
        return rtrim((string) self::get('APP_URL', 'http://localhost:8000'), '/');
    }

    /** 站点 origin（scheme://host[:port]），WebAuthn 严格校验用 */
    public static function origin()
    {
        $parts = parse_url(self::appUrl());
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return 'http://localhost';
        }
        $origin = $parts['scheme'] . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }
        return $origin;
    }

    /** rpId 必须是裸域名（不带 scheme / 端口 / 路径），localhost 例外 */
    public static function rpId()
    {
        $configured = self::get('RP_ID');
        if ($configured) {
            return $configured;
        }
        $host = parse_url(self::appUrl(), PHP_URL_HOST);
        return $host ?: 'localhost';
    }

    public static function rpName()
    {
        return (string) self::get('RP_NAME', '私人助手');
    }

    /** 允许的 origin 白名单（严格相等比较，含协议与端口） */
    public static function trustedOrigins()
    {
        $raw = (string) self::get('TRUSTED_ORIGINS', '');
        $list = [];
        if ($raw !== '') {
            foreach (explode(',', $raw) as $item) {
                $item = rtrim(trim($item), '/');
                if ($item !== '') {
                    $list[] = $item;
                }
            }
        }
        if (!$list) {
            $list[] = self::origin();
        }
        return array_values(array_unique($list));
    }

    public static function logDir()
    {
        return (string) self::get('LOG_DIR', dirname(__DIR__, 2) . '/storage/logs');
    }

    public static function storageDir()
    {
        return (string) self::get('STORAGE_DIR', dirname(__DIR__, 2) . '/storage');
    }

    public static function sessionName()
    {
        return (string) self::get('SESSION_NAME', 'ai_owner_session');
    }

    public static function isHttps()
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        return parse_url(self::appUrl(), PHP_URL_SCHEME) === 'https';
    }
}
