# 私人 AI 聊天站 · V1.0 Beta 4

单人自用的私人 AI 聊天站：一个主人、一个密码或一枚通行密钥、纯文本对话、全局长期记忆、流式输出、主题系统、数据总览。

- 后端：PHP（PDO + MySQL 5.7+），轻量原生 MVC，无框架
- 前端：原生 HTML + CSS + JavaScript，单页聊天 + SSE 流式，无构建链
- 认证：密码（Argon2id）或 Apple/系统通行密钥（WebAuthn Passkey），支持多枚
- API：OpenAI 规范（`/v1/chat/completions`、`/v1/models`），Base URL 可配置
- 记忆：无 Embedding 的三层记忆（L1 会话 / L2 滚动摘要 / L3 全局记忆）
- 对话模型与辅助模型（记忆抽取、去重、重排、摘要）可分别配置

---

## 1. 环境要求

| 项目 | 要求 |
| --- | --- |
| PHP | **8.1+**（`web-auth/webauthn-lib` 4.8 需要 8.1；业务代码本身兼容 7.4 语法，但通行密钥模块无法在 7.4 上安装依赖） |
| PHP 扩展 | `pdo_mysql`、`curl`、`mbstring`、`openssl`、`sodium`、`json`、`dom`、`intl`，并启用 **Argon2id**（libargon2） |
| MySQL | 5.7 / 8.0，InnoDB，`utf8mb4_unicode_ci`，需要 **ngram parser**（中文全文检索） |
| Web 服务器 | Nginx + PHP-FPM（推荐）；开发可用 `php -S` |
| HTTPS | 通行密钥强依赖 HTTPS + 稳定域名（`localhost` 例外） |

检查扩展：

```bash
php -m | grep -E 'pdo_mysql|curl|mbstring|openssl|sodium|intl'
php -r 'var_dump(defined("PASSWORD_ARGON2ID"));'
```

### 1.1 MySQL 启用 ngram（中文检索的关键）

在 `my.cnf` 的 `[mysqld]` 段加入：

```ini
[mysqld]
ngram_token_size=2
```

然后重启 MySQL：

```bash
sudo systemctl restart mysql
```

验证：

```sql
SHOW VARIABLES LIKE 'ngram_token_size';
SHOW CREATE TABLE memories\G
-- 必须看到 FULLTEXT KEY `ft_mem` (...) WITH PARSER ngram
```

> 托管型 MySQL 若禁用了 ngram parser，建表会失败或检索为空。代码会通过 `SHOW CREATE TABLE` 探测能力，自动降级为 `LIKE '%关键词%'` 多关键词 OR 查询，不会报错，但性能与召回会下降。
>
> 无法启用 ngram 时可手动降级建表：
>
> ```bash
> sed 's/ WITH PARSER ngram//' migrations/001_init.sql | mysql -uroot -p ai_chat
> ```
>
> `php bin/setup.php` 也内置了该降级重试：首次建表因 ngram 失败时会自动去掉 parser 再试一次。

依赖安装提示：部分 Composer 版本会把 `web-auth/webauthn-lib` 的既有安全公告当作阻断条件。若 `composer install` 被拦截，可显式执行：

```bash
composer install --no-dev --no-security-blocking --optimize-autoloader
```

并在上游发布修复版本后升级依赖；通行密钥校验依赖该库，不建议长期停留在被公告的版本。

---

## 2. 部署步骤

### 2.1 网页安装向导（推荐）

本项目**不使用 `public/` 作为运行目录**，直接以项目根目录运行，支持部署在子文件夹，例如 `https://example.com/share/`。

把**全部文件**（包含 `index.php`、`install.php`、`assets/`、`src/`、`views/`、`migrations/`、`vendor/` 等）上传到站点的一个子目录（如 `/var/www/html/share/`），然后访问：

```
https://example.com/share/install.php
```

