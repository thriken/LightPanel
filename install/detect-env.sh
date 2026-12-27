#!/usr/bin/env bash
# LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
# 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名）
# LightPanel 环境检测：判断本机是否已有 LNMP、是否满足 PHP 8.2+ 及面板所需扩展/Lua
# 直接运行：sudo bash install/detect-env.sh [--json]
# 退出码：0=可复用现有 LNMP，10=已有 LNMP 但不合规，20=未安装 LNMP
# 也可被 setup.sh source 后调用 detect_env（变量均可通过环境覆盖，便于测试）

LNMP_ROOT="${LNMP_ROOT:-/usr/local}"
NGINX_BIN="${NGINX_BIN:-${LNMP_ROOT}/nginx/sbin/nginx}"
NGINX_CONF="${NGINX_CONF:-${LNMP_ROOT}/nginx/conf/nginx.conf}"
VHOST_DIR="${VHOST_DIR:-${LNMP_ROOT}/nginx/conf/vhost}"
PHP_BIN="${PHP_BIN:-${LNMP_ROOT}/php/bin/php}"
FPM_CONF="${FPM_CONF:-${LNMP_ROOT}/php/etc/php-fpm.conf}"
FPM_BIN="${FPM_BIN:-${LNMP_ROOT}/php/sbin/php-fpm}"
MYSQL_BIN="${MYSQL_BIN:-${LNMP_ROOT}/mysql/bin/mysql}"
MARIADB_BIN="${MARIADB_BIN:-${LNMP_ROOT}/mariadb/bin/mysql}"
WAF_DIR="${WAF_DIR:-${LNMP_ROOT}/nginx/conf/waf}"
LNMP_CMD="${LNMP_CMD:-lnmp}"
MIN_PHP_ID="${MIN_PHP_ID:-80200}"
REQUIRED_EXTS="${REQUIRED_EXTS:-mysqli pdo_mysql curl gd openssl}"

LNMP_FOUND=0
PHP_OK=0
EXT_OK=0
LUA_OK=0
DB_FOUND=0
DB_SERVICE=''
READY=0
PHP_VERSION=''
PHP_VERSION_ID=0
MISSING_EXTS=''
ISSUES=''

