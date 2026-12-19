#!/usr/bin/env bash
# =====================================================================
# 在线更新脚本（供「设置 → 检查更新」按钮调用，也可在服务器手动执行）
#
# 行为：
#   1. 从远端（默认 origin/main）fetch 最新代码；
#   2. git checkout -f -B main origin/main，覆盖被 Git 追踪的代码文件；
#   3. 保护本地文件：
#      - .env 先备份、更新后校验并恢复，绝不会被覆盖；
#      - 不执行 git clean，storage/、vendor/、.uploads/ 等未跟踪文件不会被删除；
#      - storage/logs、storage/sessions 仅确保存在，不清理内容；
#   4. 仅当 composer.lock 变化或 vendor 缺失时才尝试 composer install；
#      Composer 失败只记录警告，不阻断代码更新；
#   5. 最后输出一行 UPDATE_RESULT: {...} 供 PHP 解析（前面是给人看的日志）。
#
# 用法：bash bin/update.sh
# 退出码：0 成功（含已是最新）；非 0 失败
# 可选环境变量：UPDATE_BRANCH（默认 main）、UPDATE_REMOTE（默认 origin）
# =====================================================================

set -uo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$APP_DIR" || { echo "[update] 无法进入目录：$APP_DIR"; exit 1; }

BRANCH="${UPDATE_BRANCH:-main}"
REMOTE="${UPDATE_REMOTE:-origin}"

OLD_COMMIT="unknown"
NEW_COMMIT="unknown"
UPDATED=0
LOCK_DIR=""
BACKUP_DIR=""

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
  if [ -n "$BACKUP_DIR" ] && [ -d "$BACKUP_DIR" ]; then
    rm -rf "$BACKUP_DIR"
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

# ---- 依赖检查 ----
if ! command -v git >/dev/null 2>&1; then
  fail "服务器未安装 git，无法在线更新"
fi

if [ ! -d "$APP_DIR/.git" ] && [ ! -f "$APP_DIR/.git" ]; then
  fail "当前目录不是 Git 仓库：$APP_DIR"
fi

# PHP-FPM 用户与仓库属主不同时，git 会因为 dubious ownership 拒绝执行；
# 用 -c safe.directory 只对本次命令放行，不修改全局配置。
git_safe() {
  git -c safe.directory="$APP_DIR" "$@"
}

OLD_COMMIT="$(git_safe rev-parse --short=7 HEAD 2>/dev/null || true)"
if [ -z "$OLD_COMMIT" ]; then
  OLD_COMMIT="unknown"
  fail "无法读取当前提交，请确认 Git 仓库完整"
fi
FULL_OLD="$(git_safe rev-parse HEAD 2>/dev/null || true)"

# ---- 备份 .env（即使未来仓库误提交 .env，也不会覆盖本地配置）----
BACKUP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/ai-chat-update.XXXXXX" 2>/dev/null || true)"
if [ -n "$BACKUP_DIR" ] && [ -f "$APP_DIR/.env" ]; then
  if ! cp -p "$APP_DIR/.env" "$BACKUP_DIR/.env"; then
    fail "无法备份 .env，已中止更新"
  fi
  log "已备份 .env"
fi

export GIT_TERMINAL_PROMPT=0
log "当前提交：$OLD_COMMIT，准备从 $REMOTE/$BRANCH 拉取更新"

# ---- 拉取远端 ----
FETCH_OUT="$(git_safe fetch --prune "$REMOTE" "$BRANCH" 2>&1)"
FETCH_CODE=$?
if [ $FETCH_CODE -ne 0 ]; then
  log "$FETCH_OUT"
  fail "git fetch 失败，请检查网络、仓库地址或服务器权限"
fi
[ -n "$FETCH_OUT" ] && log "$FETCH_OUT"

REMOTE_REF="$REMOTE/$BRANCH"
if ! git_safe rev-parse --verify --quiet "$REMOTE_REF" >/dev/null 2>&1; then
  fail "找不到远端分支 $REMOTE_REF"
fi
FULL_NEW="$(git_safe rev-parse "$REMOTE_REF" 2>/dev/null || true)"
NEW_COMMIT="$(git_safe rev-parse --short=7 "$REMOTE_REF" 2>/dev/null || true)"
if [ -z "$NEW_COMMIT" ]; then
  fail "无法解析远端提交"
fi
log "远端最新提交：$NEW_COMMIT"

# ---- 覆盖更新 ----
# 注意：不要用 git clean。未跟踪文件（storage 数据、vendor、.uploads）必须保留。
CHECKOUT_OUT="$(git_safe checkout -f -B "$BRANCH" "$REMOTE_REF" 2>&1)"
CHECKOUT_CODE=$?
if [ $CHECKOUT_CODE -ne 0 ]; then
  log "$CHECKOUT_OUT"
  fail "覆盖更新失败（可能存在与本地未跟踪文件的冲突）"
fi
[ -n "$CHECKOUT_OUT" ] && log "$CHECKOUT_OUT"

APPLIED="$(git_safe rev-parse HEAD 2>/dev/null || true)"
if [ "$APPLIED" != "$FULL_NEW" ]; then
  fail "更新后 HEAD 与远端不一致，请检查工作区"
fi

# ---- 恢复 .env ----
if [ -n "$BACKUP_DIR" ] && [ -f "$BACKUP_DIR/.env" ]; then
  if [ ! -f "$APP_DIR/.env" ] || ! cmp -s "$BACKUP_DIR/.env" "$APP_DIR/.env"; then
    if ! cp -p "$BACKUP_DIR/.env" "$APP_DIR/.env"; then
      KEEP_BACKUP="$BACKUP_DIR"
      BACKUP_DIR=""
      fail "恢复 .env 失败，原文件备份保留在 $KEEP_BACKUP/.env"
    fi
    log "已恢复 .env（本地配置未被覆盖）"
  else
    log ".env 未变化"
  fi
fi

mkdir -p "$APP_DIR/storage/logs" "$APP_DIR/storage/sessions" 2>/dev/null || true

# ---- 依赖变化时更新 vendor（失败只警告，不阻断代码更新）----
OLD_LOCK="$(git_safe rev-parse --verify --quiet "${FULL_OLD}:composer.lock" 2>/dev/null || true)"
NEW_LOCK="$(git_safe rev-parse --verify --quiet "${REMOTE_REF}:composer.lock" 2>/dev/null || true)"
if [ -n "$NEW_LOCK" ] && { [ "$OLD_LOCK" != "$NEW_LOCK" ] || [ ! -f "$APP_DIR/vendor/autoload.php" ]; }; then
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
if [ "$FULL_OLD" != "$FULL_NEW" ]; then
  MIG_DIFF="$(git_safe diff --name-only "$FULL_OLD" "$FULL_NEW" -- migrations 2>/dev/null || true)"
  if [ -n "$MIG_DIFF" ]; then
    log "提示：migrations/ 有变化，如包含新迁移请手动执行：$MIG_DIFF"
  fi
fi

# ---- 完成 ----
if [ "$FULL_OLD" = "$FULL_NEW" ]; then
  UPDATED=0
  log "已是最新版本（$NEW_COMMIT）"
  finish 1 "已是最新版本（$NEW_COMMIT）" 0
else
  UPDATED=1
  log "更新完成：$OLD_COMMIT → $NEW_COMMIT（请刷新页面加载新代码）"
  finish 1 "已更新：$OLD_COMMIT → $NEW_COMMIT，请刷新页面加载新代码" 0
fi
