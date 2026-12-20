#!/usr/bin/env bash
# =====================================================================
# 在线更新脚本（供「设置 → 检查更新」按钮调用，也可在服务器手动执行）
#
# 行为：
#   1. 请求 GitHub API 获取 HCl50/Share 的 main 分支最新提交 SHA；
#   2. 下载 codeload.github.com 的 tar.gz 源码包并解压到临时目录；
#   3. 用 tar 覆盖项目文件（不要求运行目录是 Git 仓库，也不依赖 git 命令）；
#   4. 保护本地文件：
#      - .env 不入包、先备份、更新后再校验并恢复，绝不会被覆盖；
#      - storage/、vendor/、.uploads/、.git/ 完全排除在更新包之外；
#      - bin/update.sh 不直接覆盖，更新末尾用临时文件 + mv 原子替换（避免覆盖正在运行的脚本）；
#      - storage/logs、storage/sessions 仅确保存在，不清理内容；
#   5. 仅当 composer.lock 变化或 vendor 缺失时才尝试 composer install；
#      Composer 失败只记录警告，不阻断代码更新；
#   6. 把最新提交完整 SHA 写入 storage/current_commit（设置页据此显示当前提交）；
#   7. 最后输出一行 UPDATE_RESULT: {...} 供 PHP 解析（前面是给人看的日志）。
#
# 用法：bash bin/update.sh
# 退出码：0 成功（含已是最新）；非 0 失败
# 可选环境变量：
#   UPDATE_REPO（默认 HCl50/Share）、UPDATE_BRANCH（默认 main）、
#   GITHUB_TOKEN（GitHub API 限流时可用）、
#   UPDATE_API_URL / UPDATE_ARCHIVE_URL（自定义源地址，一般用于测试）
# =====================================================================

set -uo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$APP_DIR" || { echo "[update] 无法进入目录：$APP_DIR"; exit 1; }

REPO="${UPDATE_REPO:-HCl50/Share}"
BRANCH="${UPDATE_BRANCH:-main}"
API_URL="${UPDATE_API_URL:-https://api.github.com/repos/$REPO/commits/$BRANCH}"
ARCHIVE_URL="${UPDATE_ARCHIVE_URL:-https://codeload.github.com/$REPO/tar.gz/refs/heads/$BRANCH}"

OLD_COMMIT="unknown"
NEW_COMMIT="unknown"
UPDATED=0
LOCK_DIR=""
WORK_DIR=""
CURRENT_FILE="$APP_DIR/storage/current_commit"

mkdir -p "$APP_DIR/storage/logs" "$APP_DIR/storage/sessions" 2>/dev/null || true
LOG_FILE="$APP_DIR/storage/logs/update-$(date -u +%Y%m%dT%H%M%SZ).log"

log() {
  local line="[update] $*"
  printf '%s\n' "$line"
  printf '%s\n' "$line" >> "$LOG_FILE" 2>/dev/null || true
}

finish() {
  local ok="$1" msg="$2" code="$3"
  local ok_json="false" updated_json="false"
  [ "$ok" = "1" ] && ok_json="true"
  [ "$UPDATED" = "1" ] && updated_json="true"
  local safe_msg="${msg//\\/\\\\}"
  safe_msg="${safe_msg//\"/\\\"}"
  safe_msg="${safe_msg//$'\n'/ }"
  printf 'UPDATE_RESULT: {"ok":%s,"old_commit":"%s","new_commit":"%s","updated":%s,"message":"%s"}\n' \
    "$ok_json" "$OLD_COMMIT" "$NEW_COMMIT" "$updated_json" "$safe_msg"
  exit "$code"
}

fail() {
  log "失败：$*"
  finish 0 "$*" 1
}

cleanup() {
  if [ -n "$WORK_DIR" ] && [ -d "$WORK_DIR" ]; then
    rm -rf "$WORK_DIR"
  fi
  if [ -n "$LOCK_DIR" ] && [ -d "$LOCK_DIR" ]; then
    rmdir "$LOCK_DIR" 2>/dev/null || true
  fi
  return 0
}
trap cleanup EXIT

# ---- 并发锁：同一时间只允许一个更新任务 ----
if command -v flock >/dev/null 2>&1; then
  LOCK_FILE="$APP_DIR/storage/sessions/update.lock"
  exec 9>"$LOCK_FILE" || fail "无法创建更新锁文件"
  if ! flock -n 9; then
    fail "已有更新任务在运行，请稍后再试"
  fi
