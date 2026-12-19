<?php
/**
 * 数据总览：指标卡 + 3 图 + 健康度 + 明细，全部走 SQL 聚合。
 */

namespace App\Admin;

use App\Auth\OwnerAuth;
use App\Core\CSRF;
use App\Core\Response;
use App\Core\View;
use App\Model\ModelRepo;
use App\Stats\DailyAggregator;
use App\Stats\UsageService;

class StatsController
{
    public function index()
    {
        OwnerAuth::requireLogin();
        $settings = ModelRepo::settings(true);
        View::render('admin/stats', [
            'csrf' => CSRF::token(),
            'theme' => [
                'preset' => $settings['theme_preset'],
                'mode' => $settings['theme_mode'],
                'accent' => $settings['accent_color'],
            ],
        ]);
    }

    public function data()
    {
        OwnerAuth::requireLogin();
        $range = isset($_GET['range']) ? (int) $_GET['range'] : 30;
        if (!in_array($range, [7, 30, 90], true)) {
            $range = 30;
        }
        DailyAggregator::maybeAggregate();

        Response::json([
            'range' => $range,
            'cards' => UsageService::cards(),
            'daily' => UsageService::daily($range),
            'by_model' => UsageService::byModel($range),
            'health' => UsageService::health($range),
            'recent' => UsageService::recent(20),
        ]);
    }
}