装好的站内链接统一使用 `index.php?r=/xxx` 形式（例如 `https://example.com/share/index.php?r=/login`），**不需要配置 Nginx 伪静态/rewrite**，普通 PHP 解析即可运行。访问 `https://example.com/share/` 或 `https://example.com/share/index.php` 会自动跳到登录页。

向导分四步完成配置：

1. **环境检查**：PHP 版本、扩展、Argon2id、`vendor/`、目录写权限等；
2. **站点与数据库**：`APP_URL` 会自动带上当前子目录（如 `https://example.com/share`），填写 `RP_ID`、数据库连接；勾选后自动创建数据库，连接测试通过才进入下一步；
3. **管理员密码**：设置主人密码（Argon2id 哈希，不限长度）；
4. **执行安装**：自动建表（无 ngram 时自动降级）、写入管理员与默认 system prompt、生成 `.env`、写入 `storage/install.lock`。

前提与注意事项：

- 上传前请保证服务器上**没有旧的 `.env`**（本地开发的 `.env` 不要上传）；如果已经有 `.env` 或 `storage/install.lock`，安装向导会锁定并返回 403，避免覆盖生产配置；
- 给 web 用户写权限：`chown -R www-data:www-data /var/www/html/share && chmod -R 775 /var/www/html/share/storage`；
- 数据库账号需要建表权限；若勾选「自动创建数据库」，还需要 `CREATE` 权限；
- `APP_URL` 必须包含子目录路径（如 `https://example.com/share`），`RP_ID` 是不带路径的裸域名（`example.com`），`TRUSTED_ORIGINS` 只写 `https://example.com`；
- 因为运行目录就是项目根目录，**Nginx 必须禁止访问内部文件**（`.env`、`src/`、`views/`、`migrations/`、`bin/`、`storage/`、`vendor/` 等），详见 2.3；Apache 用户已自带 `.htaccess`；
- 安装完成后建议删除 `install.php`（安装锁已能阻止再次进入）；
- 安装完成后访问 `https://example.com/share/`（或 `/share/index.php`）会自动进入登录页，用刚设置的密码登录，再按下方步骤配置 API、模型与通行密钥。

### 2.2 命令行部署（可选）

```bash
# 1) 获取代码（放到站点子目录，例如 /var/www/html/share）
#    可以直接上传全部文件到该目录，也可以 git clone；在线更新不依赖目录是 Git 仓库
cd /var/www/html
git clone https://github.com/HCl50/Share.git share
cd share

# 2) 依赖（通行密钥与 .env 解析）
composer install --no-dev --optimize-autoloader

# 3) 配置（APP_URL 要带子目录，例如 https://example.com/share）
cp .env.example .env
chmod 640 .env
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'   # 写入 APP_ENCRYPTION_KEY

# 4) 建库
mysql -uroot -p -e "CREATE DATABASE ai_chat DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -uroot -p ai_chat < migrations/001_init.sql

# 5) 初始化密码（会再次确认建表）
php bin/setup.php

# 6) 目录权限（PHP-FPM 用户需对项目目录有写权限，在线更新才能覆盖代码）
chown -R www-data:www-data /var/www/html/share
chmod -R 775 storage
chmod 640 .env

# 7) Nginx 按 2.3 配置子目录 location 并重启
sudo nginx -t && sudo systemctl reload nginx
```

打开 `https://你的域名/你部署的子目录/`（或 `/index.php`）会自动进入登录页，用刚设置的密码登录，然后：

1. 「设置 → API」填 Base URL 与 API Key（加密入库）
2. 「模型」页添加模型，或点「从 /v1/models 导入」
3. 「设置 → 模型选择」指定默认对话模型与辅助模型
4. 「设置」里编辑 system prompt
5. 「通行密钥」页绑定 iPhone / MacBook

### 2.3 Nginx 示例（子目录部署）

