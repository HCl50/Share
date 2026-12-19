<?php
/**
 * 外观设置：主题预设 / 深浅模式 / 强调色。
 *
 * 即时生效靠前端 localStorage + html[data-theme]；这里只负责跨设备持久化到 DB。
 */

namespace App\Admin;

use App\Auth\OwnerAuth;
use App\Core\CSRF;
use App\Core\DB;
use App\Core\Response;
use App\Core\View;
use App\Model\ModelRepo;

class ThemeController
{
    public const PRESETS = ['ink', 'graphite', 'indigo', 'sand', 'pine', 'sakura'];
    public const MODES = ['system', 'light', 'dark'];

    public function index()
    {
        OwnerAuth::requireLogin();
        $settings = ModelRepo::settings(true);
        View::render('admin/appearance', [
            'csrf' => CSRF::token(),
            'settings' => $settings,
            'presets' => self::PRESETS,
            'theme' => [
                'preset' => $settings['theme_preset'],
                'mode' => $settings['theme_mode'],
                'accent' => $settings['accent_color'],
            ],
        ]);
    }

    public function save()
    {
        OwnerAuth::requireLogin();
        $input = json_input();
        if (!$input && !empty($_POST)) {
            $input = $_POST;
        }
        $preset = (string) ($input['theme_preset'] ?? 'ink');
        $mode = (string) ($input['theme_mode'] ?? 'system');
        $accent = (string) ($input['accent_color'] ?? '#16181d');

        if (!in_array($preset, self::PRESETS, true)) {
            $preset = 'ink';
        }
        if (!in_array($mode, self::MODES, true)) {
            $mode = 'system';
        }
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $accent)) {
            $accent = '#16181d';
        }

        DB::exec('UPDATE settings SET theme_preset = ?, theme_mode = ?, accent_color = ?, updated_at = ? WHERE id = 1', [
            $preset, $mode, strtolower($accent), DB::now(),
        ]);
        ModelRepo::settings(true);
        Response::json(['ok' => true, 'theme' => ['preset' => $preset, 'mode' => $mode, 'accent' => strtolower($accent)]]);
    }
}
