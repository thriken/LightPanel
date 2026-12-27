#!/usr/bin/env bash
# LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
# 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名）
# LightPanel 卸载脚本
# 原则：只删除面板自身文件；客户 webroot、证书与数据库不删除。
# 交互确认：
#   1) 卸载前提示并支持直接备份数据库
#   2) 询问是否同时卸载 LNMP（默认否；即使卸载也保留 webroot 与证书）
# 非交互：BACKUP_DB=y/n UNINSTALL_LNMP=y/n UNINSTALL_CONFIRM=y sudo bash uninstall.sh
set -euo pipefail
export PATH="${PATH:+${PATH}:}/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CONF="${LIGHTPANEL_CONF:-/etc/lightpanel/panel.conf}"
SITE_ROOT='/home/www'
LOG_ROOT='/home/wwwlogs'
BACKUP_ROOT='/home/wwwbackup'
VHOST_DIR='/usr/local/nginx/conf/vhost'
POOL_DIR='/usr/local/php/etc/php-fpm.d'
NGINX_CONF='/usr/local/nginx/conf/nginx.conf'
FPM_CONF='/usr/local/php/etc/php-fpm.conf'
WAF_DIR='/usr/local/nginx/conf/waf'
DOC_ROOT='/home/www/panel'
APP_ROOT='/opt/lightpanel'
DB_CNF='/etc/lightpanel/db.cnf'
ACME_HOME='/usr/local/acme.sh'

if [[ -r "$CONF" ]]; then
  # shellcheck disable=SC1090
  source "$CONF"
  SITE_ROOT="${site_root:-$SITE_ROOT}"
  LOG_ROOT="${log_root:-$LOG_ROOT}"
  BACKUP_ROOT="${backup_root:-$BACKUP_ROOT}"
  VHOST_DIR="${vhost_dir:-$VHOST_DIR}"
  POOL_DIR="${fpm_pool_dir:-$POOL_DIR}"
  NGINX_CONF="${nginx_conf:-$NGINX_CONF}"
  FPM_CONF="${fpm_conf:-$FPM_CONF}"
  WAF_DIR="${waf_dir:-$WAF_DIR}"
  DOC_ROOT="${doc_root:-$DOC_ROOT}"
  APP_ROOT="${app_root:-$APP_ROOT}"
  DB_CNF="${db_cnf:-$DB_CNF}"
fi
NGINX_DIR="$(dirname "$NGINX_CONF")"
SSL_DIR="${NGINX_DIR}/ssl"
NGINX_BIN="${NGINX_DIR}/sbin/nginx"
FPM_BIN="$(dirname "$(dirname "$FPM_CONF")")/sbin/php-fpm"

log() { printf '[lightpanel-uninstall] %s\n' "$*"; }
die() { printf '[lightpanel-uninstall] ERROR: %s\n' "$*" >&2; exit 1; }
ask() {
  local prompt="$1" dflt="$2" ans
  if [[ -t 0 ]]; then
    read -r -p "${prompt} " ans || ans="$dflt"
  else
    ans="$dflt"
  fi
  printf '%s' "${ans:-$dflt}"
}

[[ $EUID -eq 0 ]] || die "必须以 root 运行"
TS="$(date +%Y%m%d-%H%M%S)"
UNINSTALL_DIR="${BACKUP_ROOT}/uninstall-${TS}"
mkdir -p "${UNINSTALL_DIR}/config"
chmod 700 "$UNINSTALL_DIR"

echo "==================== LightPanel 卸载说明 ===================="
echo "将删除（仅面板自身）："
echo "  - ${VHOST_DIR}/zz-lightpanel*.conf"
echo "  - ${POOL_DIR}/lightpanel.conf"
echo "  - /etc/sudoers.d/lightpanel、/etc/lightpanel、${APP_ROOT}、${DOC_ROOT}"
echo "  - /tmp/lightpanel.sock、${LOG_ROOT}/lightpanel*.log"
echo "将保留（客户数据，绝不删除）："
echo "  - ${SITE_ROOT} 下所有站点 webroot 与 ssl 证书目录"
echo "  - ${SSL_DIR} 与 ${ACME_HOME} 证书目录"
echo "  - ${BACKUP_ROOT} 备份目录、${LOG_ROOT} 客户日志"
echo "  - 数据库（除非您明确选择同时卸载 LNMP）"
echo "==========================================================="