项目放在 `/var/www/html/share/`，通过 `https://example.com/share/` 访问；站点根仍是 `/var/www/html`，**不要**指向 `public/`：

```nginx
server {
    listen 443 ssl http2;
    server_name example.com;

    ssl_certificate     /etc/letsencrypt/live/example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/example.com/privkey.pem;

    root /var/www/html;      # 站点根目录，项目位于 /var/www/html/share
    index index.php;

    location ^~ /share/ {
        index index.php;

        # 拒绝内部文件与目录直访（运行目录是项目根，必须挡住）
        location ~ ^/share/(\.env|\.git|src/|views/|migrations/|bin/|storage/|vendor/) { deny all; }
        location ~ ^/share/\.(?!well-known) { deny all; }

        # 静态资源（禁止 CSS/JS 缓存）
        location ~* ^/share/assets/ {
            try_files $uri =404;
            add_header Cache-Control "no-store, no-cache, must-revalidate, max-age=0";
        }

        # 普通 PHP 解析即可；SSE 也走 index.php?r=/chat/...，这里统一关闭缓冲并放宽超时
        location ~ \.php$ {
            try_files $uri =404;
            fastcgi_buffering off;
            fastcgi_read_timeout 600s;
            include fastcgi_params;
            fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
            fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        }

        try_files $uri $uri/ =404;
    }
}
```

要点：

- `/share` 换成你的子目录名；应用内链接都是 `/share/index.php?r=/...`，不需要 `try_files` 伪静态转发；
- 访问 `https://example.com/share/` 或 `/share/index.php` 会自动跳转登录页；`install.php` 直接访问 `/share/install.php` 即可；
- 禁止内部目录的正则必须保留，否则 `.env` 等文件可能被直接下载；
- 若前面还有 CDN / 反代，PHP 路径也要关闭缓冲（`proxy_buffering off;`），否则流式会被攒包；
- 使用 Apache 时项目根目录已带 `.htaccess`（需开启 `AllowOverride`），同样禁止访问内部目录；不依赖 rewrite 也能运行。

### 2.4 本地开发

```bash
cp .env.example .env
# APP_URL=http://localhost:8000
# RP_ID=localhost
# TRUSTED_ORIGINS=http://localhost:8000
# APP_ENCRYPTION_KEY=...
php -S localhost:8000 -t .
```

本机 `localhost` 允许 http 下使用通行密钥；公网 http 只能密码登录。若要在本地模拟子目录（如 `http://localhost:8000/share/`），把项目放到 `share/` 子目录并用 `php -S localhost:8000 -t .` 启动，`APP_URL` 写 `http://localhost:8000/share` 即可；无需任何 rewrite 规则。

### 2.5 在线更新（设置 → 检查更新）

设置页「版本与更新」会显示当前运行的提交（7 位短哈希，例如 `e51df52`，来自 `storage/current_commit` 或 Git），点击「检查更新」会请求 `POST /admin/settings/update`，由 PHP 以 `proc_open` 调用 `bin/update.sh`：

1. 请求 GitHub API 获取仓库 `HCl50/Share` 的 `main` 分支最新提交 SHA（失败时回退读取 Git smart HTTP refs，仍失败再尝试 `git ls-remote`）；
2. 下载 `https://codeload.github.com/HCl50/Share/tar.gz/refs/heads/main` 并解压到临时目录；
3. 用 `tar` 覆盖项目文件，**不要求运行目录是 Git 仓库，也不依赖 `git` 命令**（手动上传文件部署同样可用）；
4. 排除 `.env`、`.git/`、`storage/`、`vendor/`、`.uploads/`，并在末尾原子替换 `bin/update.sh` 自身；`.env` 还会先备份、更新后校验恢复，**绝不会被覆盖**；
5. 仅当 `composer.lock` 变化或 `vendor/` 缺失时尝试 `composer install`，失败只记录警告；
6. 若 `migrations/` 有变化会在日志里提示手动执行新迁移；
7. 把最新提交 SHA 写入 `storage/current_commit`（用于设置页展示），日志写入 `storage/logs/update-*.log` 并在页面展示结果。

