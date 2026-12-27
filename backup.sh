#!/usr/bin/env bash
# LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
# 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名）
# LightPanel 备份脚本：以站点为基准，备份配置、证书、数据库与 webroot 文件
# 用法：
#   sudo bash backup.sh                       # 全量备份（配置 + 全部站点的 webroot/证书/数据库）
#   sudo bash backup.sh --site example.com    # 仅备份指定站点（含全局配置与其关联数据库）
#   sudo bash backup.sh --db-only             # 仅备份数据库（卸载前快速备份）
#   sudo bash backup.sh --no-db               # 跳过数据库
#   sudo bash backup.sh --out /path/to/dir    # 指定输出目录
#   sudo bash backup.sh --keep 7              # 仅保留最近 7 份 full-* 备份
#   sudo bash backup.sh --list                # 列出已有备份
set -euo pipefail
export PATH="${PATH:+${PATH}:}/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"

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
  DB_CNF="${db_cnf:-$DB_CNF}"
fi
CONF_DIR="$(dirname "$CONF")"
SSL_DIR="$(dirname "$NGINX_CONF")/ssl"
STATE_FILE="${DOC_ROOT}/data/state.json"

log() { printf '[lightpanel-backup] %s\n' "$*"; }
die() { printf '[lightpanel-backup] ERROR: %s\n' "$*" >&2; exit 1; }

MODE='all'
ONLY_SITE=''
WITH_DB=1
OUT_DIR=''
KEEP=0
DO_LIST=0

while [[ $# -gt 0 ]]; do
  case "$1" in
    --all)     MODE='all' ;;
    --db-only) MODE='db-only' ;;
    --site)
      [[ $# -ge 2 ]] || die "--site 需要域名参数"
      MODE='site'; ONLY_SITE="$2"; shift
      ;;
    --no-db)   WITH_DB=0 ;;
    --out)
      [[ $# -ge 2 ]] || die "--out 需要目录参数"
      OUT_DIR="$2"; shift
      ;;
    --keep)
      [[ $# -ge 2 && "$2" =~ ^[0-9]+$ ]] || die "--keep 需要非负整数"
      KEEP="$2"; shift
      ;;
    --list)    DO_LIST=1 ;;
    -h|--help) sed -n '2,14p' "$0"; exit 0 ;;
    *) die "未知参数: $1" ;;
  esac
  shift
done

[[ $EUID -eq 0 ]] || die "必须以 root 运行"
mkdir -p "$BACKUP_ROOT"

if [[ "$DO_LIST" -eq 1 ]]; then
  log "备份目录: ${BACKUP_ROOT}"
  find "$BACKUP_ROOT" -maxdepth 1 -mindepth 1 -type d \( -name 'full-*' -o -name 'site-*' -o -name 'db-*' \) \
    -printf '%TY-%Tm-%Td %TH:%TM  %s  %f\n' | sort -r || true
  exit 0
fi

TS="$(date +%Y%m%d-%H%M%S)"
PREFIX='full'
[[ "$MODE" == 'db-only' ]] && PREFIX='db'
[[ "$MODE" == 'site' ]] && PREFIX="site-${ONLY_SITE//./_}"
if [[ -z "$OUT_DIR" ]]; then
  OUT_DIR="${BACKUP_ROOT}/${PREFIX}-${TS}"
fi
mkdir -p "$OUT_DIR"
chmod 700 "$OUT_DIR"

TMP_ERR="$(mktemp)"
cleanup() { rm -f "$TMP_ERR"; }
trap cleanup EXIT

# ---- 数据库工具函数 ----
db_list() {
  [[ -r "$DB_CNF" ]] || return 0
  command -v mysql >/dev/null 2>&1 || return 0
  mysql --defaults-file="$DB_CNF" --batch --skip-column-names -e 'SHOW DATABASES' 2>/dev/null \
    | grep -vE '^(information_schema|mysql|performance_schema|sys)$' || true
}

dump_db() {
  local db="$1" target="$2"
  [[ "$db" =~ ^[a-zA-Z0-9_]+$ ]] || { log "跳过非法库名: $db"; return 0; }
  command -v mysqldump >/dev/null 2>&1 || { log "未找到 mysqldump，跳过数据库 $db"; return 0; }
  if mysqldump --defaults-file="$DB_CNF" --single-transaction --quick --routines --events --triggers \
      --default-character-set=utf8mb4 "$db" 2>"$TMP_ERR" | gzip -c > "$target"; then
    chmod 600 "$target"
    log "数据库已备份: $db -> ${target#${OUT_DIR}/}"
  else
    log "警告: 数据库 $db 备份失败: $(head -n 2 "$TMP_ERR" | tr '\n' ' ')"
    rm -f "$target"
    return 1
  fi
}