CONFIRM="$(ask '确认卸载 LightPanel？[y/N]' "${UNINSTALL_CONFIRM:-}")"
case "${CONFIRM,,}" in y|yes) ;; *) log "已取消"; exit 0 ;; esac

# ---- 1. 卸载前数据库备份 ----
BACKUP_ANS="$(ask '卸载前是否立即备份全部数据库？[Y/n]' "${BACKUP_DB:-}")"
case "${BACKUP_ANS,,}" in
  n|no)
    log "已跳过数据库备份（建议先执行: sudo bash ${APP_ROOT}/backup.sh --all）"
    ;;
  *)
    BACKUP_SCRIPT="${SCRIPT_DIR}/backup.sh"
    [[ -f "$BACKUP_SCRIPT" ]] || BACKUP_SCRIPT="${APP_ROOT}/backup.sh"
    if [[ -f "$BACKUP_SCRIPT" ]]; then
      log "开始备份数据库..."
      if bash "$BACKUP_SCRIPT" --db-only --out "${UNINSTALL_DIR}/pre-uninstall-db"; then
        log "数据库备份完成: ${UNINSTALL_DIR}/pre-uninstall-db"
      else
        GO_ON="$(ask '数据库备份失败，仍要继续卸载？[y/N]' 'n')"
        case "${GO_ON,,}" in y|yes) ;; *) die "已中止卸载" ;; esac
      fi
    else
      log "警告: 未找到 backup.sh，无法自动备份数据库"
      GO_ON="$(ask '未备份数据库，仍要继续卸载？[y/N]' 'n')"
      case "${GO_ON,,}" in y|yes) ;; *) die "已中止卸载" ;; esac
    fi
    ;;
esac

# ---- 2. 询问是否卸载 LNMP ----
LNMP_ANS="$(ask '是否同时将 LNMP 环境一起卸载？[y/N]' "${UNINSTALL_LNMP:-}")"
UNINSTALL_LNMP=0
case "${LNMP_ANS,,}" in
  y|yes)
    UNINSTALL_LNMP=1
    echo "注意：卸载 LNMP 会移除 Nginx/PHP/数据库程序与数据目录；"
    echo "      客户 webroot、SSL 证书与 acme.sh 目录会额外保留并还原到原位置。"
    ;;
esac

