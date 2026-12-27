#!/usr/bin/env bash
# LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
# 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名）
# LightPanel 统一入口：先做环境检测，再决定复用现有 LNMP 或安装新环境，最后部署面板
# 用法：sudo bash install/setup.sh [--check-only]
# 复用已有 LNMP 时：sudo DB_ROOT_PASSWORD='<现有数据库 root 密码>' bash install/setup.sh
# 全新安装时：可附加 LNMP_AUTO=y DB_SELECT=<n> PHP_SELECT=<n> 等 install-lnmp.sh 参数
set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# shellcheck source=detect-env.sh
source "$REPO_DIR/install/detect-env.sh"

log() { printf '[lightpanel] %s\n' "$*"; }
die() { printf '[lightpanel] ERROR: %s\n' "$*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "必须以 root 运行"

detect_env
echo '================ 环境检测 ================'
report_env
echo '=========================================='

if [[ "${1:-}" == "--check-only" ]]; then
  if [[ $READY -eq 1 ]]; then exit 0; elif [[ $LNMP_FOUND -eq 1 ]]; then exit 10; else exit 20; fi
fi

if [[ $LNMP_FOUND -eq 1 ]]; then
  if [[ $READY -eq 1 ]]; then
    log "检测到已安装且合规的 LNMP（PHP ${PHP_VERSION}），跳过环境安装，直接部署 LightPanel"
    bash "$REPO_DIR/install/prepare-env.sh"
  else
    echo '已安装 LNMP 但不满足面板要求，为保护现有环境不会重装 LNMP，请按提示修复：' >&2
    if [[ $PHP_OK -eq 0 ]]; then
      echo "  - 升级 PHP 至 8.2+：进入 LNMP 安装包目录执行 ./upgrade.sh php" >&2
    fi
    if [[ $EXT_OK -eq 0 ]]; then
      echo "  - 安装缺失扩展：./addons.sh install mysqli / pdo_mysql / curl / gd / openssl" >&2
    fi
    if [[ $LUA_OK -eq 0 ]]; then
      echo '  - 开启 Nginx Lua：lnmp.conf 设置 Enable_Nginx_Lua=y 后 ./upgrade.sh nginx' >&2
    fi
    die "环境修复后重新运行 sudo bash install/setup.sh"
  fi
else
  log "未检测到 LNMP，开始定制安装 LNMP 2.4"
  bash "$REPO_DIR/install/install-lnmp.sh"
fi

if [[ -f /etc/lightpanel/panel.conf && "${REINSTALL_PANEL:-n}" != "y" ]]; then
  log "检测到 LightPanel 已部署（/etc/lightpanel/panel.conf），跳过引导；如需重装请设 REINSTALL_PANEL=y"
  exit 0
fi

# 数据库 root 密码：输入后立即校验，错误则提示重输
find_mysql_sock() {
  local s
  for s in /tmp/mysql.sock /usr/local/mysql/var/mysql.sock /usr/local/mariadb/var/mysql.sock /var/run/mysqld/mysqld.sock; do
    [[ -S "$s" ]] && { printf '%s' "$s"; return 0; }
  done
  return 1
}
verify_db_root() {
  local sock pw="$1"
  command -v mysql >/dev/null 2>&1 || return 2
  sock="$(find_mysql_sock)" || return 2
  MYSQL_PWD="$pw" mysql --socket="$sock" -u root -e 'SELECT 1' >/dev/null 2>&1
}
if [[ -n "${DB_ROOT_PASSWORD:-}" ]]; then
  if verify_db_root "$DB_ROOT_PASSWORD"; then
    log "数据库 root 密码校验通过"
  else
    die "DB_ROOT_PASSWORD 校验失败，请检查数据库 root 密码与 socket"
  fi
elif [[ -t 0 ]]; then
  while true; do
    read -r -s -p '请输入数据库 root 密码: ' DB_ROOT_PASSWORD
    echo
    [[ -n "$DB_ROOT_PASSWORD" ]] || { log "密码不能为空，请重新输入"; continue; }
    if verify_db_root "$DB_ROOT_PASSWORD"; then
      log "数据库 root 密码校验通过"
      break
    fi
    log "数据库 root 密码错误，请重新输入"
  done
else
  die "请通过 DB_ROOT_PASSWORD 传入数据库 root 密码（现有 LNMP 需填其 root 密码）"
fi
export DB_ROOT_PASSWORD

log "开始部署 LightPanel 面板"
bash "$REPO_DIR/install/bootstrap.sh"
