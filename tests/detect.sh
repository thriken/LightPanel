#!/usr/bin/env bash
# LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
# 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名）
# 环境检测分支测试：用 mock 的 nginx/php/lnmp 验证「复用 / 不合规 / 未安装」三种结果
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
T="$(mktemp -d)"
trap 'rm -rf "$T"' EXIT

mkdir -p "$T/bin" "$T/lnmp/nginx/conf/vhost" "$T/lnmp/php/bin"
cat > "$T/bin/php" <<'EOF'
#!/usr/bin/env bash
case "$*" in
  *PHP_VERSION_ID*) echo "${MOCK_PHP_ID:-80300}" ;;
  *PHP_MAJOR_VERSION*) echo "${MOCK_PHP_VER:-8.3.37}" ;;
  *-m*) printf '%s\n' ${MOCK_EXTS:-mysqli pdo_mysql curl gd openssl} ;;
esac
EOF
cat > "$T/bin/nginx" <<'EOF'
#!/usr/bin/env bash
if [[ "$*" == *"-V"* && "${MOCK_LUA:-1}" == "1" ]]; then
  echo "configure arguments: --add-module=/lua-nginx-module-0.10.26"
fi
EOF
cat > "$T/bin/lnmp" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
chmod +x "$T/bin/"*
touch "$T/lnmp/nginx/conf/nginx.conf" "$T/lnmp/php/bin/php"

BASE="LNMP_ROOT=$T/lnmp NGINX_BIN=$T/bin/nginx NGINX_CONF=$T/lnmp/nginx/conf/nginx.conf \
VHOST_DIR=$T/lnmp/nginx/conf/vhost PHP_BIN=$T/bin/php LNMP_CMD=$T/bin/lnmp"

pass=0; fail=0
check() {
  local name="$1" want_code="$2" want_json="$3" got_code got_json
  set +e
  got_json="$(env $BASE bash "$ROOT/install/detect-env.sh" --json)"
  got_code=$?
  set -e
  if [[ "$got_code" == "$want_code" ]] && [[ "$got_json" == *"$want_json"* ]]; then
    pass=$((pass + 1))
  else
    fail=$((fail + 1))
    echo "FAIL: $name (code=$got_code want=$want_code, json=$got_json)"
  fi
}

check "LNMP 合规可复用" 0 '"ready":1'
MOCK_PHP_ID=70433 MOCK_PHP_VER=7.4.33 check "PHP 低于 8.2" 10 '"php_ok":0'
MOCK_PHP_ID=80300 MOCK_PHP_VER=8.3.37 MOCK_EXTS="mysqli pdo_mysql curl openssl" check "缺少 gd 扩展" 10 '"ext_ok":0'
MOCK_EXTS="mysqli pdo_mysql curl gd openssl" MOCK_LUA=0 check "Nginx 无 Lua" 10 '"lua_ok":0'
set +e
got="$(env LNMP_ROOT="$T/none" NGINX_BIN="$T/bin/nginx" NGINX_CONF="$T/none/nginx.conf" \
  PHP_BIN="$T/none/php" LNMP_CMD="$T/bin/lnmp" bash "$ROOT/install/detect-env.sh" --json)"
code=$?
set -e
if [[ "$code" == "20" && "$got" == *'"lnmp_found":0'* ]]; then
  pass=$((pass + 1))
else
  fail=$((fail + 1))
  echo "FAIL: 未安装 LNMP (code=$code, json=$got)"
fi

echo "Detect tests: $pass passed, $fail failed"
exit $((fail == 0 ? 0 : 1))