# ---- 3. 备份面板配置到卸载目录 ----
for p in /etc/lightpanel/* /etc/sudoers.d/lightpanel "${NGINX_CONF}.lightpanel.bak" "${FPM_CONF}.lightpanel.bak"; do
  [[ -e "$p" ]] || continue
  [[ -f "$p" ]] || continue
  cp -p "$p" "${UNINSTALL_DIR}/config/" 2>/dev/null || true
done
if [[ -f "${DOC_ROOT}/data/state.json" ]]; then
  cp -p "${DOC_ROOT}/data/state.json" "${UNINSTALL_DIR}/config/state.json" 2>/dev/null || true
fi
cp -p "$NGINX_CONF" "${UNINSTALL_DIR}/config/nginx.conf.before-uninstall" 2>/dev/null || true
cp -p "$FPM_CONF" "${UNINSTALL_DIR}/config/php-fpm.conf.before-uninstall" 2>/dev/null || true
log "面板配置已留档: ${UNINSTALL_DIR}/config"

# ---- 4. 移除面板 vhost 与 FPM pool ----
for f in "${VHOST_DIR}/zz-lightpanel.conf" "${VHOST_DIR}/zz-lightpanel-backend.conf"; do
  if [[ -f "$f" ]]; then
    mv "$f" "${UNINSTALL_DIR}/config/$(basename "$f")"
    log "已移除面板 vhost: $f"
  fi
done
if [[ -x "$NGINX_BIN" ]] && "$NGINX_BIN" -t >/dev/null 2>&1; then
  if command -v lnmp >/dev/null 2>&1; then
    lnmp nginx reload >/dev/null 2>&1 || "$NGINX_BIN" -s reload >/dev/null 2>&1 || true
  else
    "$NGINX_BIN" -s reload >/dev/null 2>&1 || /etc/init.d/nginx reload >/dev/null 2>&1 || true
  fi
fi

if [[ -f "${POOL_DIR}/lightpanel.conf" ]]; then
  mv "${POOL_DIR}/lightpanel.conf" "${UNINSTALL_DIR}/config/lightpanel-fpm.conf"
  log "已移除面板 FPM pool: ${POOL_DIR}/lightpanel.conf"
fi
if [[ -x "$FPM_BIN" ]] && "$FPM_BIN" -t >/dev/null 2>&1; then
  if command -v lnmp >/dev/null 2>&1; then
    lnmp php-fpm reload >/dev/null 2>&1 || "$FPM_BIN" -s reload >/dev/null 2>&1 || true
  else
    /etc/init.d/php-fpm reload >/dev/null 2>&1 || true
  fi
fi

# ---- 5. 清理 LightPanel 对 nginx.conf / php-fpm.conf 的注入（不影响客户站点） ----
if [[ -f "$NGINX_CONF" ]]; then
  cp -p "$NGINX_CONF" "${UNINSTALL_DIR}/config/nginx.conf.before-cleanup"
  TMP="$(mktemp)"
  awk '
    /lua_package_path.*waf\/\?\.lua/ { next }
    /lua_shared_dict limit 10m;/ { next }
    /init_by_lua_file.*waf\/init.lua/ { next }
    { print }
  ' "$NGINX_CONF" > "$TMP"
  cat "$TMP" > "$NGINX_CONF"
  rm -f "$TMP"
  # 恢复 default_server 与曾被停用的 LNMP 默认站
  if ! grep -qE 'listen 80[^;]*default_server' "$NGINX_CONF" \
     && ! grep -qE 'listen 80[^;]*default_server' "${VHOST_DIR}"/*.conf 2>/dev/null; then
    sed -i 's/^[[:space:]]*listen 80;$/listen 80 default_server;/' "$NGINX_CONF"
  fi
  for disabled in "${VHOST_DIR}"/*.lightpanel-disabled; do
    [[ -f "$disabled" ]] || continue
    target="${disabled%.lightpanel-disabled}.conf"
    [[ -e "$target" ]] || mv "$disabled" "$target"
  done
  if [[ -x "$NGINX_BIN" ]] && ! "$NGINX_BIN" -t >/dev/null 2>&1; then
    cp -p "${UNINSTALL_DIR}/config/nginx.conf.before-cleanup" "$NGINX_CONF"
    log "nginx.conf 清理校验失败，已回滚"
  else
    log "已清理 nginx.conf 中的 LightPanel WAF 注入"
  fi
fi

# 若 php-fpm.d 下已无其他 pool，移除 LightPanel 追加的 include
if [[ -x "$FPM_BIN" && -f "$FPM_CONF" ]] && ! compgen -G "${POOL_DIR}/*.conf" >/dev/null; then
  if grep -q 'include = etc/php-fpm.d/\*\.conf' "$FPM_CONF"; then
    cp -p "$FPM_CONF" "${UNINSTALL_DIR}/config/php-fpm.conf.before-cleanup"
    TMP="$(mktemp)"
    grep -v 'include = etc/php-fpm.d/\*\.conf' "$FPM_CONF" > "$TMP" || true
    if "$FPM_BIN" -t -y "$TMP" >/dev/null 2>&1; then
      cat "$TMP" > "$FPM_CONF"
      log "已移除 php-fpm.conf 中的 pool include"
    else
      log "php-fpm.conf 清理校验未通过，保留原配置"
    fi
    rm -f "$TMP"
  fi
fi

# ---- 6. 删除面板自身文件 ----
rm -f /etc/sudoers.d/lightpanel
rm -rf -- /etc/lightpanel
rm -f /tmp/lightpanel.sock
rm -f "${LOG_ROOT}"/lightpanel*.log
cd /
rm -rf -- "$DOC_ROOT" "$APP_ROOT" /usr/local/lightpanel
log "面板文件已卸载（客户 webroot 与证书保持原样）"

# ---- 7. 可选：安全卸载 LNMP（保留 webroot 与证书） ----
uninstall_lnmp_safe() {
  local preserve="${UNINSTALL_DIR}/preserved"
  mkdir -p "$preserve"
  log "安全卸载 LNMP：先暂存证书与站点配置..."

  # 暂存会被 LNMP 官方卸载脚本连带删除的目录
  local saved=()
  if [[ -d "$SSL_DIR" ]]; then
    mv "$SSL_DIR" "${preserve}/nginx-conf-ssl"; saved+=("${SSL_DIR}<-${preserve}/nginx-conf-ssl")
  fi
  if [[ -d "$VHOST_DIR" ]]; then
    mv "$VHOST_DIR" "${preserve}/nginx-conf-vhost"; saved+=("${VHOST_DIR}<-${preserve}/nginx-conf-vhost")
  fi
  if [[ -d "$ACME_HOME" ]]; then
    mv "$ACME_HOME" "${preserve}/acme.sh"; saved+=("${ACME_HOME}<-${preserve}/acme.sh")
  fi

  local lnmp_dir='' uninstaller=''
  for d in /root/lnmp2.4 /root/lnmp*; do
    [[ -f "${d}/uninstall.sh" ]] || continue
    lnmp_dir="$d"; uninstaller="${d}/uninstall.sh"; break
  done

  local rc=0
  if [[ -n "$uninstaller" ]]; then
    log "执行 LNMP 官方卸载脚本: ${uninstaller}"
    (cd "$lnmp_dir" && printf '1\n\n\n\n' | bash ./uninstall.sh > "${UNINSTALL_DIR}/lnmp-uninstall.log" 2>&1) || rc=$?
  else
    log "未找到 LNMP 官方卸载脚本，执行受控清理"
    command -v lnmp >/dev/null 2>&1 && lnmp stop >/dev/null 2>&1 || true
    /etc/init.d/nginx stop >/dev/null 2>&1 || true
    /etc/init.d/php-fpm stop >/dev/null 2>&1 || true
    /etc/init.d/mysql stop >/dev/null 2>&1 || true
    /etc/init.d/mariadb stop >/dev/null 2>&1 || true
    rm -rf -- /usr/local/nginx /usr/local/php /usr/local/mysql /usr/local/mariadb /usr/local/zend \
      /etc/init.d/nginx /etc/init.d/php-fpm /etc/init.d/mysql /etc/init.d/mariadb \
      /etc/systemd/system/nginx.service /etc/systemd/system/php-fpm.service \
      /etc/systemd/system/mysql.service /etc/systemd/system/mariadb.service \
      /bin/lnmp || rc=$?
  fi

  # 无论卸载成功或失败，都把证书/站点配置还原到原位置
  local item src dst
  for item in "${saved[@]:-}"; do
    [[ -n "$item" ]] || continue
    dst="${item%%<*}"
    src="${item##*<-}"
    mkdir -p "$(dirname "$dst")"
    [[ -d "$dst" ]] || cp -a "$src" "$dst"
  done

  if [[ "$rc" -ne 0 ]]; then
    log "LNMP 卸载过程返回 ${rc}，日志: ${UNINSTALL_DIR}/lnmp-uninstall.log"
  else
    log "LNMP 已卸载，客户 webroot 与证书已保留在原位置"
  fi
}

if [[ "$UNINSTALL_LNMP" -eq 1 ]]; then
  uninstall_lnmp_safe
fi

echo "==================== 卸载完成 ===================="
echo "保留的客户 webroot : ${SITE_ROOT}"
echo "保留的证书目录     : ${SSL_DIR}、${ACME_HOME}（若原本存在）"
echo "数据库备份/配置留档: ${UNINSTALL_DIR}"
echo "重装面板后可运行     : sudo bash backup.sh --all"
echo "==============================================="