更新后需要点击页面上的「刷新页面」（或手动刷新）加载新的 PHP 代码；也可以直接在服务器手动执行：

```bash
cd /var/www/ai-chat
bash bin/update.sh
```

前提：

- 服务器已安装 `bash`、`tar`、`curl` 或 `wget`，PHP 未禁用 `proc_open`（若被禁用，设置页会给出提示，改用上面的手动命令）；
- PHP-FPM 用户（如 `www-data`）对项目目录有写权限（见部署步骤 6）；
- 服务器能访问 GitHub（`api.github.com`、`github.com` 与 `codeload.github.com`）；`git` 不是必需的，仅在获取提交 SHA 时作为最后回退；
- 若 GitHub API 触发匿名限流（每 IP 每小时 60 次），可在环境变量中提供 `GITHUB_TOKEN`；
- 更新日志同时输出到 `storage/logs/update-*.log`；同一时间只允许一个更新任务（文件锁）。

---

## 3. Passkey 的 HTTPS 前提（务必阅读）

- WebAuthn 绑定在**域名**上（rpId）。域名一旦变化，已绑定的通行密钥全部失效。
- 公网必须 HTTPS；`http://` 会导致浏览器拒绝注册/断言。
- `APP_URL`、`RP_ID`、`TRUSTED_ORIGINS` 必须与最终访问地址一致（子目录部署示例）：
  - `APP_URL=https://example.com/share`（含子目录路径）
  - `RP_ID=example.com`（裸域名，不带端口与路径）
  - `TRUSTED_ORIGINS=https://example.com`（只写协议与域名，不带子目录）
- `signCount` 回退或不变（首次除外）→ 该密钥标记为「可疑」，登录会被拒绝，必须用密码登录后在「通行密钥」页点「密码复核」清除。

---

## 4. 密码重置（唯一找回通道）

只能登录服务器本地执行：

```bash
cd /var/www/ai-chat
php bin/reset-password.php
```

- 会隐藏回显、要求输入两次；
- 重置成功后自动清空登录失败计数（解除 15 分钟锁定）；
- 不是 Web 入口，`http` 访问一律 404。

其他安全策略：

- 登录失败：全局 10 分钟 5 次 → 锁定 15 分钟；第 6 次起指数退避 `min(2^(n-5), 8)` 秒；
- 会话 Cookie：`HttpOnly + Secure + SameSite=Strict`；
- 登录成功 `session_regenerate_id(true)`；
- 全站 CSRF（含 SSE 的 POST）；
- API Key 用 `sodium_crypto_secretbox` 加密，后台只显示 `sk-****abcd`。

---

## 5. 运行机制

### 5.1 上下文顺序

```
system_prompt → [记忆] 长期记忆块 → [前情提要] 滚动摘要 → 当前会话历史消息
```

- L1 短期上下文：只取当前会话的 `parent_id` 祖先链，绝不跨会话；
- L2 滚动摘要：`sessions.summary`，压缩后原消息 `compacted=1` 但不删除；
- L3 长期记忆：跨会话共享，每次发言前检索注入。

### 5.2 记忆写入（回复结束后异步）

1. 取最近 6 条消息 → aux 模型抽 JSON；
2. 归一化 + `norm_hash` 一级去重；
3. 中文 2-gram Jaccard ≥0.55 取候选 Top3；
4. 候选非空时让 aux 判 `SAME / UPDATE / DIFF`；
5. 主人显式纠正 → `correction` + 强制 `UPDATE`（旧条目 `superseded_by` 指向新行）；
6. `importance ≤ 2` 且 30 天未命中 → 归档（可恢复）。

### 5.3 记忆检索（发言前同步，不调模型）

