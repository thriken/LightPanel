<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

spl_autoload_register(static function (string $class): void {
    $prefix = __NAMESPACE__ . '\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

if (!defined(__NAMESPACE__ . '\\CONF_PATH')) {
    define(__NAMESPACE__ . '\\CONF_PATH', '/etc/lightpanel/panel.conf');
}
if (!defined(__NAMESPACE__ . '\\ADMIN_PATH')) {
    define(__NAMESPACE__ . '\\ADMIN_PATH', '/etc/lightpanel/admin.json');
}
