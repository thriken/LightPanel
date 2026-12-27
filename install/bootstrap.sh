#!/usr/bin/env bash
# LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
# 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名）
# LightPanel 第二步：部署面板站点、随机端口/入口、独立用户与 FPM pool、凭据与 sudoers
# 用法：sudo DB_ROOT_PASSWORD='<LNMP 数据库 root 密码>' bash install/bootstrap.sh
set -euo pipefail

CONF_DIR="/etc/lightpanel"
APP_ROOT="/opt/lightpanel"
DOC_ROOT="/home/www/panel"
SITE_ROOT="/home/www"
PANEL_USER="lpuser"
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
HELPER="${APP_ROOT}/bin/lightpanel-ctl"

log() { printf '[lightpanel] %s\n' "$*"; }
die() { printf '[lightpanel] ERROR: %s\n' "$*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "必须以 root 运行"
command -v php >/dev/null || die "缺少 PHP CLI"
[[ -n "${DB_ROOT_PASSWORD:-}" ]] || die "请通过 DB_ROOT_PASSWORD 传入 LNMP 数据库 root 密码"

# 尽早校验数据库凭据，避免写错密码留下半套安装
find_mysql_sock() {
  local s
  for s in /tmp/mysql.sock /usr/local/mysql/var/mysql.sock /usr/local/mariadb/var/mysql.sock /var/run/mysqld/mysqld.sock; do
    [[ -S "$s" ]] && { printf '%s' "$s"; return 0; }
  done
  return 1
}
MYSQL_SOCK="$(find_mysql_sock)" || die "未找到 MySQL/MariaDB socket"
command -v mysql >/dev/null || die "缺少 mysql 客户端"
MYSQL_PWD="$DB_ROOT_PASSWORD" mysql --socket="$MYSQL_SOCK" -u root -e 'SELECT 1' >/dev/null 2>&1 \
  || die "数据库 root 凭据校验失败（socket=${MYSQL_SOCK}），请检查密码后重试"

# 随机端口（避开常用端口与已监听端口；兼容未装 iproute2 的精简 Debian 12）
port_in_use() {
  if command -v ss >/dev/null 2>&1; then
    ss -ltn 2>/dev/null | awk '{print $4}' | grep -q ":${1}\$"
  elif command -v netstat >/dev/null 2>&1; then
    netstat -ltn 2>/dev/null | awk '{print $4}' | grep -q ":${1}\$"
  else
    return 1
  fi
}
pick_port() {
  local p
  for _ in $(seq 1 50); do
    p=$(( (RANDOM % 55536) + 10000 ))
    case "$p" in 9000|8080|8443|8888|3306|6379|11211) continue ;; esac
    if ! port_in_use "$p"; then
      printf '%s' "$p"; return 0
    fi
  done
  return 1
}
rand_pass() { od -An -tx1 -N12 /dev/urandom | tr -d ' \n'; }
rand_user() { php -r '$a="abcdefghijklmnopqrstuvwxyz";$s="";for($i=0;$i<5;$i++)$s.=$a[random_int(0,25)];echo $s;'; }

# 1. 面板专用公网端口：交互时可自定义，留空随机；非交互用 LP_PORT
_PORT_INPUT="${LP_PORT:-}"
if [[ -z "$_PORT_INPUT" && -t 0 ]]; then
  while true; do
    read -r -p '请设置面板专用端口（10000-65535，留空随机）: ' _PORT_INPUT
    [[ -z "$_PORT_INPUT" ]] && break
    if [[ "$_PORT_INPUT" =~ ^[0-9]+$ ]] && (( _PORT_INPUT >= 10000 && _PORT_INPUT <= 65535 )) && ! port_in_use "$_PORT_INPUT"; then
      break
    fi
    log "端口非法或已被占用，请重输（10000-65535）"
    _PORT_INPUT=''
  done
