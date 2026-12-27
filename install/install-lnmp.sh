#!/usr/bin/env bash
# LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
# 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名）
# LightPanel：定制安装 LNMP 2.4 精简版 + ngx_lua_waf + 目录/Pool 准备
# 通常由 install/setup.sh 调用；仅在确认无 LNMP 环境时执行
# 用法：sudo bash install/install-lnmp.sh
# 无人值守：sudo LNMP_AUTO=y DB_SELECT=<菜单序号> PHP_SELECT=<菜单序号> \
#   DB_ROOT_PASSWORD='<强密码>' bash install/install-lnmp.sh
# 版本序号以目标机 ./install.sh 菜单或 https://lnmp.org/auto.html 为准
set -euo pipefail

LNMP_VERSION="${LNMP_VERSION:-2.4}"
LNMP_SLIM_SHA256="${LNMP_SLIM_SHA256:-87b15c525802d40b3b093585c78cd9dd80c5975de6e49ae52b2ee5285cddd971}"
LNMP_SHA256_URL="${LNMP_SHA256_URL:-https://soft.lnmp.com/lnmp/releases/2.4/20261219-032138-auto-3fef7e18/lnmp2.4-slim.sha256}"
BUILD_DIR="${BUILD_DIR:-/root/lightpanel-build}"
SITE_ROOT="${SITE_ROOT:-/home/www}"

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

log() { printf '[lightpanel] %s\n' "$*"; }
die() { printf '[lightpanel] ERROR: %s\n' "$*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "必须以 root 运行"
command -v wget >/dev/null || die "缺少 wget"
command -v sha256sum >/dev/null || die "缺少 sha256sum"
command -v git >/dev/null || die "缺少 git"

mkdir -p "$BUILD_DIR"
cd "$BUILD_DIR"

SLIM_FILE="lnmp${LNMP_VERSION}-slim.tar.gz"
if [[ ! -f "$SLIM_FILE" ]]; then
  log "下载 LNMP ${LNMP_VERSION} 精简源码包..."
  wget -O "$SLIM_FILE" "https://soft.lnmp.com/dl/lnmp${LNMP_VERSION}-slim"
fi
wget -q -O "${SLIM_FILE}.sha256" "$LNMP_SHA256_URL"
grep "  ${SLIM_FILE}\$" "${SLIM_FILE}.sha256" | sha256sum -c - \
  || die "源码包 SHA256 校验失败，停止安装"
# 若官方包内容更新，需同步更新 LNMP_SLIM_SHA256 或确认官方校验文件
ACTUAL_SHA="$(sha256sum "$SLIM_FILE" | awk '{print $1}')"
[[ "$ACTUAL_SHA" == "$LNMP_SLIM_SHA256" ]] \
  || die "本地固定 SHA256 不匹配（实际 $ACTUAL_SHA）；请核对官方发布说明后更新 LNMP_SLIM_SHA256"

tar zxf "$SLIM_FILE"
LNMP_DIR="$BUILD_DIR/lnmp${LNMP_VERSION}"
[[ -f "$LNMP_DIR/install.sh" ]] || die "解压后未找到 install.sh"

log "写入定制 lnmp.conf（Enable_Nginx_Lua=y，站点根目录=$SITE_ROOT）"
cp "$REPO_DIR/install/lnmp.conf" "$LNMP_DIR/lnmp.conf"
sed -i "s|^Default_Website_Dir=.*|Default_Website_Dir='${SITE_ROOT}'|" "$LNMP_DIR/lnmp.conf"

cd "$LNMP_DIR"
if [[ "${LNMP_AUTO:-n}" == "y" ]]; then
  [[ -n "${DB_SELECT:-}" && -n "${PHP_SELECT:-}" && -n "${DB_ROOT_PASSWORD:-}" ]] \
    || die "无人值守需提供 DB_SELECT、PHP_SELECT、DB_ROOT_PASSWORD"
  log "执行无人值守安装（DB_SELECT=$DB_SELECT, PHP_SELECT=$PHP_SELECT）"
  LNMP_Auto="y" \
  DBSelect="$DB_SELECT" \
  DB_Root_Password="$DB_ROOT_PASSWORD" \
  InstallInnodb="y" \
  PHPSelect="$PHP_SELECT" \
  SelectMalloc="1" \
    ./install.sh lnmp
else
  log "执行交互式安装：按菜单选择 MySQL 8.4 / MariaDB 10.11+ 与 PHP 8.3+"
  ./install.sh lnmp
fi

log "补齐 WAF 与独立 FPM pool 目录"
bash "$REPO_DIR/install/prepare-env.sh"

log "LNMP 环境准备完成；setup.sh 将继续部署面板"
