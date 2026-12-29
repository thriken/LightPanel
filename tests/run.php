<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/lightpanel-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
define('LightPanel\ADMIN_PATH', $tmp . '/admin.json');
require __DIR__ . '/../panel/src/bootstrap.php';

use LightPanel\Auth;
use LightPanel\Config;
use LightPanel\Database;
use LightPanel\Runner;
use LightPanel\State;
use LightPanel\Templates;
use LightPanel\Validator;

$pass = 0;
$fail = 0;
function check(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
    } else {
        $fail++;
        echo "FAIL: {$name}\n";
    }
}

// 1. Config（扁平 key=value）
$cfgFile = $tmp . '/panel.conf';
file_put_contents($cfgFile, "port='28451'\nentry='/admin_0123456789ab'\nsite_root='/home/www'\n");
$cfg = new Config($cfgFile);
check('Config.get', $cfg->get('port') === '28451' && $cfg->get('entry') === '/admin_0123456789ab');
check('Config.default', $cfg->get('missing', 'fallback') === 'fallback');

// 2. State 并发原子读写
$state = new State($tmp . '/state.json');
$state->modify(static fn (array $s): array => array_merge($s, ['sites' => ['a.com' => ['enabled' => true]]]));
check('State.modify', ($state->read()['sites']['a.com']['enabled'] ?? false) === true);

// 3. Validator
check('Validator.domain ok', Validator::domain('Example.COM') === 'example.com');
check('Validator.domain injection', (function () {
    try { Validator::domain('a.com; rm -rf /'); return false; } catch (\InvalidArgumentException) { return true; }
})());
check('Validator.dbName', Validator::dbName('example_com') === 'example_com');
check('Validator.password weak', (function () {
    try { Validator::password('short'); return false; } catch (\InvalidArgumentException) { return true; }
})());
check('Validator.quoteString', Validator::quoteString('a\'b') === "'a''b'");
check('Validator.quoteIdent', Validator::quoteIdent('a`b') === '`a``b`');
check('Validator.stageName', Validator::stageName('sql_ab12.sql') === 'sql_ab12.sql');
check('Validator.stageName traversal', (function () {
    try { Validator::stageName('../etc/passwd'); return false; } catch (\InvalidArgumentException) { return true; }
})());
check('Validator.username ok', Validator::username('MyPanel_01') === 'MyPanel_01');
check('Validator.username forbidden', (function () {
    foreach (['root', 'admin', 'manager', 'ADMIN', 'Manager'] as $name) {
        try { Validator::username($name); return false; } catch (\InvalidArgumentException) {}
    }
    return true;
})());
check('Validator.username length', (function () {
    foreach (['abcd', 'abcdefghijklmnop'] as $name) {
        try { Validator::username($name); return false; } catch (\InvalidArgumentException) {}
    }
    return true;
})());
check('Validator.username chars', (function () {
    try { Validator::username('bad user'); return false; } catch (\InvalidArgumentException) { return true; }
})());
check('Validator.siteHost whitelist', Validator::siteHost('LOCALHOST') === 'localhost'
    && Validator::siteHost('127.0.0.1') === '127.0.0.1'
    && Validator::siteHost((string) gethostname()) === strtolower((string) gethostname()));
check('Validator.siteHost local ipv4', (function () {
    foreach (Validator::localHosts() as $h) {
        if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $h !== '127.0.0.1' && Validator::siteHost($h) === $h) {
            return true;
        }
    }
    return false;
})());
check('Validator.siteHost rejects external ip', (function () {
    try { Validator::siteHost('8.8.8.8'); return false; } catch (\InvalidArgumentException) { return true; }
})());
check('Validator.domain still strict for cert', (function () {
    try { Validator::domain('127.0.0.1'); return false; } catch (\InvalidArgumentException) { return true; }
})());
check('Validator.certDomain wildcard', Validator::certDomain('*.Example.COM') === '*.example.com'
    && Validator::certDomain('example.com') === 'example.com');
check('Validator.certDomain rejects bad wildcard', (function () {
    foreach (['*.', '*.*.com', 'foo*.example.com', '*本机'] as $v) {
        try { Validator::certDomain($v); return false; } catch (\InvalidArgumentException) {}
    }
    return true;
})());