三路召回：关键词（FULLTEXT ngram / LIKE 降级） + profile 常驻 + 近 7 天高频；按
`0.45*相关度 + 0.25*重要性 + 0.20*时间衰减 + 0.10*使用频次` 打分；候选 >6 条才用 aux 重排（3 秒超时回落规则分），最终注入 Top-8。

### 5.4 Token 与压缩（略激进）

- 本地启发式估算，不每轮调 API 数 token；
- ≥70% 窗口：Snip（折叠早期长回复）+ 回复后滚动摘要；
- ≥90%：九段式结构化摘要，生成一条 system 摘要消息替换整段历史；
- 上游 413：从最早消息反向剥离后重试；
- 连续失败 3 次：本会话熔断，退回滑动窗口，并在会话中显示灰色提示；
- 固定参数：记忆 Top-8、70% 触发、摘要下限 400 字、system prompt + 全部 profile 记忆 + 最近 20 轮原文。

### 5.5 流式输出

- `POST /chat/complete` 返回 `text/event-stream`；
- PHP 端 `curl` 的 `WRITEFUNCTION` 逐块解析 `data: {...}`，每块 `echo + flush`；
- 前端用 `fetch` + `ReadableStream` 解析 SSE（因为 `EventSource` 不支持带 CSRF 的 POST）；
- 点「停止」→ 写 `storage/sessions/stop_<id>.flag`，流式进程读到后中断 curl；
- 中断/断网/上游 500：已收到内容照常落库并标 `interrupted=1`。

### 5.6 对话界面（V1.0 Beta 3 / Beta 4）

- **站点名称**：默认取安装时填写的 `RP_NAME`，可在「设置 → 站点名称」修改，立即生效于聊天页和后台左上角及页面标题；
- **模型 / 深度思考弹出菜单**：聊天页右上角一个菜单内集成模型选择、深度思考开关、思考强度（低/中/高）。开启深度思考时会在请求中携带 OpenAI 兼容参数 `reasoning_effort`，模型名称后显示「深度思考」；
- **会话标题模型**：设置中可单独选择一个便宜的小模型，根据用户第一条消息生成会话标题；未配置时回退辅助模型 / 默认对话模型；
- **会话操作**：侧边栏每个会话右侧「三个点」展开菜单：重命名、置顶/取消置顶、导出（展开选择 Markdown / JSON）、清空消息、删除会话；
- **统一自定义控件**：所有下拉选择使用自定义菜单实现（原生 `select` 仅隐藏用于表单提交）；确认框、输入框、提示使用自定义弹层而非浏览器 `prompt/confirm/alert`；发送、停止与消息操作均使用扁平 SVG 图标按钮；
- **消息气泡（Beta 4）**：不再显示角色名，时间统一放在消息下方；AI 消息的复制 / 重试 / 删除控件始终显示在消息下方；用户消息单击进入编辑（仅最近一条，等同于重发），长按弹出复制 / 编辑 / 删除菜单；
- **登录与缓存（Beta 4）**：登录页通行密钥按钮改为 Apple 规范黑底白字按钮；CSS/JS 资源通过文件修改时间自动加版本参数，并附带禁止缓存响应头；
- **流式体验（Beta 4）**：首字返回前只显示一个思考占位气泡；收到 `done` 后立即解锁输入框与发送按钮，会话标题作为独立的 `title` 事件随后推送，不再因标题生成或记忆后处理卡住界面。

---

## 6. 目录结构

