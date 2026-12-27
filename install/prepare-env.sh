#!/usr/bin/env bash
# LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
# 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名）
# LightPanel 环境补齐：安装/校正 ngx_lua_waf、准备站点与 pool 目录（幂等）
# 新装 LNMP 后由 install-lnmp.sh 调用；复用已有 LNMP 时由 setup.sh 调用
set -euo pipefail

LNMP_ROOT="${LNMP_ROOT:-/usr/local}"
NGINX_BIN="${NGINX_BIN:-${LNMP_ROOT}/nginx/sbin/nginx}"
NGINX_CONF="${NGINX_CONF:-${LNMP_ROOT}/nginx/conf/nginx.conf}"
SITE_ROOT="${SITE_ROOT:-/home/www}"
LOG_ROOT="${LOG_ROOT:-/home/wwwlogs}"
BACKUP_ROOT="${BACKUP_ROOT:-/home/wwwbackup}"
WAF_DIR="${WAF_DIR:-${LNMP_ROOT}/nginx/conf/waf}"
WAF_REPO="${WAF_REPO:-https://github.com/loveshell/ngx_lua_waf.git}"
FPM_CONF="${FPM_CONF:-${LNMP_ROOT}/php/etc/php-fpm.conf}"
FPM_BIN="${FPM_BIN:-${LNMP_ROOT}/php/sbin/php-fpm}"
FPM_POOL_DIR="${FPM_POOL_DIR:-${LNMP_ROOT}/php/etc/php-fpm.d}"

log() { printf '[lightpanel] %s\n' "$*"; }
die() { printf '[lightpanel] ERROR: %s\n' "$*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "必须以 root 运行"
[[ -x "$NGINX_BIN" ]] || die "缺少 nginx: $NGINX_BIN"
[[ -f "$NGINX_CONF" ]] || die "缺少 nginx.conf: $NGINX_CONF"
[[ -f "$FPM_CONF" ]] || die "缺少 php-fpm.conf: $FPM_CONF"

log "确认 ngx_lua_waf 目录: $WAF_DIR"
if [[ ! -f "${WAF_DIR}/config.lua" ]]; then
  command -v git >/dev/null || die "缺少 git，无法克隆 ngx_lua_waf（Debian 12 可执行 apt install -y git）"
  git clone --depth 1 "$WAF_REPO" "$WAF_DIR"
fi
if [[ -f "$WAF_DIR/config.lua" ]]; then
  cp -n "$WAF_DIR/config.lua" "$WAF_DIR/config.lua.lightpanel.bak" || true
  sed -i "s|^RulePath = .*|RulePath = \"${WAF_DIR}/wafconf/\"|" "$WAF_DIR/config.lua"
  sed -i 's/ngx\.re\.match/ngx.re.find/g' "$WAF_DIR"/*.lua
fi
mkdir -p "${WAF_DIR}/wafconf" "${LOG_ROOT}/hack"
chown -R www:www "${LOG_ROOT}/hack" 2>/dev/null || true

if ! grep -q 'init_by_lua_file.*waf/init.lua' "$NGINX_CONF"; then
  cp -p "$NGINX_CONF" "${NGINX_CONF}.lightpanel.bak"
  TMP_FILE="$(mktemp)"
  awk -v waf="$WAF_DIR" '
    /^http([[:space:]]*\{)?[[:space:]]*$/ && !done {
      print
      if ($0 !~ /\{/) { if ((getline nextline) > 0) print nextline }
      print "    lua_package_path \"" waf "/?.lua;/usr/local/nginx/lib/lua/?.lua;;\";"
      print "    lua_shared_dict limit 10m;"
      print "    init_by_lua_file " waf "/init.lua;"
      done = 1
      next
    }
    { print }
  ' "$NGINX_CONF" > "$TMP_FILE"
  cat "$TMP_FILE" > "$NGINX_CONF"
  rm -f "$TMP_FILE"
  if ! "$NGINX_BIN" -t; then
    cp -p "${NGINX_CONF}.lightpanel.bak" "$NGINX_CONF"
    die "nginx.conf 注入 WAF 配置后校验失败，已回滚"
  fi
fi

log "准备站点、日志、备份目录及独立 PHP-FPM pool 目录"
mkdir -p "$SITE_ROOT" "$LOG_ROOT" "$BACKUP_ROOT" "$FPM_POOL_DIR"

if ! grep -q 'php-fpm.d/\*\.conf' "$FPM_CONF"; then
  cp -p "$FPM_CONF" "${FPM_CONF}.lightpanel.bak"
  # include 必须放在末尾：放在 [global] 中会使后续 pid/error_log 等全局指令被当成 pool 项
  printf '\ninclude = etc/php-fpm.d/*.conf\n' >> "$FPM_CONF"
  if ! "$FPM_BIN" -t; then
    cp -p "${FPM_CONF}.lightpanel.bak" "$FPM_CONF"
    die "php-fpm.conf 注入 include 后校验失败，已回滚"
  fi
fi

log "环境补齐完成"