// 4. TOTP RFC 6238 测试向量（SHA1，30s 周期，取末 6 位）
$secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
check('TOTP t=59', Auth::verifyTotp($secret, '287082', 0, 59));
check('TOTP t=1111111109', Auth::verifyTotp($secret, '081804', 0, 1111111109));
check('TOTP t=1111111111', Auth::verifyTotp($secret, '050471', 0, 1111111111));
check('TOTP wrong code', !Auth::verifyTotp($secret, '000000', 0, 59));
check('TOTP bad secret', !Auth::verifyTotp('NOT_BASE32!', '123456', 1, 59));

// 5. 模板渲染
$vhost = Templates::vhost('demo.example.com', $cfg, true);
check('vhost 503 marker', str_contains($vhost, '# lightpanel:503'));
check('vhost ssl', str_contains($vhost, 'listen 443 ssl;') && str_contains($vhost, 'http2 on;') && str_contains($vhost, '/home/www/demo.example.com/ssl/fullchain.pem'));
check('vhost webroot', str_contains($vhost, 'root /home/www/demo.example.com/webroot;'));
check('vhost site logs', str_contains($vhost, '/home/www/demo.example.com/log/access.log') && str_contains($vhost, '/home/www/demo.example.com/log/error.log'));
check('vhost fastcgi socket', str_contains($vhost, 'unix:/tmp/php-fcgi-demo_example_com.sock'));
check('vhost hidden deny', str_contains($vhost, 'location ~ /\.(?!well-known)'));
$pool = Templates::pool('demo.example.com', $cfg);
check('pool section', str_contains($pool, '[demo_example_com]'));
check('pool slowlog 2s', str_contains($pool, 'slowlog = /home/www/demo.example.com/log/slow.log') && str_contains($pool, 'request_slowlog_timeout = 2s'));
check('pool open_basedir', str_contains($pool, 'open_basedir] = /home/www/demo.example.com/webroot:/tmp/'));
check('socket path', Templates::socketPath('demo.example.com') === '/tmp/php-fcgi-demo_example_com.sock');
check('vhost local host', str_contains(Templates::vhost('127.0.0.1', $cfg), 'server_name 127.0.0.1;'));
check('socket local host', Templates::socketPath('127.0.0.1') === '/tmp/php-fcgi-127_0_0_1.sock');

// 6. 输入净化
check('vhost rejects injection', (function () use ($cfg) {
    try { Templates::vhost("bad.com\nlisten 9999;", $cfg); return false; } catch (\InvalidArgumentException) { return true; }
})());

// 7. 用户名登录与改用户名
$adminFile = [
    'username'      => 'MyUser_01',
    'password_hash' => password_hash('correct-horse-battery', PASSWORD_DEFAULT),
    'totp_secret'   => '',
];
file_put_contents(\LightPanel\ADMIN_PATH, json_encode($adminFile));
$auth = new Auth($cfg, $state);
$auth->start();
check('Auth.username', $auth->username() === 'MyUser_01');
check('Auth.login wrong username', !$auth->login('admin', 'correct-horse-battery', ''));
check('Auth.login wrong password', !$auth->login('MyUser_01', 'wrong-password-here', ''));
check('Auth.login ok', $auth->login('MyUser_01', 'correct-horse-battery', ''));
check('Auth.changeUsername forbidden', (function () use ($auth) {
    try { $auth->changeUsername('correct-horse-battery', 'Manager'); return false; } catch (\InvalidArgumentException) { return true; }
})());
check('Auth.changeUsername ok', (function () use ($auth) {
    $auth->changeUsername('correct-horse-battery', 'NewUser_02');
    $saved = json_decode((string) file_get_contents(\LightPanel\ADMIN_PATH), true);
    return ($saved['username'] ?? '') === 'NewUser_02';
})());
$auth2 = new Auth($cfg, $state);
check('Auth.login new username', $auth2->login('NewUser_02', 'correct-horse-battery', '')
    && !$auth2->login('MyUser_01', 'correct-horse-battery', ''));
check('Auth.totp disabled', !$auth2->totpEnabled() && $auth2->totpUri() === '');
$adminFile['username'] = 'NewUser_02';
$adminFile['totp_secret'] = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
file_put_contents(\LightPanel\ADMIN_PATH, json_encode($adminFile));
$auth3 = new Auth($cfg, $state);
check('Auth.totp uri', $auth3->totpEnabled()
    && $auth3->totpUri() === 'otpauth://totp/LightPanel:NewUser_02?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&issuer=LightPanel&digits=6&period=30');
