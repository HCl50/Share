<?php
/**
 * PDO 单例。
 *
 * 统一设置：
 *  - ERRMODE_EXCEPTION：任何 SQL 错误都抛异常，由上层转为友好提示；
 *  - ATTR_EMULATE_PREPARES=false：真正的服务端预处理，杜绝 SQL 注入；
 *  - SET NAMES utf8mb4：保证中文与 emoji 存取正确（连接级必须显式设置，
 *    否则即使表是 utf8mb4，客户端仍按 latin1 解释字符串）。
 */

namespace App\Core;

use PDO;

class DB
{
    /** @var PDO|null */
    private static $pdo = null;

    public static function pdo()
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        $cfg = Config::db();
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $cfg['name']);
        self::$pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+00:00'",
        ]);
        return self::$pdo;
    }

    /** 便捷查询：返回全部行 */
    public static function all($sql, array $params = [])
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    /** 便捷查询：返回单行或 null */
    public static function one($sql, array $params = [])
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    /** 便捷查询：返回首列标量 */
    public static function scalar($sql, array $params = [])
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }

    /** 便捷写入：返回受影响行数 */
    public static function exec($sql, array $params = [])
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->rowCount();
    }

    public static function lastInsertId()
    {
        return (int) self::pdo()->lastInsertId();
    }

    public static function now()
    {
        return gmdate('Y-m-d H:i:s');
    }
}
