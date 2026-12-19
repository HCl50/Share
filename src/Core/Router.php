<?php
/**
 * 极简路由。
 *
 * 设计取舍：不引入 Symfony Router，因为路由表只有 30 来条、没有中间件栈；
 * 用 {id} 占位 + 正则即可，匹配后把参数按顺序传给控制器方法。
 */

namespace App\Core;

class Router
{
    /** @var array<int,array{method:string,pattern:string,regex:string,handler:callable|array}> */
    private $routes = [];

    public function get($pattern, $handler)
    {
        $this->add('GET', $pattern, $handler);
        return $this;
    }

    public function post($pattern, $handler)
    {
        $this->add('POST', $pattern, $handler);
        return $this;
    }

    public function patch($pattern, $handler)
    {
        $this->add('PATCH', $pattern, $handler);
        return $this;
    }

    public function delete($pattern, $handler)
    {
        $this->add('DELETE', $pattern, $handler);
        return $this;
    }

    public function add($method, $pattern, $handler)
    {
        $regex = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[^/]+)', $pattern);
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
        ];
    }

    public function dispatch($method, $path)
    {
        $method = strtoupper($method);
        $path = '/' . trim(parse_url($path, PHP_URL_PATH) ?: '/', '/');
        if ($path === '/') {
            $path = '/';
        }

        $allowed = [];
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $m)) {
                continue;
            }
            if ($route['method'] !== $method) {
                $allowed[$route['method']] = true;
                continue;
            }
            $args = [];
            foreach ($m as $k => $v) {
                if (!is_int($k)) {
                    $args[] = $v;
                }
            }
            $handler = $route['handler'];
            if (is_array($handler)) {
                if (is_object($handler[0])) {
                    return call_user_func_array([$handler[0], $handler[1]], $args);
                }
                $controller = new $handler[0]();
                return call_user_func_array([$controller, $handler[1]], $args);
            }
            return call_user_func_array($handler, $args);
        }

        if ($allowed) {
            Response::error('方法不被允许', 'method_not_allowed', 405);
            return;
        }
        if (Response::wantsJson()) {
            Response::error('接口不存在', 'not_found', 404);
        } else {
            Response::html('<!doctype html><meta charset="utf-8"><title>404</title>'
                . '<div style="font:15px/1.6 -apple-system,\'PingFang SC\',sans-serif;max-width:560px;margin:15vh auto;padding:0 24px">'
                . '<h1 style="font-size:18px">404</h1><p>页面不存在。</p></div>', 404);
        }
    }
}