check('Auth.totp toggle wrong password', (function () use ($auth3) {
    try { $auth3->disableTotp('wrong-password-here'); return false; } catch (\InvalidArgumentException) { return true; }
})());
check('Auth.totp disable', (function () use ($auth3) {
    $auth3->disableTotp('correct-horse-battery');
    return !$auth3->totpEnabled() && $auth3->totpUri() === '';
})());
check('Auth.totp enable', (function () use ($auth3) {
    $uri = $auth3->enableTotp('correct-horse-battery');
    return $auth3->totpEnabled() && str_starts_with($uri, 'otpauth://totp/LightPanel:NewUser_02?secret=')
        && str_contains($uri, '&issuer=LightPanel&digits=6&period=30');
})());

// 7.1 数据库账号密码保险库读取
$vaultFile = $tmp . '/db-credentials.json';
file_put_contents($vaultFile, json_encode(['credentials' => [
    'demo_com' => ['db' => 'demo_com', 'user' => 'demo_com', 'password' => 'secret123'],
]]));
$dbSvc = new Database(new Runner($cfg), new State($vaultFile));
check('db credentials', $dbSvc->credentials() === [['db' => 'demo_com', 'user' => 'demo_com', 'password' => 'secret123']]);

// 7.2 WAF IP/CIDR 校验与审计截断
check('WafService.validIpCidr', \LightPanel\WafService::validIpCidr('192.168.8.250')
    && \LightPanel\WafService::validIpCidr('10.0.0.0/8')
    && !\LightPanel\WafService::validIpCidr('999.1.1.1')
    && !\LightPanel\WafService::validIpCidr('192.168.1.0/33')
    && !\LightPanel\WafService::validIpCidr('localhost'));
$audit = new \LightPanel\Audit($tmp . '/audit.log');
for ($i = 0; $i < 5; $i++) { $audit->log('admin', 'test', 'x', true); }
check('Audit.tail clamps limit', count($audit->tail(-10)) === 5 && count($audit->tail(2)) === 2);

// 8. 文件管理与新站点默认页
$root = dirname(__DIR__);
$fm = $root . '/vendor/tinyfilemanager.php';
check('tinyfilemanager pinned', is_file($fm) && hash_file('sha256', $fm) === 'ebe21835602c1f892cfdf1ab37aa64edd37a1c79203dce90b1d7ccf64c0f7017');
$wrapper = (string) @file_get_contents($root . '/panel/public/tools/filemanager.php');
check('filemanager gate', str_contains($wrapper, 'FM_EMBED') && str_contains($wrapper, 'HTTP_X_LIGHTPANEL_ENTRY') && str_contains($wrapper, 'isLoggedIn') && str_contains($wrapper, 'FM_ROOT_PATH'));
$tpl = (string) @file_get_contents($root . '/panel/templates/site-index.php');
check('site index template', str_contains($tpl, '站点已就绪') && str_contains($tpl, 'PHP_VERSION') && str_contains($tpl, 'thriken') && str_contains($tpl, 'LNMP 2.4'));
check('runIdentity valid', Validator::runIdentity('www') === 'www' && Validator::runIdentity('1000') === '1000' && Validator::runIdentity('adminer') === 'adminer');
check('runIdentity rejects root', (function () { try { Validator::runIdentity('root'); return false; } catch (\InvalidArgumentException) { return true; } })());
check('runIdentity rejects 0', (function () { try { Validator::runIdentity('0'); return false; } catch (\InvalidArgumentException) { return true; } })());
$poolCustom = Templates::pool('example.com', $cfg, '1000', '1000');
check('pool custom run identity', str_contains($poolCustom, 'user = 1000') && str_contains($poolCustom, 'group = 1000') && str_contains($poolCustom, 'open_basedir'));
$ctlSrc = (string) @file_get_contents($root . '/bin/lightpanel-ctl');
check('ctl site-perms', str_contains($ctlSrc, 'act_site_perms()') && str_contains($ctlSrc, 'site-perms)'));
check('qrcode vendor pinned', hash_file('sha256', $root . '/panel/assets/vendor/qrcode.js') === '79ec86f82856005b1c887905cfccfcfbec3821ca61c7fd5a952faa5f778f791c');
$certSrc = (string) @file_get_contents($root . '/panel/src/CertService.php');
preg_match('/preg_split\(\'([^\']+)\'/', $certSrc, $m);
check('CertService dnsProviders split', isset($m[1]) && @preg_split($m[1], trim("ali\ncf\n")) === ['ali', 'cf']);

// 清理
array_map('unlink', glob($tmp . '/*') ?: []);
rmdir($tmp);

echo "Tests: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