fi
if [[ -n "$_PORT_INPUT" ]]; then
  PORT="$_PORT_INPUT"
  [[ "$PORT" =~ ^[0-9]+$ ]] && (( PORT >= 10000 && PORT <= 65535 )) || die "面板端口非法：需 10000-65535"
  if port_in_use "$PORT"; then die "面板端口 ${PORT} 已被占用，请换一个"; fi
else
  PORT="$(pick_port)" || die "无法分配随机面板端口"
fi
BACKEND_PORT="$(pick_port)" || die "无法分配内部后端端口"
[[ "$BACKEND_PORT" != "$PORT" ]] || BACKEND_PORT="$(pick_port)" || die "无法分配内部后端端口"

# 2. 入口路径
if [[ -n "${LP_ENTRY:-}" ]]; then
  ENTRY_RAW="$LP_ENTRY"
elif [[ -t 0 ]]; then
  read -r -p '请设置面板入口路径（字母/数字/-/_，3-32 位，默认 panel）: ' ENTRY_RAW
else
  ENTRY_RAW='panel'
fi
ENTRY_RAW="${ENTRY_RAW:-panel}"
ENTRY_RAW="${ENTRY_RAW#/}"
ENTRY_RAW="${ENTRY_RAW%/}"
if [[ ! "$ENTRY_RAW" =~ ^[a-zA-Z0-9_-]{3,32}$ ]]; then
  die "入口路径非法：仅支持 3-32 位字母/数字/-/_，例如 mypanel"
fi
ENTRY="/${ENTRY_RAW}"

# 3. 管理员用户名：交互时可自定义，留空随机 5 位字母
valid_admin_user() {
  local u="$1" lower
  [[ "$u" =~ ^[a-zA-Z0-9_-]{5,15}$ ]] || return 1
  lower="$(printf '%s' "$u" | tr '[:upper:]' '[:lower:]')"
  case "$lower" in root|admin|manager) return 1 ;; esac
  return 0
}
if [[ -n "${LP_USER:-}" ]]; then
  ADMIN_USER="$LP_USER"
elif [[ -t 0 ]]; then
  while true; do
    read -r -p '请设置管理员用户名（5-15 位字母/数字/-/_，禁用 root/admin/manager，留空随机）: ' ADMIN_USER
    [[ -z "$ADMIN_USER" ]] && { ADMIN_USER="$(rand_user)"; break; }
    if valid_admin_user "$ADMIN_USER"; then break; fi
    log "用户名非法，请重输"
  done
else
  ADMIN_USER="$(rand_user)"
fi
valid_admin_user "$ADMIN_USER" || die "用户名非法：需 5-15 位字母/数字/-/_，且不能为 root/admin/manager"