# ---- 站点发现（state.json + vhost + webroot + 证书目录） ----
declare -A SITE_DB=()
declare -A DOMAINS=()

if [[ -f "$STATE_FILE" ]] && command -v php >/dev/null 2>&1; then
  while IFS=$'\t' read -r dom db; do
    [[ -n "$dom" ]] || continue
    DOMAINS["$dom"]=1
    SITE_DB["$dom"]="$db"
  done < <(php -r '
    $p = $argv[1];
    $d = is_file($p) ? json_decode((string) file_get_contents($p), true) : [];
    if (!is_array($d)) { $d = []; }
    foreach (($d["sites"] ?? []) as $k => $v) {
      if (is_string($k) && $k !== "") {
        echo $k . "\t" . (string) (is_array($v) ? ($v["db"] ?? "") : "") . "\n";
      }
    }
    foreach (($d["certs"] ?? []) as $k => $v) {
      if (is_string($k) && $k !== "") { echo $k . "\t\n"; }
    }
  ' "$STATE_FILE" 2>/dev/null || true)
fi

if [[ -d "$VHOST_DIR" ]]; then
  for f in "$VHOST_DIR"/*.conf; do
    [[ -f "$f" ]] || continue
    base="$(basename "$f" .conf)"
    [[ "$base" == zz-lightpanel* ]] && continue
    DOMAINS["$base"]=1
  done
fi
if [[ -d "$SITE_ROOT" ]]; then
  for d in "$SITE_ROOT"/*; do
    [[ -d "$d" ]] || continue
    base="$(basename "$d")"
    [[ "$base" == 'panel' ]] && continue
    DOMAINS["$base"]=1
  done
fi
if [[ -d "$SSL_DIR" ]]; then
  for d in "$SSL_DIR"/*; do
    [[ -d "$d" ]] || continue
    DOMAINS["$(basename "$d")"]=1
  done
fi

# 验证域名安全性，防止路径穿越
safe_domain() {
  [[ "$1" =~ ^[a-zA-Z0-9]([a-zA-Z0-9._-]{0,252}[a-zA-Z0-9])?$ ]] && [[ "$1" != *'..'* ]]
}

# ---- 1. 全局配置备份 ----
backup_config() {
  local cfg_dir="${OUT_DIR}/config"
  mkdir -p "$cfg_dir"
  local paths=() p
  for p in \
    "$CONF" \
    "${CONF_DIR}/admin.json" \
    "${CONF_DIR}/db.cnf" \
    "${CONF_DIR}/dns.env" \
    "${CONF_DIR}/acme.env" \
    "${CONF_DIR}/sudoers.d-lightpanel" \
    '/etc/sudoers.d/lightpanel' \
    "$NGINX_CONF" "${NGINX_CONF}.lightpanel.bak" \
    "$FPM_CONF" "${FPM_CONF}.lightpanel.bak" \
    "${POOL_DIR}/lightpanel.conf" \
    "${VHOST_DIR}/zz-lightpanel.conf" \
    "${VHOST_DIR}/zz-lightpanel-backend.conf" \
    "$STATE_FILE" \
    "$(dirname "$STATE_FILE")/db-credentials.json" \
    "${WAF_DIR}/config.lua" \
    "${ACME_HOME}/account.conf" \
    "${ACME_HOME}/ca.conf"
  do
    [[ -f "$p" ]] && paths+=("${p#/}")
  done
  if [[ ${#paths[@]} -gt 0 ]]; then
    tar czf "${cfg_dir}/config.tar.gz" -C / "${paths[@]}" 2>/dev/null || true
    chmod 600 "${cfg_dir}/config.tar.gz"
  fi
  if [[ -d "${WAF_DIR}/wafconf" ]]; then
    tar czf "${cfg_dir}/wafconf.tar.gz" -C "$WAF_DIR" wafconf 2>/dev/null || true
  fi
  log "全局配置已备份: config/"
}

# ---- 2. 数据库备份 ----
declare -A DUMPED_DB=()
backup_databases() {
  local db target
  mkdir -p "${OUT_DIR}/databases"
  while IFS= read -r db; do
    [[ -n "$db" ]] || continue
    target="${OUT_DIR}/databases/${db}.sql.gz"
    if dump_db "$db" "$target"; then
      DUMPED_DB["$db"]="$target"
    fi
  done < <(db_list)
}

# ---- 3. 按站点备份 ----
backup_site() {
  local domain="$1" sdir="${OUT_DIR}/sites/$1" db vhost pool p
  safe_domain "$domain" || { log "跳过非法站点名: $domain"; return 0; }
  mkdir -p "$sdir"

  local webroot="${SITE_ROOT}/${domain}"
  if [[ -d "$webroot" ]]; then
    tar czf "${sdir}/webroot.tar.gz" -C "$SITE_ROOT" "$domain" 2>/dev/null || true
    log "站点目录已备份: ${domain} -> sites/${domain}/webroot.tar.gz"
  fi

  # 证书：站点 ssl 目录 + Nginx ssl 目录 + vhost 中引用的证书文件
  mkdir -p "${sdir}/certs"
  local cert_found=0
  if [[ -d "${webroot}/ssl" ]]; then
    cp -a "${webroot}/ssl/." "${sdir}/certs/" 2>/dev/null || true
    cert_found=1
  fi
  if [[ -d "${SSL_DIR}/${domain}" ]]; then
    cp -a "${SSL_DIR}/${domain}/." "${sdir}/certs/" 2>/dev/null || true
    cert_found=1
  fi
  vhost="${VHOST_DIR}/${domain}.conf"
  if [[ -f "$vhost" ]]; then
    cp -p "$vhost" "${sdir}/vhost.conf"
    while IFS= read -r p; do
      p="${p%;}"
      [[ -f "$p" ]] || continue
      cp -p "$p" "${sdir}/certs/" 2>/dev/null || true
      cert_found=1
    done < <(grep -E '^[[:space:]]*ssl_certificate(_key)?[[:space:]]' "$vhost" 2>/dev/null | awk '{print $2}' || true)
  fi
  pool="${POOL_DIR}/${domain//./_}.conf"
  [[ -f "$pool" ]] && cp -p "$pool" "${sdir}/pool.conf"
  if [[ "$cert_found" -eq 1 ]]; then
    chmod -R go-rwx "${sdir}/certs"
    log "站点证书已备份: ${domain} -> sites/${domain}/certs/"
  else
    rmdir "${sdir}/certs" 2>/dev/null || true
  fi

  db="${SITE_DB[$domain]:-}"
  if [[ -n "$db" && -n "${DUMPED_DB[$db]:-}" ]]; then
    cp -p "${DUMPED_DB[$db]}" "${sdir}/db.sql.gz"
    log "站点关联数据库已关联: ${domain} -> ${db}"
  fi
}

case "$MODE" in
  db-only)
    [[ "$WITH_DB" -eq 1 ]] || die "--db-only 不能与 --no-db 同时使用"
    backup_databases
    ;;
  all|site)
    backup_config
    if [[ "$WITH_DB" -eq 1 ]]; then
      backup_databases
      # 未在 state.json 记录的站点，按面板命名规则（域名 ./- 换 _）关联同名数据库
      for dom in "${!DOMAINS[@]}"; do
        [[ -n "${SITE_DB[$dom]:-}" ]] && continue
        guess="${dom//[.-]/_}"
        [[ -n "${DUMPED_DB[$guess]:-}" ]] && SITE_DB["$dom"]="$guess"
      done
    fi
    if [[ "$MODE" == 'site' ]]; then
      safe_domain "$ONLY_SITE" || die "非法站点名: $ONLY_SITE"
      [[ -n "${DOMAINS[$ONLY_SITE]:-}" ]] || log "警告: 未发现站点 ${ONLY_SITE} 的 vhost/webroot，仍尝试备份关联数据"
      if [[ -z "${SITE_DB[$ONLY_SITE]:-}" ]]; then
        guess="${ONLY_SITE//[.-]/_}"
        [[ -n "${DUMPED_DB[$guess]:-}" ]] && SITE_DB["$ONLY_SITE"]="$guess"
      fi
      backup_site "$ONLY_SITE"
    else
      while IFS= read -r dom; do
        [[ -n "$dom" ]] && backup_site "$dom"
      done < <(printf '%s\n' "${!DOMAINS[@]}" | sort)
    fi
    ;;
esac

# ---- 清单与校验 ----
(cd "$OUT_DIR" && find . -type f -printf '%P\t%s bytes\n' | sort > manifest.txt)
(cd "$OUT_DIR" && find . -type f -print0 | sort -z | xargs -0 sha256sum > sha256sums.txt 2>/dev/null) || true
chmod 600 "${OUT_DIR}/manifest.txt" "${OUT_DIR}/sha256sums.txt"

# 按 --keep 清理旧备份
if [[ "$KEEP" -gt 0 ]]; then
  mapfile -t old < <(find "$BACKUP_ROOT" -maxdepth 1 -mindepth 1 -type d -name 'full-*' -printf '%T@\t%p\n' \
    | sort -rn | awk -v k="$KEEP" 'NR>k {sub(/^[^\t]*\t/, "", $0); print}')
  for d in "${old[@]:-}"; do
    [[ -n "$d" && -d "$d" ]] && rm -rf -- "$d" && log "已清理旧备份: $d"
  done
fi

log "备份完成: ${OUT_DIR}（站点 ${#DOMAINS[@]} 个，数据库 ${#DUMPED_DB[@]} 个，大小 $(du -sh "$OUT_DIR" | awk '{print $1}')）"
