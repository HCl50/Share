<?php
/**
 * 视图渲染：纯 PHP 模板，无模板引擎。
 *
 * $data 中的键被 extract 成局部变量，模板里统一用 e() 转义输出，
 * 避免 XSS。所有页面共享 partials/head.php（内含防白闪脚本）。
 */

namespace App\Core;

class View
{
    public static function e($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function render($name, array $data = [])
    {
        $file = dirname(__DIR__, 2) . '/views/' . $name . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('视图不存在：' . $name);
        }
        $data['view'] = $name;
        $data['flashes'] = Session::flashes();
        extract($data, EXTR_SKIP);
        include $file;
    }

    public static function partial($name, array $data = [])
    {
        $file = dirname(__DIR__, 2) . '/views/' . $name . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('局部视图不存在：' . $name);
        }
        extract($data, EXTR_SKIP);
        include $file;
    }

    public static function csrfField()
    {
        return CSRF::field();
    }
}
