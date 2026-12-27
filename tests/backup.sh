#!/usr/bin/env bash
# LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
# 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名）
# 备份/卸载脚本离线测试：使用 mock mysql/mysqldump 与隔离目录，不触碰真实系统
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
pass=0; fail=0
check() {
  local name="$1" cond="$2"
  if eval "$cond"; then pass=$((pass+1)); else fail=$((fail+1)); echo "FAIL: $name"; fi
}
check 'syntax ok' "bash -n '$ROOT/backup.sh' && bash -n '$ROOT/uninstall.sh'"

# 隔离目录与模拟环境
mkdir -p "$TMP/bin" "$TMP/conf" "$TMP/www/example.com/ssl" "$TMP/www/panel/data/stage" \
  "$TMP/nginx/conf/vhost" "$TMP/nginx/conf/ssl/example.com" "$TMP/php/etc/php-fpm.d" \
  "$TMP/waf/wafconf" "$TMP/logs"
cat > "$TMP/bin/mysql" <<'EOF'
#!/usr/bin/env bash
printf 'app_db\nmysql\ninformation_schema\nperformance_schema\nsys\n'
EOF
cat > "$TMP/bin/mysqldump" <<'EOF'
#!/usr/bin/env bash
echo "-- mock mysqldump: $*"
EOF
chmod +x "$TMP/bin/mysql" "$TMP/bin/mysqldump"
cat > "$TMP/conf/db.cnf" <<'EOF'
[client]
user=root
password=mockpass
EOF
echo '{"username":"test"}' > "$TMP/conf/admin.json"
echo "# dns.env" > "$TMP/conf/dns.env"
echo "# acme.env" > "$TMP/conf/acme.env"
cat > "$TMP/conf/panel.conf" <<EOF
site_root='${TMP}/www'
log_root='${TMP}/logs'
backup_root='${TMP}/backups'
vhost_dir='${TMP}/nginx/conf/vhost'
fpm_pool_dir='${TMP}/php/etc/php-fpm.d'
nginx_conf='${TMP}/nginx/conf/nginx.conf'
fpm_conf='${TMP}/php/etc/php-fpm.conf'
waf_dir='${TMP}/waf'
doc_root='${TMP}/www/panel'
db_cnf='${TMP}/conf/db.cnf'
EOF
export LIGHTPANEL_CONF="$TMP/conf/panel.conf"
export PATH="$TMP/bin:$PATH"

echo 'hello webroot' > "$TMP/www/example.com/index.html"
echo 'CERT-DATA' > "$TMP/www/example.com/ssl/fullchain.pem"
echo 'NGINX-CERT' > "$TMP/nginx/conf/ssl/example.com/fullchain.pem"
cat > "$TMP/nginx/conf/vhost/example.com.conf" <<EOF
server {
    ssl_certificate ${TMP}/www/example.com/ssl/fullchain.pem;
    ssl_certificate_key ${TMP}/www/example.com/ssl/key.pem;
}
EOF
echo '[example_com]' > "$TMP/php/etc/php-fpm.d/example_com.conf"
echo 'listen 80;' > "$TMP/nginx/conf/nginx.conf"
cat > "$TMP/www/panel/data/state.json" <<'EOF'
{"sites":{"example.com":{"domain":"example.com","db":"app_db","enabled":true}},"deleted":[],"certs":[],"waf":true}
EOF

check 'help' "bash '$ROOT/backup.sh' --help >/dev/null"
check 'list' "bash '$ROOT/backup.sh' --list >/dev/null"

OUT="$TMP/out-db"
bash "$ROOT/backup.sh" --db-only --out "$OUT" >/dev/null
check 'db-only dump created' "[[ -s ${OUT}/databases/app_db.sql.gz ]]"
check 'db-only excludes system db' "[[ ! -e ${OUT}/databases/mysql.sql.gz ]]"
check 'db-only has manifest' "[[ -f ${OUT}/manifest.txt && -f ${OUT}/sha256sums.txt ]]"

OUT2="$TMP/out-full"
bash "$ROOT/backup.sh" --all --out "$OUT2" >/dev/null
check 'config backup' "[[ -f ${OUT2}/config/config.tar.gz ]]"
check 'config includes credentials' "tar tzf '${OUT2}/config/config.tar.gz' | grep -q 'conf/admin.json' && tar tzf '${OUT2}/config/config.tar.gz' | grep -q 'conf/db.cnf'"
check 'site webroot tar' "[[ -s ${OUT2}/sites/example.com/webroot.tar.gz ]]"
check 'site certs copied' "[[ -f ${OUT2}/sites/example.com/certs/fullchain.pem ]]"
check 'site vhost copied' "[[ -f ${OUT2}/sites/example.com/vhost.conf ]]"
check 'site pool copied' "[[ -f ${OUT2}/sites/example.com/pool.conf ]]"
check 'site db linked' "[[ -s ${OUT2}/sites/example.com/db.sql.gz ]]"

OUT3="$TMP/out-site"
bash "$ROOT/backup.sh" --site example.com --no-db --out "$OUT3" >/dev/null
check 'site-only no db' "[[ -s ${OUT3}/sites/example.com/webroot.tar.gz && ! -e ${OUT3}/databases/app_db.sql.gz ]]"

UNINSTALL_CONFIRM=n bash "$ROOT/uninstall.sh" >/dev/null
check 'uninstall cancelled safely' "[[ -f ${LIGHTPANEL_CONF} && -f ${TMP}/www/example.com/index.html ]]"

echo "Backup tests: ${pass} passed, ${fail} failed"
exit $((fail == 0 ? 0 : 1))
