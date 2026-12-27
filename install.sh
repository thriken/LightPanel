#!/usr/bin/env bash
# LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
# 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名）
# LightPanel 一键入口：先检测本机 LNMP，合规则免装环境直接部署面板
# 用法：
#   sudo bash install.sh --check-only     # 只检测环境，不改动系统
#   sudo DB_ROOT_PASSWORD='<数据库root密码>' bash install.sh
#   sudo bash install.sh                  # 交互输入数据库 root 密码
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if [[ "${1:-}" == "-h" || "${1:-}" == "--help" ]]; then
  cat <<'EOF'
LightPanel 入口脚本（Debian 12 / CentOS / Ubuntu + LNMP）

  sudo bash install.sh --check-only       仅检测现有 LNMP 是否满足要求
  sudo bash install.sh                    检测并部署（交互校验数据库密码、设置端口/入口/管理员用户名与密码）
  sudo DB_ROOT_PASSWORD='xxx' LP_PORT='28888' LP_ENTRY='mypanel' LP_USER='myuser' LP_PASS='xxx' bash install.sh   非交互指定全部参数

1Panel 风格：程序安装到 /opt/lightpanel；面板专用公网端口（10000-65535，交互设置或留空随机，80 端口留给站点）+ 自定义入口路径（默认 panel，可用 LP_ENTRY 指定）+ 管理员用户名与密码（交互设置或留空随机，禁用 root/admin/manager，可用 LP_USER/LP_PASS 指定）；2FA 默认关闭，启用可传 ENABLE_2FA=y 或交互时选择。
检测条件：LNMP 已安装、PHP >= 8.2、扩展 mysqli/pdo_mysql/curl/gd/openssl、Nginx Lua 模块。
合规时跳过 LNMP 安装，直接补齐 WAF/pool 目录并安装面板；未安装时才安装 LNMP 2.4。
EOF
  exit 0
fi

exec bash "$ROOT_DIR/install/setup.sh" "$@"