```
index.php                   唯一入口与路由表（项目根目录即运行目录）
install.php                 网页安装向导（/install.php，安装完成后自动锁定）
assets/                     app.css / app.js / admin.js / marked / highlight / hljs.css
.htaccess                   Apache 子目录部署（禁内部目录 + 路由到 index.php）
src/
  Core/                     Config DB Session CSRF Sodium Router Response View Url bootstrap
  Auth/                     OwnerAuth PasswordAuth PasskeyAuth RateLimiter CounterGuard
  Chat/                     ChatService StreamController CompactService TokenEstimator
  Memory/                   MemoryService Extractor Deduper Retriever Reranker
  Model/                    ModelRepo OpenAIClient CurlStream ApiException
  Stats/                    UsageService DailyAggregator
  Admin/                    Settings/Model/Memory/Theme/Stats/Passkey/Auth/Chat Controller
views/                      login setup chat admin/*
migrations/001_init.sql
bin/                        setup.php reset-password.php update.sh（在线更新，从 GitHub 下载覆盖）
storage/                    logs/ sessions/（Nginx 禁访）
.env                        运行配置（install.php 生成，禁止上传与提交）
```

### 6.1 数据表

`owner`、`webauthn_credentials`、`settings`、`models`、`sessions`、`messages`、`memories`、`usage_logs`、`usage_daily`、`login_attempts`，全部 `utf8mb4_unicode_ci`，时间统一 UTC `DATETIME`。

`usage_logs` 超过 10 万行后，打开「数据总览」会自动按天把「昨天 + 今天」重算进 `usage_daily`（幂等 upsert）。

---

## 7. 常见问题

**Q：登录页没有账号名？**
这是单人站，只有密码与通行密钥，没有注册、邀请码、邮箱找回。

**Q：初始化页还能访问吗？**
`owner` 表有记录后 `/setup` 永久 404。

**Q：改了域名，通行密钥失效？**
正常。rpId 与域名绑定，请用密码登录后重新绑定；换域名前先确保密码可用。

**Q：中文记忆检索不到？**
检查 `ngram_token_size=2` 与 `SHOW CREATE TABLE memories` 是否包含 `WITH PARSER ngram`；代码会自动降级 LIKE，但建议修复 ngram。

**Q：后台花费显示「—」？**
有模型未配置输入/输出单价；未配置单价的请求不计入总花费，页脚会提示数量。

**Q：为什么没用 `openai-php/client`？**
流式需要逐字节拿到 delta 并立刻 flush，直接用 cURL 的 `WRITEFUNCTION` 才能保证首字延迟；`composer.json` 只保留实际运行所需的依赖。

**Q：点「检查更新」提示无法更新？**
多数是服务器禁用了 `proc_open`，缺少 `tar` / `curl`（或 `wget`），或 PHP-FPM 用户对项目目录没有写权限。按上面的「在线更新」说明处理，或直接登录服务器执行 `bash bin/update.sh`。在线更新不要求目录是 Git 仓库，也不需要安装 `git`。

**Q：访问 `/install.php` 提示已锁定？**
检测到 `storage/install.lock` 或已有 `.env` 时会自动锁定。若确需重装，请先备份数据库与 `.env`，然后删除 `.env` 与 `storage/install.lock` 再访问。

**Q：安装时提示 `SQLSTATE[HY000] [1045] Access denied for user 'root'@'localhost' (using password: NO)`？**
这是数据库账号密码不正确：PHP 正尝试用无密码的 `root` 连接 MySQL。请使用主机商/面板提供的数据库用户与密码（或自行创建专用账号），不要使用无密码的 `root`：

```sql
CREATE DATABASE ai_chat DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'ai_chat'@'localhost' IDENTIFIED BY '换成你的强密码';
GRANT ALL PRIVILEGES ON ai_chat.* TO 'ai_chat'@'localhost';
FLUSH PRIVILEGES;
```

然后在 `/install.php` 第 2 步填写 `DB_HOST`、`DB_NAME`、`DB_USER`、`DB_PASS`。若勾选「自动创建数据库」，需要账号有 `CREATE` 权限；否则先在面板里建好库。`bin/setup.php` 也会读取 `.env`，未配置 `.env` 时会直接提示先走安装向导。

---

## 8. 版本

**V1.0 Beta 4**
