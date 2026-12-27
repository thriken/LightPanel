<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

// 本地冒烟测试：用临时配置验证入口校验与登录页渲染（不依赖真实 LNMP 环境）
$tmp = sys_get_temp_dir() . '/lightpanel-smoke-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
$entry = '/admin_0123456789ab';
file_put_contents($tmp . '/panel.conf', "version='0.1.0'\nentry='{$entry}'\nstate_file='{$tmp}/data/state.json'\ndata_dir='{$tmp}/data'\nsudo_helper='/bin/true'\n");
file_put_contents($tmp . '/admin.json', json_encode([
    'password_hash' => password_hash('SmokeTestPassword1!', PASSWORD_DEFAULT),
    'totp_secret'   => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
]));

define('LightPanel\CONF_PATH', $tmp . '/panel.conf');
define('LightPanel\ADMIN_PATH', $tmp . '/admin.json');

$gateMode = ($argv[1] ?? '') === 'gate';
$_SERVER['HTTP_X_LIGHTPANEL_ENTRY'] = $gateMode ? '/admin_wrong00000' : $entry;
$_SERVER['REQUEST_URI'] = '/';

if ($gateMode) {
    require __DIR__ . '/../panel/public/index.php'; // 入口不匹配时直接输出 Forbidden 并退出
    exit;
}

ob_start();
require __DIR__ . '/../panel/public/index.php';
$out = (string) ob_get_clean();

$ok1 = str_contains($out, 'id="login-form"') && str_contains($out, 'assets/style.css');
$cmd = [PHP_BINARY, __FILE__, 'gate'];
$proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$gateOut = is_resource($proc) ? (string) stream_get_contents($pipes[1]) : '0';
if (is_resource($proc)) {
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
}
$ok2 = trim($gateOut) === 'Forbidden';

foreach (glob($tmp . '/data/*') ?: [] as $f) { unlink($f); }
rmdir($tmp . '/data');
unlink($tmp . '/panel.conf');
unlink($tmp . '/admin.json');
rmdir($tmp);

echo "Smoke: " . ($ok1 ? 'OK' : 'FAIL') . " login-page, " . ($ok2 ? 'OK' : 'FAIL') . " entry-gate\n";
exit(($ok1 && $ok2) ? 0 : 1);
