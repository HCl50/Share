-- =====================================================================
-- 私人 AI 聊天站 · 初始化迁移 001_init.sql
-- 目标：MySQL 5.7 / InnoDB / utf8mb4_unicode_ci
-- 时间统一以 UTC 的 DATETIME 存储（应用层 date_default_timezone_set('UTC')）
--
-- 注意事项（中文检索能否命中的关键）：
--   1. memories 的 FULLTEXT 必须带 WITH PARSER ngram，否则中文按整句切词，
--      MATCH ... AGAINST 几乎永远命中不了。
--   2. 服务端 my.cnf 需要 ngram_token_size=2 并重启 MySQL。
--   3. 若目标环境无法启用 ngram（如托管型 MySQL 禁用了 parser），
--      应用层会探测并自动降级为 LIKE 检索，不会报错。
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- 主人（全站只有一行，id 恒为 1）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `owner` (
  `id` TINYINT UNSIGNED NOT NULL,
  `password_hash` VARCHAR(255) DEFAULT NULL,
  `password_updated_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 通行密钥
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `webauthn_credentials` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `credential_id` VARBINARY(255) NOT NULL COMMENT '浏览器返回的 rawId 原始字节',
  `public_key` BLOB NOT NULL COMMENT 'COSE 编码公钥原始字节',
  `user_handle` VARBINARY(64) NOT NULL DEFAULT '' COMMENT 'WebAuthn user.id',
  `sign_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `name` VARCHAR(64) NOT NULL DEFAULT '通行密钥',
  `transports` VARCHAR(128) NOT NULL DEFAULT '' COMMENT 'JSON 数组',
  `aaguid` CHAR(36) NOT NULL DEFAULT '00000000-0000-0000-0000-000000000000',
  `suspicious` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'signCount 回退或不变时置 1',
  `created_at` DATETIME NOT NULL,
  `last_used_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_credential_id` (`credential_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 全局设置（单行，id 恒为 1）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `settings` (
  `id` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `system_prompt` LONGTEXT NOT NULL,
  `system_prompt_version` INT UNSIGNED NOT NULL DEFAULT 1,
  `system_prompt_updated_at` DATETIME DEFAULT NULL,
  `site_name` VARCHAR(100) NOT NULL DEFAULT '',
  `default_model_id` BIGINT UNSIGNED DEFAULT NULL,
  `aux_model_id` BIGINT UNSIGNED DEFAULT NULL,
  `title_model_id` BIGINT UNSIGNED DEFAULT NULL,
  `base_url` VARCHAR(512) NOT NULL DEFAULT '',
  `api_key_encrypted` TEXT DEFAULT NULL COMMENT 'sodium_crypto_secretbox 密文（base64）',
  `request_timeout` INT UNSIGNED NOT NULL DEFAULT 300,
  `theme_preset` VARCHAR(32) NOT NULL DEFAULT 'ink',
  `theme_mode` VARCHAR(16) NOT NULL DEFAULT 'system',
  `accent_color` CHAR(7) NOT NULL DEFAULT '#16181d',
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 模型列表
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `models` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `model_id` VARCHAR(191) NOT NULL,
  `display_name` VARCHAR(191) NOT NULL,
  `context_window` INT UNSIGNED NOT NULL DEFAULT 32768,
  `supports_reasoning` TINYINT(1) NOT NULL DEFAULT 0,
  `price_in` DECIMAL(10,4) DEFAULT NULL COMMENT '美元 / 百万输入 token，NULL 表示未知',
  `price_out` DECIMAL(10,4) DEFAULT NULL COMMENT '美元 / 百万输出 token，NULL 表示未知',
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_model_id` (`model_id`),
  KEY `idx_enabled_sort` (`enabled`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 会话
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sessions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(200) NOT NULL DEFAULT '新会话',
  `summary` MEDIUMTEXT DEFAULT NULL COMMENT 'L2 滚动摘要',
  `summary_updated_at` DATETIME DEFAULT NULL,
  `pinned` TINYINT(1) NOT NULL DEFAULT 0,
  `compact_fail_count` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_updated` (`pinned`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 消息（parent_id 形成分支树；compacted=1 表示已折叠但仍可展开）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `messages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `session_id` BIGINT UNSIGNED NOT NULL,
  `parent_id` BIGINT UNSIGNED DEFAULT NULL,
  `role` ENUM('system','user','assistant') NOT NULL,
  `content` LONGTEXT NOT NULL,
  `model_id` BIGINT UNSIGNED DEFAULT NULL,
  `prompt_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
  `completion_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
  `compacted` TINYINT(1) NOT NULL DEFAULT 0,
  `interrupted` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_session_id` (`session_id`, `id`),
  KEY `idx_parent` (`parent_id`),
  FULLTEXT KEY `ft_messages` (`content`) WITH PARSER ngram
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- L3 长期记忆
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `memories` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `content` TEXT NOT NULL,
  `keywords` VARCHAR(512) NOT NULL DEFAULT '',
  `norm_hash` CHAR(40) NOT NULL COMMENT '归一化内容的 sha1，一级去重',
  `category` ENUM('profile','preference','fact','project','correction') NOT NULL DEFAULT 'fact',
  `source_session_id` BIGINT UNSIGNED DEFAULT NULL,
  `source_message_id` BIGINT UNSIGNED DEFAULT NULL,
  `importance` TINYINT UNSIGNED NOT NULL DEFAULT 3,
  `superseded_by` BIGINT UNSIGNED DEFAULT NULL,
  `archived` TINYINT(1) NOT NULL DEFAULT 0,
  `manual` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=主人手动新增/编辑，自动流程不得覆盖',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  `last_used_at` DATETIME DEFAULT NULL,
  `use_count` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_hash` (`norm_hash`),
  KEY `idx_cat` (`category`, `archived`),
  KEY `idx_last_used` (`last_used_at`),
  KEY `idx_superseded` (`superseded_by`),
  FULLTEXT KEY `ft_mem` (`content`, `keywords`) WITH PARSER ngram
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 请求用量日志
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `usage_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `session_id` BIGINT UNSIGNED DEFAULT NULL,
  `message_id` BIGINT UNSIGNED DEFAULT NULL,
  `model_id` BIGINT UNSIGNED DEFAULT NULL,
  `model_name` VARCHAR(191) NOT NULL DEFAULT '',
  `is_aux` TINYINT(1) NOT NULL DEFAULT 0,
  `prompt_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
  `completion_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
  `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `first_token_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `compacted` TINYINT(1) NOT NULL DEFAULT 0,
  `memory_hits` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('success','error','timeout','interrupted') NOT NULL DEFAULT 'success',
  `error_code` VARCHAR(64) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_model_created` (`model_id`, `created_at`),
  KEY `idx_session` (`session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 按天预聚合（usage_logs 超 10 万行后启用；DailyAggregator 写入）
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `usage_daily` (
  `date` DATE NOT NULL,
  `model_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `prompt_tokens` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `completion_tokens` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `requests` INT UNSIGNED NOT NULL DEFAULT 0,
  `cost` DECIMAL(12,4) NOT NULL DEFAULT 0,
  PRIMARY KEY (`date`, `model_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 登录尝试
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip` VARCHAR(45) NOT NULL DEFAULT '',
  `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
  `success` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
