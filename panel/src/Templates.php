<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class Templates
{
    public static function vhost(string $domain, Config $config, bool $ssl = false): string
    {
        $domain = Validator::siteHost($domain);
        $site = $config->get('site_root', '/home/www') . '/' . $domain;
        $root = $site . '/webroot';
        $logs = $site . '/log';
        $sock = self::socketPath($domain);
        $listen = $ssl
            ? "    listen 80;\n    listen 443 ssl;\n    http2 on;\n"
            : "    listen 80;\n";
        $sslLines = $ssl
            ? "    ssl_certificate {$site}/ssl/fullchain.pem;\n"
            . "    ssl_certificate_key {$site}/ssl/key.pem;\n"
            . "    ssl_protocols TLSv1.2 TLSv1.3;\n"
            . "    if (\$scheme = http) { return 301 https://\$host\$request_uri; }\n"
            : '';
        return <<<NGINX
# managed by LightPanel
server {
    # lightpanel:503
{$listen}    server_name {$domain};
{$sslLines}    root {$root};
    index index.php index.html;
    charset utf-8;
    client_max_body_size 32m;

    location / { try_files \$uri \$uri/ =404; }
    location ~ ^/(uploads|static)/.*\.php\$ { deny all; }
    location ~ /\.(?!well-known) { deny all; }
    location ~ \.php\$ {
        try_files \$uri =404;
        fastcgi_pass unix:{$sock};
        fastcgi_index index.php;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        fastcgi_read_timeout 60s;
    }

    access_log {$logs}/access.log;
    error_log {$logs}/error.log;
}

NGINX;
    }

    public static function pool(string $domain, Config $config, string $runUser = 'www', string $runGroup = 'www'): string
    {
        $domain = Validator::siteHost($domain);
        $runUser = Validator::runIdentity($runUser);
        $runGroup = Validator::runIdentity($runGroup);
        $site = $config->get('site_root', '/home/www') . '/' . $domain;
        $root = $site . '/webroot';
        $logs = $site . '/log';
        $sock = self::socketPath($domain);
        $name = str_replace('.', '_', $domain);
        return <<<FPM
; managed by LightPanel
[{$name}]
user = {$runUser}
group = {$runGroup}
listen = {$sock}
listen.owner = www
listen.group = www
listen.mode = 0660
pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 5
pm.max_requests = 500
slowlog = {$logs}/slow.log
request_slowlog_timeout = 2s
php_admin_value[open_basedir] = {$root}:/tmp/
php_admin_value[disable_functions] = exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec

FPM;
    }

    public static function socketPath(string $domain): string
    {
        return '/tmp/php-fcgi-' . str_replace('.', '_', Validator::siteHost($domain)) . '.sock';
    }
}