detect_env() {
  LNMP_FOUND=0; PHP_OK=0; EXT_OK=0; LUA_OK=0; DB_FOUND=0; DB_SERVICE=''; READY=0
  PHP_VERSION=''; PHP_VERSION_ID=0; MISSING_EXTS=''; ISSUES=''

  # 1) LNMP 特征：Nginx 主配置 + PHP 可执行文件 + (lnmp 管理命令 / vhost 目录 / php-fpm.conf)
  if [[ -f "$NGINX_CONF" && -f "$PHP_BIN" ]] \
     && { command -v "$LNMP_CMD" >/dev/null 2>&1 || [[ -d "$VHOST_DIR" || -f "$FPM_CONF" ]]; }; then
    LNMP_FOUND=1
  fi

  if [[ $LNMP_FOUND -eq 0 ]]; then
    ISSUES='未检测到 LNMP 环境（缺少 Nginx/PHP 特征文件）'
    return 0
  fi

  # 2) PHP 版本 >= 8.2
  if [[ -x "$PHP_BIN" ]]; then
    PHP_VERSION_ID="$("$PHP_BIN" -r 'echo PHP_VERSION_ID;' 2>/dev/null || echo 0)"
    PHP_VERSION="$("$PHP_BIN" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION.".".PHP_RELEASE_VERSION;' 2>/dev/null || echo 'unknown')"
    [[ "$PHP_VERSION_ID" =~ ^[0-9]+$ ]] || PHP_VERSION_ID=0
    if (( PHP_VERSION_ID >= MIN_PHP_ID )); then
      PHP_OK=1
    else
      ISSUES+="PHP ${PHP_VERSION} 低于 8.2；"
    fi
  else
    ISSUES+="PHP 不可执行: ${PHP_BIN}；"
  fi

  # 3) 必需扩展（json/hash/password 为 PHP 8 内置，无需检测）
  local ext_list='' ext
  if [[ -x "$PHP_BIN" ]]; then
    ext_list="$("$PHP_BIN" -m 2>/dev/null | tr '[:upper:]' '[:lower:]' || true)"
  fi
  for ext in $REQUIRED_EXTS; do
    if ! printf '%s\n' "$ext_list" | grep -qx "$ext"; then
      MISSING_EXTS+="${ext} "
    fi
  done
  if [[ -z "$MISSING_EXTS" ]]; then
    EXT_OK=1
  else
    ISSUES+="缺少 PHP 扩展: ${MISSING_EXTS}；"
  fi

  # 4) Nginx Lua 模块（WAF 依赖）
  if [[ -x "$NGINX_BIN" ]] && "$NGINX_BIN" -V 2>&1 | grep -q 'lua-nginx-module'; then
    LUA_OK=1
  elif grep -q 'init_by_lua_file.*waf/init.lua' "$NGINX_CONF" 2>/dev/null; then
    # 已注入 WAF 配置说明 Lua 已启用
    LUA_OK=1
  else
    ISSUES+='Nginx 未编译 lua-nginx-module（需在 lnmp.conf 设置 Enable_Nginx_Lua=y 并 upgrade.sh nginx）；'
  fi

  # 5) 数据库（文件位置随 MySQL/MariaDB 分支变化）
  if [[ -S /tmp/mysql.sock || -S "${LNMP_ROOT}/mysql/var/mysql.sock" || -S "${LNMP_ROOT}/mariadb/var/mysql.sock" \
     || -f "$MYSQL_BIN" || -f "$MARIADB_BIN" ]]; then
    DB_FOUND=1
  fi

  # 识别实际在用的数据库服务（只给面板显示这一种，不同时列 mysql 与 mariadb）
  if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet mariadb 2>/dev/null; then
    DB_SERVICE='mariadb'
  elif command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet mysql 2>/dev/null; then
    DB_SERVICE='mysql'
  elif command -v pgrep >/dev/null 2>&1 && pgrep -x mariadbd >/dev/null 2>&1; then
    DB_SERVICE='mariadb'
  elif command -v pgrep >/dev/null 2>&1 && pgrep -x mysqld >/dev/null 2>&1; then
    DB_SERVICE='mysql'
  elif [[ -f "${LNMP_ROOT}/mariadb/bin/mysql" ]]; then
    DB_SERVICE='mariadb'
  elif [[ -f "${LNMP_ROOT}/mysql/bin/mysql" ]]; then
    DB_SERVICE='mysql'
  fi

  if (( PHP_OK == 1 && EXT_OK == 1 && LUA_OK == 1 )); then
    READY=1
  fi
  return 0
}

report_env() {
  printf 'LNMP 已安装   : %s\n' "$([[ $LNMP_FOUND -eq 1 ]] && echo yes || echo no)"
  printf 'PHP 版本      : %s (要求 >= 8.2)\n' "${PHP_VERSION:-未检测到}"
  printf 'PHP 必需扩展  : %s\n' "$([[ $EXT_OK -eq 1 ]] && echo '齐全' || echo "缺失 ${MISSING_EXTS}")"
  printf 'Nginx Lua     : %s\n' "$([[ $LUA_OK -eq 1 ]] && echo yes || echo no)"
  printf 'MySQL/MariaDB : %s%s\n' "$([[ $DB_FOUND -eq 1 ]] && echo yes || echo no)" "${DB_SERVICE:+ (${DB_SERVICE})}"
  if [[ -n "$ISSUES" ]]; then
    printf '问题          : %s\n' "$ISSUES"
  fi
}

json_env() {
  printf '{"lnmp_found":%d,"php_ok":%d,"php_version":"%s","ext_ok":%d,"missing_exts":"%s","lua_ok":%d,"db_found":%d,"db_service":"%s","ready":%d,"issues":"%s"}\n' \
    "$LNMP_FOUND" "$PHP_OK" "$PHP_VERSION" "$EXT_OK" "$MISSING_EXTS" "$LUA_OK" "$DB_FOUND" "$DB_SERVICE" "$READY" \
    "${ISSUES//\"/\'}"
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  detect_env
  if [[ "${1:-}" == "--json" ]]; then
    json_env
  else
    report_env
  fi
  if [[ $READY -eq 1 ]]; then
    exit 0
  elif [[ $LNMP_FOUND -eq 1 ]]; then
    exit 10
  else
    exit 20
  fi
fi
