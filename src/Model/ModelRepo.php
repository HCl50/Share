<?php
/**
 * 模型仓储：模型列表、默认模型、辅助模型、设置读取。
 */

namespace App\Model;

use App\Core\DB;
use App\Core\Sodium;

class ModelRepo
{
    /** @var array|null */
    private static $settings = null;

    public static function settings($reload = false)
    {
        self::ensureSettingsColumns();
        if (self::$settings === null || $reload) {
            self::$settings = DB::one('SELECT * FROM settings WHERE id = 1');
        }
        return self::$settings;
    }

    /** 兼容旧库：自动补上 site_name / title_model_id 两列（只执行一次） */
    public static function ensureSettingsColumns()
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        try {
            $rows = DB::all('SHOW COLUMNS FROM settings');
            $columns = [];
            foreach ($rows as $row) {
                if (isset($row['Field'])) {
                    $columns[$row['Field']] = true;
                }
            }
            if (!isset($columns['site_name'])) {
                DB::exec("ALTER TABLE settings ADD COLUMN site_name VARCHAR(100) NOT NULL DEFAULT '' AFTER system_prompt_updated_at");
            }
            if (!isset($columns['title_model_id'])) {
                DB::exec('ALTER TABLE settings ADD COLUMN title_model_id BIGINT UNSIGNED DEFAULT NULL AFTER aux_model_id');
            }
        } catch (\Throwable $e) {
            app_log('db', '检查 settings 列失败：' . $e->getMessage());
        }
    }

    public static function siteName()
    {
        $s = self::settings();
        $name = ($s && isset($s['site_name'])) ? trim((string) $s['site_name']) : '';
        if ($name === '') {
            $name = trim((string) \App\Core\Config::rpName());
        }
        return $name !== '' ? $name : '私人助手';
    }

    public static function all($onlyEnabled = false)
    {
        $sql = 'SELECT * FROM models' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort_order ASC, id ASC';
        return DB::all($sql);
    }

    public static function find($id)
    {
        return DB::one('SELECT * FROM models WHERE id = ?', [(int) $id]);
    }

    public static function findByModelId($modelId)
    {
        return DB::one('SELECT * FROM models WHERE model_id = ?', [(string) $modelId]);
    }

    public static function defaultModel()
    {
        $s = self::settings();
        if ($s && !empty($s['default_model_id'])) {
            $m = self::find($s['default_model_id']);
            if ($m && (int) $m['enabled'] === 1) {
                return $m;
            }
        }
        $list = self::all(true);
        return $list ? $list[0] : null;
    }

    /**
     * 辅助模型：未配置时回退默认对话模型（返回 fallback=true，设置页要提示）。
     */
    public static function auxModel()
    {
        $s = self::settings();
        $fallback = true;
        if ($s && !empty($s['aux_model_id'])) {
            $m = self::find($s['aux_model_id']);
            if ($m && (int) $m['enabled'] === 1) {
                return [$m, false];
            }
        }
        return [self::defaultModel(), $fallback];
    }

    /**
     * 会话标题生成模型：未配置时回退辅助模型，再回退默认对话模型。
     */
    public static function titleModel()
    {
        $s = self::settings();
        if ($s && !empty($s['title_model_id'])) {
            $m = self::find($s['title_model_id']);
            if ($m && (int) $m['enabled'] === 1) {
                return [$m, false];
            }
        }
        list($aux, $unused) = self::auxModel();
        return [$aux, true];
    }

    public static function resolveForRequest($requestedId)
    {
        if ($requestedId) {
            $m = self::find($requestedId);
            if ($m && (int) $m['enabled'] === 1) {
                return $m;
            }
        }
        return self::defaultModel();
    }

    public static function create(array $data)
    {
        $modelId = trim((string) ($data['model_id'] ?? ''));
        if ($modelId === '') {
            throw new \InvalidArgumentException('模型 ID 不能为空');
        }
        $now = DB::now();
        DB::exec(
            'INSERT INTO models (model_id, display_name, context_window, supports_reasoning, price_in, price_out, enabled, sort_order, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $modelId,
                trim((string) ($data['display_name'] ?? $modelId)),
                max(1024, (int) ($data['context_window'] ?? 32768)),
                !empty($data['supports_reasoning']) ? 1 : 0,
                self::priceOrNull($data['price_in'] ?? null),
                self::priceOrNull($data['price_out'] ?? null),
                isset($data['enabled']) ? (int) (bool) $data['enabled'] : 1,
                (int) ($data['sort_order'] ?? 0),
                $now,
            ]
        );
        return DB::lastInsertId();
    }

    public static function update($id, array $data)
    {
        $row = self::find($id);
        if (!$row) {
            throw new \InvalidArgumentException('模型不存在');
        }
        DB::exec(
            'UPDATE models SET display_name = ?, context_window = ?, supports_reasoning = ?, price_in = ?, price_out = ?, enabled = ?, sort_order = ? WHERE id = ?',
            [
                trim((string) ($data['display_name'] ?? $row['display_name'])),
                max(1024, (int) ($data['context_window'] ?? $row['context_window'])),
                !empty($data['supports_reasoning']) ? 1 : 0,
                self::priceOrNull(array_key_exists('price_in', $data) ? $data['price_in'] : $row['price_in']),
                self::priceOrNull(array_key_exists('price_out', $data) ? $data['price_out'] : $row['price_out']),
                isset($data['enabled']) ? (int) (bool) $data['enabled'] : (int) $row['enabled'],
                (int) ($data['sort_order'] ?? $row['sort_order']),
                (int) $id,
            ]
        );
    }

    private static function priceOrNull($value)
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        return round((float) $value, 4);
    }

    public static function delete($id)
    {
        DB::exec('DELETE FROM models WHERE id = ?', [(int) $id]);
        // 清理引用，避免设置指向已删除模型
        DB::exec('UPDATE settings SET default_model_id = NULL WHERE default_model_id = ?', [(int) $id]);
        DB::exec('UPDATE settings SET aux_model_id = NULL WHERE aux_model_id = ?', [(int) $id]);
        DB::exec('UPDATE settings SET title_model_id = NULL WHERE title_model_id = ?', [(int) $id]);
    }

    public static function setDefault($id)
    {
        DB::exec('UPDATE settings SET default_model_id = ?, updated_at = ? WHERE id = 1', [(int) $id, DB::now()]);
        self::$settings = null;
    }

    public static function setAux($id)
    {
        DB::exec('UPDATE settings SET aux_model_id = ?, updated_at = ? WHERE id = 1', [$id ? (int) $id : null, DB::now()]);
        self::$settings = null;
    }

    public static function setTitleModel($id)
    {
        self::ensureSettingsColumns();
        DB::exec('UPDATE settings SET title_model_id = ?, updated_at = ? WHERE id = 1', [$id ? (int) $id : null, DB::now()]);
        self::$settings = null;
    }

    /** 从 /v1/models 一键导入（已存在的跳过） */
    public static function importFromApi(OpenAIClient $client)
    {
        $list = $client->listModels();
        $added = 0;
        $skipped = 0;
        foreach ($list as $item) {
            $id = isset($item['id']) ? (string) $item['id'] : '';
            if ($id === '') {
                continue;
            }
            if (self::findByModelId($id)) {
                $skipped++;
                continue;
            }
            self::create([
                'model_id' => $id,
                'display_name' => $id,
                'context_window' => self::guessContextWindow($id),
                'supports_reasoning' => (strpos($id, 'reason') !== false || strpos($id, 'r1') !== false) ? 1 : 0,
                'enabled' => 1,
                'sort_order' => 100,
            ]);
            $added++;
        }
        return ['added' => $added, 'skipped' => $skipped];
    }

    /** 常见模型的上下文窗口猜测值，导入后可在界面上改 */
    private static function guessContextWindow($modelId)
    {
        $map = [
            'gpt-4o' => 128000, 'gpt-4.1' => 1047576, 'gpt-4-turbo' => 128000,
            'o1' => 200000, 'o3' => 200000, 'o4' => 200000,
            'deepseek-chat' => 65536, 'deepseek-reasoner' => 65536,
            'qwen' => 131072, 'claude' => 200000, 'gemini' => 1048576,
            'doubao' => 32768, 'moonshot' => 131072,
        ];
        foreach ($map as $k => $v) {
            if (stripos($modelId, $k) !== false) {
                return $v;
            }
        }
        return 32768;
    }

    public static function apiKey()
    {
        $s = self::settings();
        return $s ? Sodium::decrypt($s['api_key_encrypted']) : null;
    }

    public static function baseUrl()
    {
        $s = self::settings();
        return $s ? (string) $s['base_url'] : '';
    }

    public static function timeout()
    {
        $s = self::settings();
        return $s ? max(10, (int) $s['request_timeout']) : 300;
    }
}
