<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

// 文件管理器门禁：仅经面板入口头部 + 已登录会话访问，禁用 Tiny File Manager 自带账号
$bootstrap = is_file('/opt/lightpanel/panel/src/bootstrap.php')
    ? '/opt/lightpanel/panel/src/bootstrap.php'
    : (is_file('/usr/local/lightpanel/panel/src/bootstrap.php')
        ? '/usr/local/lightpanel/panel/src/bootstrap.php'
        : __DIR__ . '/../../src/bootstrap.php');
require $bootstrap;

use LightPanel\Auth;
use LightPanel\Config;
use LightPanel\State;

$config = new Config();
$auth   = new Auth($config, new State($config->get('state_file')));
$auth->start();

if (!hash_equals($config->get('entry'), (string) ($_SERVER['HTTP_X_LIGHTPANEL_ENTRY'] ?? ''))) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}
if (!$auth->isLoggedIn()) {
    http_response_code(401);
    echo 'Unauthorized';
    exit;
}

$vendor = $config->get('app_root', '/opt/lightpanel') . '/vendor/tinyfilemanager.php';
if (!is_file($vendor)) {
    http_response_code(404);
    echo 'File manager not installed';
    exit;
}

// 反代剥离了入口前缀与 Host 端口，还原真实公网 URL 供 Tiny File Manager 生成跳转与链接
$http_host = (string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '');
$prefix = rtrim((string) ($_SERVER['HTTP_X_FORWARDED_PREFIX'] ?? $config->get('entry', '/panel')), '/');
$_SERVER['HTTP_HOST'] = $http_host;
$_SERVER['PHP_SELF'] = $prefix . '/tools/filemanager.php';

// FM_EMBED：沿用面板会话与 CSRF，不再另起 session，也不启用其内置登录
define('FM_EMBED', true);
$use_auth        = false;
$root_path       = $config->get('site_root', '/home/www');
// vendor 会用 DOCUMENT_ROOT / 默认值覆盖变量，必须以常量固定根目录、排除项与查看器
define('FM_ROOT_PATH', $root_path);
define('FM_EXCLUDE_ITEMS', ['panel']);
define('FM_DOC_VIEWER', false);
$root_url        = '';
$global_readonly = false;
require $vendor;