# 4. 管理员密码：与 PHP Validator::password() 口径一致（12-128 位，不含单引号或反斜杠）
valid_admin_pass() {
  local p="$1"
  (( ${#p} >= 12 && ${#p} <= 128 )) || return 1
  [[ "$p" != *"'"* && "$p" != *"\\"* ]]
}
if [[ -n "${LP_PASS:-}" ]]; then
  ADMIN_PASS="$LP_PASS"
  valid_admin_pass "$ADMIN_PASS" || die "管理员密码需 12-128 位，且不含单引号或反斜杠"
elif [[ -t 0 ]]; then
  while true; do
    read -r -s -p '请设置管理员密码（12-128 位，不含单引号/反斜杠，留空随机生成）: ' ADMIN_PASS
    echo
    [[ -z "$ADMIN_PASS" ]] && { ADMIN_PASS="$(rand_pass)"; break; }
    if valid_admin_pass "$ADMIN_PASS"; then break; fi
    log "密码需 12-128 位，且不含单引号或反斜杠，请重新输入"
  done
else
  ADMIN_PASS="$(rand_pass)"
fi

log "同步项目代码到 $APP_ROOT"
mkdir -p "$APP_ROOT"
if [[ "$REPO_DIR" != "$APP_ROOT" ]]; then
  cp -a "$REPO_DIR/." "$APP_ROOT/"
fi
chmod 750 "$HELPER"
chown root:root "$HELPER"
chmod 750 "$APP_ROOT/backup.sh" "$APP_ROOT/uninstall.sh"
chown root:root "$APP_ROOT/backup.sh" "$APP_ROOT/uninstall.sh"

if ! command -v sudo >/dev/null 2>&1; then
  log "系统未安装 sudo，正在安装..."
  if command -v apt-get >/dev/null 2>&1; then
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq sudo
  elif command -v yum >/dev/null 2>&1; then
    yum install -y -q sudo
  else
    die "缺少 sudo，无法执行特权辅助脚本，请先手动安装"
  fi
fi

log "创建面板运行用户 $PANEL_USER"
if ! id "$PANEL_USER" >/dev/null 2>&1; then
  useradd --system --shell /sbin/nologin --home-dir "$DOC_ROOT" "$PANEL_USER"
fi

# 2FA 默认关闭：交互时按需开启，或 ENABLE_2FA=y 指定；DISABLE_2FA=y 保持兼容
_2FA_INPUT=''
if [[ "${ENABLE_2FA:-n}" == "y" ]]; then
  _2FA_INPUT='y'
elif [[ "${DISABLE_2FA:-n}" == "y" ]]; then
  _2FA_INPUT='n'
elif [[ -t 0 ]]; then
  read -r -p '是否启用 2FA 双因素验证？[y/N]: ' _2FA_INPUT
fi
if [[ "${_2FA_INPUT,,}" == "y" || "${_2FA_INPUT,,}" == "yes" ]]; then
  # RFC 4648 Base32 仅含 A-Z 与 2-7（不能用十六进制，8/9 非法）
  TOTP_SECRET="$(php -r '$a="ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";$s="";for($i=0;$i<32;$i++)$s.=$a[random_int(0,31)];echo $s;')"
else
  TOTP_SECRET=''
fi

# acme.sh：LNMP 2.4 使用 /usr/local/acme.sh（按需安装），老版本可能在 /root/.acme.sh
ACME_SH_PATH='/usr/local/acme.sh/acme.sh'
if [[ ! -x "$ACME_SH_PATH" && ! -x /root/.acme.sh/acme.sh ]]; then
  log "安装 acme.sh（LNMP 官方源）..."
  TMP_ACME="$(mktemp -d)"
  if wget -q --https-only -O "${TMP_ACME}/latest.tar.gz" https://soft.lnmp.com/lib/acme.sh/latest.tar.gz; then
    tar zxf "${TMP_ACME}/latest.tar.gz" -C "$TMP_ACME"
    (cd "$TMP_ACME"/acme.sh-* && ./acme.sh --install -f --log \
      --home /usr/local/acme.sh --certhome /usr/local/nginx/conf/ssl) \
      || die "acme.sh 安装失败"
  else
    log "acme.sh 下载失败，证书签发需稍后手动安装"
  fi
  rm -rf "$TMP_ACME"
fi
[[ -x /root/.acme.sh/acme.sh ]] && ACME_SH_PATH='/root/.acme.sh/acme.sh'

# 检测当前实际在用的数据库服务，面板只显示这一种
# shellcheck source=detect-env.sh
source "$APP_ROOT/install/detect-env.sh"
detect_env
DB_SERVICE="${DB_SERVICE:-mysql}"

log "写入 $CONF_DIR/panel.conf"
mkdir -p "$CONF_DIR" "$DOC_ROOT/data/stage"
if [[ ! -f "$CONF_DIR/acme.env" ]]; then
  cat > "$CONF_DIR/acme.env" <<'EOF'
# ACME 账户与 EAB TOKEN 配置（root 600，仅签发证书时使用，不向面板前端回显密钥）
# ACCOUNT_EMAIL='admin@example.com'
# ACME_SERVER='letsencrypt'
# EAB_KID=''
# EAB_HMAC_KEY=''
EOF
  chmod 600 "$CONF_DIR/acme.env"
fi
if [[ ! -f "$CONF_DIR/dns.env" ]]; then
  cat > "$CONF_DIR/dns.env" <<'EOF'
# DNS API 凭据（root 600，仅 DNS-01 自动签发时需要）
# 推荐在面板「证书 → 设置 → DNS API 凭据配置」中填写，无需终端编辑；下方为字段对照：
# 阿里云 DNS（面板填服务商 ali）：
# Ali_Key='你的AccessKeyId'
# Ali_Secret='你的AccessKeySecret'
# 腾讯云 DNSPod（面板填服务商 dp）：
# DP_Id='你的DP_Id'
# DP_Key='你的DP_Key'
# Cloudflare（面板填服务商 cf）：
# CF_Token='你的API_Token'
# CF_Account_ID='你的Account_ID'
EOF
  chmod 600 "$CONF_DIR/dns.env"
fi
cat > "${CONF_DIR}/panel.conf" <<EOF
# LightPanel 配置（shell 与 PHP 共用，扁平 key=value，仅 root:lpuser 可读）
version='0.1.0'
port='${PORT}'
backend_port='${BACKEND_PORT}'
entry='${ENTRY}'
site_root='${SITE_ROOT}'
log_root='/home/wwwlogs'
backup_root='/home/wwwbackup'
vhost_dir='/usr/local/nginx/conf/vhost'
fpm_pool_dir='/usr/local/php/etc/php-fpm.d'
fpm_conf='/usr/local/php/etc/php-fpm.conf'
fpm_bin='/usr/local/php/sbin/php-fpm'
nginx_conf='/usr/local/nginx/conf/nginx.conf'
waf_dir='/usr/local/nginx/conf/waf'
doc_root='${DOC_ROOT}'
app_root='${APP_ROOT}'
state_file='${DOC_ROOT}/data/state.json'
data_dir='${DOC_ROOT}/data'
sudo_helper='${HELPER}'
db_cnf='${CONF_DIR}/db.cnf'
acme_sh='${ACME_SH_PATH}'
dns_env='${CONF_DIR}/dns.env'
acme_env='${CONF_DIR}/acme.env'
db_service='${DB_SERVICE}'
EOF
chmod 640 "${CONF_DIR}/panel.conf"
chown "root:${PANEL_USER}" "${CONF_DIR}/panel.conf"

cat > "${CONF_DIR}/db.cnf" <<EOF
[client]
user=root
password=${DB_ROOT_PASSWORD}
socket=${MYSQL_SOCK}
default-character-set=utf8mb4
EOF
chmod 600 "${CONF_DIR}/db.cnf"
chown root:root "${CONF_DIR}/db.cnf"
command -v mysql >/dev/null || die "缺少 mysql 客户端"
mysql --defaults-file="${CONF_DIR}/db.cnf" -e 'SELECT 1' >/dev/null 2>&1 \
  || die "数据库 root 凭据校验失败（socket=${MYSQL_SOCK}），请检查 DB_ROOT_PASSWORD 后重试"

cat > "${CONF_DIR}/sudoers.d-lightpanel" <<EOF
${PANEL_USER} ALL=(root) NOPASSWD: ${HELPER}
EOF
install -m 440 -o root -g root "${CONF_DIR}/sudoers.d-lightpanel" /etc/sudoers.d/lightpanel
if command -v visudo >/dev/null 2>&1; then visudo -cf /etc/sudoers.d/lightpanel >/dev/null; fi

log "部署面板站点文件到 $DOC_ROOT"
cp -a "${APP_ROOT}/panel/public/." "$DOC_ROOT/"
cp -a "${APP_ROOT}/panel/assets" "$DOC_ROOT/"
echo '{"sites":{},"deleted":{},"certs":{}}' > "${DOC_ROOT}/data/state.json"
# Nginx 以 www 运行，需要读取面板静态文件并 stat 入口 PHP；PHP-FPM 以 lpuser 运行
chown -R "${PANEL_USER}:www" "$DOC_ROOT"
chmod 750 "$DOC_ROOT"
chmod 640 "$DOC_ROOT/index.php"
chmod -R a+rX "$DOC_ROOT/assets"
chown -R "${PANEL_USER}:${PANEL_USER}" "$DOC_ROOT/data"
chmod 700 "$DOC_ROOT/data"
chmod 750 "${DOC_ROOT}/data/stage"
chmod 660 "${DOC_ROOT}/data/state.json"

log "生成管理员凭据"
PASS_HASH="$(php -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$ADMIN_PASS")"
cat > "${CONF_DIR}/admin.json" <<EOF
{"username":"${ADMIN_USER}","password_hash":"${PASS_HASH}","totp_secret":"${TOTP_SECRET}"}
EOF
chmod 660 "${CONF_DIR}/admin.json"
chown "root:${PANEL_USER}" "${CONF_DIR}/admin.json"

# LNMP 默认在 php.ini 全局禁用 proc_open；面板需经 proc_open 调用 sudo 白名单辅助脚本
# 从 php.ini 移除 proc_open，各业务站点 pool 仍通过 php_admin_value 单独禁用它
PHP_INI="${php_ini:-/usr/local/php/etc/php.ini}"
if [[ -f "$PHP_INI" ]] && grep -q '^disable_functions[[:space:]]*=.*proc_open' "$PHP_INI"; then
  cp -p "$PHP_INI" "${PHP_INI}.lightpanel.bak"
  sed -i '/^disable_functions[[:space:]]*=/ s/proc_open,//g' "$PHP_INI"
  log "已从 php.ini 的 disable_functions 中移除 proc_open（保留其他禁用项）"
fi

log "创建面板独立 PHP-FPM pool"
cat > "/usr/local/php/etc/php-fpm.d/lightpanel.conf" <<EOF
[lightpanel]
user = ${PANEL_USER}
group = ${PANEL_USER}
listen = /tmp/lightpanel.sock
listen.owner = ${PANEL_USER}
listen.group = www
listen.mode = 0660
pm = dynamic
pm.max_children = 5
pm.start_servers = 1
pm.min_spare_servers = 1
pm.max_spare_servers = 3
pm.max_requests = 500
slowlog = /home/wwwlogs/lightpanel-slow.log
request_slowlog_timeout = 2s
php_admin_value[open_basedir] = ${SITE_ROOT}:${DOC_ROOT}:${APP_ROOT}:/etc/lightpanel:/home/wwwlogs:/tmp:/proc/net/fib_trie
; 面板通过 proc_open 以数组形式调用 sudo -n lightpanel-ctl，禁止其他 shell 函数
php_admin_value[disable_functions] = passthru,shell_exec,system,popen
EOF
chmod 640 "/usr/local/php/etc/php-fpm.d/lightpanel.conf"
/usr/local/php/sbin/php-fpm -t
if command -v lnmp >/dev/null 2>&1; then lnmp php-fpm reload >/dev/null; else /etc/init.d/php-fpm reload; fi

log "写入面板 vhost 并重载 Nginx"
"$HELPER" panel-init "$PORT" "$ENTRY"

if [[ -n "$TOTP_SECRET" ]]; then
  TOTP_INFO="TOTP 密钥 : ${TOTP_SECRET}
otpauth  : otpauth://totp/LightPanel:${ADMIN_USER}?secret=${TOTP_SECRET}&issuer=LightPanel&digits=6&period=30
临时取码 : php ${APP_ROOT}/bin/lp-totp.php"
else
  TOTP_INFO="2FA      : 已关闭（仅用户名+密码登录；可用 php ${APP_ROOT}/bin/lp-totp.php --enable 重新开启）"
fi

cat <<EOF

==================== LightPanel 部署完成 ====================
访问地址 : http://<服务器IP>:${PORT}${ENTRY}/
管理员用户名: ${ADMIN_USER}
管理员密码  : ${ADMIN_PASS}
${TOTP_INFO}
专用端口 : ${PORT}（面板公网入口，80 端口留给站点）
内部后端 : ${BACKEND_PORT}（仅监听 127.0.0.1）
请立即保存以上信息并登录修改密码；面板配置位于 ${CONF_DIR}/panel.conf
===========================================================
EOF