else
  LOCK_DIR="$APP_DIR/storage/sessions/update.lockdir"
  if ! mkdir "$LOCK_DIR" 2>/dev/null; then
    fail "已有更新任务在运行，请稍后再试"
  fi
fi

# ---- 依赖与权限检查 ----
if ! command -v tar >/dev/null 2>&1; then
  fail "服务器未安装 tar，无法解压更新包"
fi
if ! command -v curl >/dev/null 2>&1 && ! command -v wget >/dev/null 2>&1; then
  fail "服务器未安装 curl 或 wget，无法下载更新包"
fi
if [ ! -w "$APP_DIR" ]; then
  fail "项目目录不可写：$APP_DIR（请检查 PHP-FPM/当前用户对目录的写权限）"
fi

# 可选：从 Git 仓库读取当前提交（不是 Git 仓库时没有任何影响）
git_safe() {
  git -c safe.directory="$APP_DIR" "$@" 2>/dev/null || true
}

# ---- 读取当前提交：优先 storage/current_commit，其次 Git ----
FULL_OLD=""
if [ -f "$CURRENT_FILE" ]; then
  STORED="$(tr -d '[:space:]' < "$CURRENT_FILE" 2>/dev/null | head -c 40)"
  if printf '%s' "$STORED" | grep -qE '^[0-9a-f]{40}$'; then
    FULL_OLD="$STORED"
  fi
fi
if [ -z "$FULL_OLD" ] && command -v git >/dev/null 2>&1; then
  GIT_HEAD="$(git_safe -C "$APP_DIR" rev-parse HEAD 2>/dev/null || true)"
  if printf '%s' "$GIT_HEAD" | grep -qE '^[0-9a-f]{40}$'; then
    FULL_OLD="$GIT_HEAD"
  fi
fi
if [ -n "$FULL_OLD" ]; then
  OLD_COMMIT="${FULL_OLD:0:7}"
fi

WORK_DIR="$(mktemp -d "${TMPDIR:-/tmp}/ai-chat-update.XXXXXX" 2>/dev/null || true)"
if [ -z "$WORK_DIR" ] || [ ! -d "$WORK_DIR" ]; then
  fail "无法创建临时目录（请检查 TMPDIR 与 /tmp 权限）"
fi

# ---- 获取远端最新提交 SHA ----
fetch_url() {
  local url="$1" out="$2"
  local extra=()
  if [ "$url" = "$API_URL" ] && [ -n "${GITHUB_TOKEN:-}" ]; then
    extra=(-H "Authorization: Bearer ${GITHUB_TOKEN}")
  fi
  if command -v curl >/dev/null 2>&1; then
    if [ "${#extra[@]}" -gt 0 ]; then
      curl -fsSL --connect-timeout 15 --max-time 180 -A 'ai-chat-updater' "${extra[@]}" "$url" -o "$out"
    else
      curl -fsSL --connect-timeout 15 --max-time 180 -A 'ai-chat-updater' "$url" -o "$out"
    fi
  elif command -v wget >/dev/null 2>&1; then
    wget -q --timeout=30 -O "$out" "$url"
  else
    return 127
  fi
}

log "当前提交：$OLD_COMMIT，检查 GitHub 仓库 $REPO 的 $BRANCH 分支"

API_OUT="$WORK_DIR/commit.json"
if fetch_url "$API_URL" "$API_OUT"; then
  FULL_NEW="$(grep -oE '"sha"[[:space:]]*:[[:space:]]*"[0-9a-f]{40}"' "$API_OUT" 2>/dev/null \
    | head -n1 | grep -oE '[0-9a-f]{40}' || true)"
else
  FULL_NEW=""
  log "GitHub API 请求失败（可能触发限流或网络受限），尝试其他方式获取最新提交"
fi

# API 不可用（如匿名限流）时，直接读取 Git smart HTTP 的 refs 信息（同样不需要 git）
if [ -z "$FULL_NEW" ]; then
  REFS_URL="${UPDATE_REFS_URL:-https://github.com/${REPO}.git/info/refs?service=git-upload-pack}"
  REFS_OUT="$WORK_DIR/refs.txt"
  if fetch_url "$REFS_URL" "$REFS_OUT"; then
    FULL_NEW="$(grep -aoE "[0-9a-f]{40}[[:space:]]+refs/heads/${BRANCH}" "$REFS_OUT" 2>/dev/null \
      | head -n1 | grep -oE '^[0-9a-f]{40}' || true)"
  fi
