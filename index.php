<?php
/**
 * 唯一入口（项目根目录，支持子文件夹部署）。
 *
 * 请求顺序：
 *   bootstrap → 解出子目录后的相对路径 → 安装向导守卫 → session →
 *   数据库可用性检查 → 初始化守卫 → CSRF → 登录守卫 → 路由
 */

require __DIR__ . '/src/Core/bootstrap.php';

use App\Admin\AuthController;
use App\Admin\ChatController;
use App\Admin\MemoryController;
use App\Admin\ModelController;
use App\Admin\PasskeyController;
use App\Admin\SettingsController;
use App\Admin\StatsController;
use App\Admin\ThemeController;
use App\Auth\OwnerAuth;
use App\Chat\StreamController;
use App\Core\CSRF;
use App\Core\DB;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Core\Url;

// Request path 去掉子目录前缀后的路由路径，例如 /share/chat → /chat
$path = Url::currentPath();

// 安装向导需要在数据库检查之前接管，否则未配置 .env 时无法进入 /install
if (($path === '/install' || $path === '/install.php') && is_file(__DIR__ . '/install.php')) {
    require __DIR__ . '/install.php';
    exit;
}

// 尚未安装（没有 .env）时，访问任何页面都引导到安装向导
if (!is_file(__DIR__ . '/.env') && is_file(__DIR__ . '/install.php')) {
    $installEntry = Url::base() . '/install.php';
    if (!headers_sent()) {
        header('Location: ' . $installEntry, true, 302);
    }
    exit;
}

Session::start();

// 通用安全响应头
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
}

// 数据库可用性：连不上时给出可读提示，而不是白屏
try {
    DB::pdo();
} catch (\Throwable $e) {
    app_log('db', '数据库连接失败：' . $e->getMessage());
    Response::fatal('数据库连接失败，请检查 .env 配置并确认已执行 migrations/001_init.sql');
    exit;
}

$publicPaths = ['/login', '/setup', '/auth/passkey/begin', '/auth/passkey/finish'];

// 未初始化：除登录/初始化/通行密钥外的任何页面都进初始化页
if (!OwnerAuth::exists() && !in_array($path, $publicPaths, true)) {
    Response::redirect('/setup');
    exit;
}

// 已初始化但尚未登录：聊天与后台一律回到登录页
if (OwnerAuth::exists() && !OwnerAuth::isLoggedIn() && (strpos($path, '/chat') === 0 || strpos($path, '/admin') === 0 || strpos($path, '/sessions') === 0 || strpos($path, '/messages') === 0 || strpos($path, '/export') === 0)) {
    if (Response::wantsJson()) {
        Response::error('请先登录', 'unauthorized', 401);
        exit;
    }
    Response::redirect('/login?next=' . rawurlencode($path));
    exit;
}

// 所有写请求校验 CSRF（含 SSE 的 POST）
CSRF::enforce();

$router = new Router();

$router->get('/', function () {
    if (!OwnerAuth::exists()) {
        Response::redirect('/setup');
        return;
    }
    Response::redirect(OwnerAuth::isLoggedIn() ? '/chat' : '/login');
});

// ---- 认证 ----
$router->get('/login', [AuthController::class, 'showLogin']);
$router->post('/login', [AuthController::class, 'login']);
$router->post('/logout', [AuthController::class, 'logout']);
$router->get('/setup', [AuthController::class, 'showSetup']);
$router->post('/setup', [AuthController::class, 'setup']);
$router->post('/auth/passkey/begin', [AuthController::class, 'passkeyBegin']);
$router->post('/auth/passkey/finish', [AuthController::class, 'passkeyFinish']);

// ---- 聊天 ----
$router->get('/chat', [ChatController::class, 'index']);
$router->get('/sessions', [ChatController::class, 'sessions']);
$router->post('/sessions', [ChatController::class, 'createSession']);
$router->patch('/sessions/{id}', [ChatController::class, 'updateSession']);
$router->delete('/sessions/{id}', [ChatController::class, 'deleteSession']);
$router->post('/sessions/{id}/clear', [ChatController::class, 'clearSession']);
$router->get('/sessions/{id}/messages', [ChatController::class, 'messages']);

$stream = new StreamController();
$router->post('/chat/complete', [$stream, 'complete']);
$router->post('/chat/stop', [$stream, 'stop']);
$router->post('/chat/regenerate', [$stream, 'regenerate']);

$router->patch('/messages/{id}', [ChatController::class, 'updateMessage']);
$router->delete('/messages/{id}', [ChatController::class, 'deleteMessage']);
$router->get('/export/{id}', [ChatController::class, 'export']);

// ---- 后台 ----
$router->get('/admin/settings', [SettingsController::class, 'index']);
$router->post('/admin/settings/system-prompt', [SettingsController::class, 'saveSystemPrompt']);
$router->post('/admin/settings/api', [SettingsController::class, 'saveApi']);
$router->post('/admin/settings/models', [SettingsController::class, 'saveModels']);
$router->post('/admin/settings/update', [SettingsController::class, 'update']);
$router->post('/admin/settings/site', [SettingsController::class, 'saveSiteName']);

$router->get('/admin/models', [ModelController::class, 'index']);
$router->post('/admin/models', [ModelController::class, 'create']);
$router->post('/admin/models/import', [ModelController::class, 'import']);
$router->patch('/admin/models/{id}', [ModelController::class, 'update']);
$router->delete('/admin/models/{id}', [ModelController::class, 'delete']);

$router->get('/admin/memories', [MemoryController::class, 'index']);
$router->post('/admin/memories', [MemoryController::class, 'create']);
$router->get('/admin/memories/{id}/chain', [MemoryController::class, 'chain']);
$router->patch('/admin/memories/{id}', [MemoryController::class, 'update']);
$router->delete('/admin/memories/{id}', [MemoryController::class, 'delete']);

$router->get('/admin/passkeys', [PasskeyController::class, 'index']);
$router->post('/admin/passkeys/register/begin', [PasskeyController::class, 'beginRegister']);
$router->post('/admin/passkeys/register/finish', [PasskeyController::class, 'finishRegister']);
$router->patch('/admin/passkeys/{id}', [PasskeyController::class, 'update']);
$router->delete('/admin/passkeys/{id}', [PasskeyController::class, 'delete']);

$router->get('/admin/appearance', [ThemeController::class, 'index']);
$router->post('/admin/appearance', [ThemeController::class, 'save']);

$router->get('/admin/stats', [StatsController::class, 'index']);
$router->get('/admin/stats/data', [StatsController::class, 'data']);

try {
    $router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $path);
} catch (\Throwable $e) {
    app_log('app', '路由执行异常：' . $e->getMessage(), [
        'path' => $path,
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    Response::fatal('服务暂时不可用，请稍后重试');
}