fi

if [ -z "$FULL_NEW" ] && command -v git >/dev/null 2>&1; then
  GIT_TERMINAL_PROMPT=0
  LS_OUT="$(git ls-remote "https://github.com/${REPO}.git" "refs/heads/${BRANCH}" 2>/dev/null || true)"
  FULL_NEW="$(printf '%s\n' "$LS_OUT" | awk 'NR==1 {print $1}' | grep -oE '^[0-9a-f]{40}$' || true)"
fi

if [ -z "$FULL_NEW" ]; then
  fail "无法获取 $REPO@$BRANCH 的最新提交，请检查服务器网络与 GitHub 访问权限"
fi
NEW_COMMIT="${FULL_NEW:0:7}"
log "远端最新提交：$NEW_COMMIT"

# ---- 已是最新则直接返回 ----
if [ -n "$FULL_OLD" ] && [ "$FULL_OLD" = "$FULL_NEW" ]; then
  UPDATED=0
  log "已是最新版本（$NEW_COMMIT）"
  finish 1 "已是最新版本（$NEW_COMMIT）" 0
fi

# ---- 备份 .env 与旧 composer.lock ----
if [ -f "$APP_DIR/.env" ]; then
  if ! cp -p "$APP_DIR/.env" "$WORK_DIR/env.backup"; then
    fail "无法备份 .env，已中止更新"
  fi
  log "已备份 .env"
fi
if [ -f "$APP_DIR/composer.lock" ]; then
  cp "$APP_DIR/composer.lock" "$WORK_DIR/composer.lock.old" 2>/dev/null || true
fi

# 记录更新前的 migrations 列表与大小，用于提醒是否有新迁移
OLD_MIGRATIONS=""
if [ -d "$APP_DIR/migrations" ]; then
  OLD_MIGRATIONS="$(cd "$APP_DIR" && find migrations -type f -exec ls -l {} \; 2>/dev/null | awk '{print $5, $9}' | sort)"
fi

# ---- 下载并解压 GitHub archive ----
ARCHIVE_FILE="$WORK_DIR/archive.tar.gz"
log "正在下载 $REPO/$BRANCH 源码包 ..."
if ! fetch_url "$ARCHIVE_URL" "$ARCHIVE_FILE"; then
  fail "下载更新包失败，请检查服务器能否访问 codeload.github.com"
fi
if [ ! -s "$ARCHIVE_FILE" ]; then
  fail "下载的更新包为空，已中止更新"
fi

mkdir -p "$WORK_DIR/extract"
if ! tar -xzf "$ARCHIVE_FILE" -C "$WORK_DIR/extract" 2>"$WORK_DIR/tar.err"; then
  log "解压错误：$(cat "$WORK_DIR/tar.err" 2>/dev/null || true)"
  fail "解压更新包失败（下载内容可能不是有效的 tar.gz）"
fi

SRC=""
for d in "$WORK_DIR/extract"/*; do
  if [ -d "$d" ]; then
    SRC="$d"
    break
  fi
done
if [ -z "$SRC" ] || [ ! -f "$SRC/index.php" ]; then
  fail "更新包内容异常（未找到项目根文件 index.php）"
fi
log "更新包已解压：$(basename "$SRC")"

# ---- 排除不应覆盖的本地/运行时文件后打包 ----
STAGE="$WORK_DIR/stage.tar"
if ! tar -C "$SRC" -cf "$STAGE" \
  --exclude='./.env' \
  --exclude='./.git' \
  --exclude='./storage' \
  --exclude='./vendor' \
  --exclude='./.uploads' \
  --exclude='./bin/update.sh' \
  . ; then
  fail "准备更新文件失败"
fi

# ---- 覆盖项目文件 ----
if ! tar -C "$APP_DIR" -xf "$STAGE" 2>"$WORK_DIR/apply.err"; then
  log "覆盖错误：$(cat "$WORK_DIR/apply.err" 2>/dev/null || true)"
  fail "覆盖更新文件失败，请检查目录写权限"
fi
log "代码文件已覆盖（.env、storage/、vendor/、.uploads/、.git/ 已排除）"

# ---- 恢复 .env（双保险：更新包已排除，这里再校验）----
if [ -f "$WORK_DIR/env.backup" ]; then
  if [ ! -f "$APP_DIR/.env" ] || ! cmp -s "$WORK_DIR/env.backup" "$APP_DIR/.env"; then
    if ! cp -p "$WORK_DIR/env.backup" "$APP_DIR/.env"; then
      KEEP_DIR="$WORK_DIR"
      WORK_DIR=""
      fail "恢复 .env 失败，原文件备份保留在 $KEEP_DIR/env.backup"
    fi
    log "已恢复 .env（本地配置未被覆盖）"
  else
    log ".env 未变化"
  fi
fi

mkdir -p "$APP_DIR/storage/logs" "$APP_DIR/storage/sessions" 2>/dev/null || true

# ---- 原子替换更新脚本自身 ----
if [ -f "$SRC/bin/update.sh" ] && [ -d "$APP_DIR/bin" ]; then
  TMP_SH="$APP_DIR/bin/update.sh.tmp.$$"
  if cp "$SRC/bin/update.sh" "$TMP_SH" 2>/dev/null; then
    chmod 755 "$TMP_SH" 2>/dev/null || chmod 644 "$TMP_SH" 2>/dev/null || true
    if ! mv -f "$TMP_SH" "$APP_DIR/bin/update.sh" 2>/dev/null; then
      rm -f "$TMP_SH" 2>/dev/null || true
      log "警告：替换 bin/update.sh 失败，请手动复制新脚本"
    else
      log "已更新 bin/update.sh"
    fi
  else
    rm -f "$TMP_SH" 2>/dev/null || true
    log "警告：复制 bin/update.sh 失败，请手动更新"
  fi
fi

# ---- 记录当前提交（非 Git 部署也能在设置页显示）----
TMP_COMMIT="$CURRENT_FILE.tmp.$$"
if printf '%s\n' "$FULL_NEW" > "$TMP_COMMIT" 2>/dev/null && mv -f "$TMP_COMMIT" "$CURRENT_FILE" 2>/dev/null; then
  log "已记录当前提交：$NEW_COMMIT"
else
  rm -f "$TMP_COMMIT" 2>/dev/null || true
  log "警告：无法写入 storage/current_commit（设置页可能显示未知提交）"
fi

# ---- 依赖变化时更新 vendor（失败只警告，不阻断代码更新）----
if [ -f "$APP_DIR/composer.lock" ] && {
  [ ! -f "$WORK_DIR/composer.lock.old" ] ||
  ! cmp -s "$WORK_DIR/composer.lock.old" "$APP_DIR/composer.lock" ||
  [ ! -f "$APP_DIR/vendor/autoload.php" ];
}; then
  if command -v composer >/dev/null 2>&1; then
    log "检测到 composer.lock 变化或 vendor 缺失，执行 composer install ..."
    COMPOSER_OUT="$(composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader 2>&1)"
    COMPOSER_CODE=$?
    if [ $COMPOSER_CODE -ne 0 ] && grep -qiE 'security advisories|security-blocking' <<< "$COMPOSER_OUT"; then
      COMPOSER_OUT="$(composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader --no-security-blocking 2>&1)"
      COMPOSER_CODE=$?
    fi
    if [ $COMPOSER_CODE -eq 0 ]; then
      log "Composer 依赖更新完成"
    else
      log "警告：Composer 依赖更新失败（代码已更新，请手动执行 composer install）"
      log "$COMPOSER_OUT"
    fi
  else
    log "警告：未找到 composer，跳过依赖安装（如 composer.lock 有变化请手动执行 composer install）"
  fi
fi

# ---- 提示：迁移文件有变化时提醒手动执行 ----
NEW_MIGRATIONS="$(cd "$APP_DIR" && find migrations -type f -exec ls -l {} \; 2>/dev/null | awk '{print $5, $9}' | sort)"
if [ -n "$NEW_MIGRATIONS" ] && [ "$OLD_MIGRATIONS" != "$NEW_MIGRATIONS" ]; then
  log "提示：migrations/ 有变化，如包含新迁移请手动执行；详见 migrations/ 与安装文档"
fi

# ---- 完成 ----
if [ -n "$FULL_OLD" ] && [ "$FULL_OLD" = "$FULL_NEW" ]; then
  UPDATED=0
  log "已是最新版本（$NEW_COMMIT）"
  finish 1 "已是最新版本（$NEW_COMMIT）" 0
else
  UPDATED=1
  log "更新完成：$OLD_COMMIT → $NEW_COMMIT（请刷新页面加载新代码）"
  finish 1 "已更新：$OLD_COMMIT → $NEW_COMMIT，请刷新页面加载新代码" 0
fi
