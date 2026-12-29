<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

$bootstrap = is_file('/opt/lightpanel/panel/src/bootstrap.php')
    ? '/opt/lightpanel/panel/src/bootstrap.php'
    : (is_file('/usr/local/lightpanel/panel/src/bootstrap.php')
        ? '/usr/local/lightpanel/panel/src/bootstrap.php'
        : __DIR__ . '/../src/bootstrap.php');
require $bootstrap;

use LightPanel\Audit;
use LightPanel\Auth;
use LightPanel\CertService;
use LightPanel\Config;
use LightPanel\Database;
use LightPanel\Http;
use LightPanel\Nginx;
use LightPanel\PhpFpm;
use LightPanel\Runner;
use LightPanel\ServiceCtl;
use LightPanel\SiteService;
use LightPanel\State;
use LightPanel\WafService;

$config   = new Config();
$state    = new State($config->get('state_file'));
$auth     = new Auth($config, $state);
$audit    = new Audit($config->get('data_dir', '/home/www/panel/data') . '/audit.log');
$runner   = new Runner($config);
$nginx    = new Nginx($config, $runner);
$fpm      = new PhpFpm($config, $runner);
$db       = new Database($runner);
$sites    = new SiteService($config, $state, $runner, $nginx, $fpm, $db);
$certs    = new CertService($config, $state, $runner, $nginx);
$waf      = new WafService($config, $state, $runner);
$services = new ServiceCtl($config, $runner);

// 从 AUTHORS 署名链读取作者列表：界面只显示紧凑署名，悬停 title 展示完整署名链
$authorCredit = static function (Config $config): array {
    foreach ([$config->get('app_root', '/opt/lightpanel') . '/AUTHORS', dirname(__DIR__, 2) . '/AUTHORS'] as $file) {
        if (!is_file($file)) {
            continue;
        }
        $names = [];
        $full = [];
        foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $line) {
            if (preg_match('/^-\s+(.+?)\s+—/', $line, $m)) {
                $entry = trim($m[1]);
                $full[] = $entry;
                $names[] = trim((string) preg_replace('/<[^>]*>|\([^)]*\)/', '', $entry));
            }
        }
        if ($names !== []) {
            return ['short' => '© ' . implode(' · ', $names), 'full' => implode('；', $full)];
        }
    }
    return ['short' => '© thriken', 'full' => 'thriken <thriken@vip.qq.com> (https://github.com/thriken)'];
};
$credit = $authorCredit($config);

// 对外的简短错误提示，完整 stderr 放 detail 字段由前端按需展开
$friendlyError = static function (string $msg): string {
    if (str_contains($msg, 'cannot load certificate')) {
        return 'SSL 证书文件不存在，请先在「证书」页签发或导入证书';
    }
    if (str_contains($msg, 'Address already in use')) {
        return '端口已被占用，请更换端口后重试';
    }
    if (str_contains($msg, 'nginx:') || str_contains($msg, 'nginx -t')) {
        return 'Nginx 配置校验未通过，可点击「详细错误」查看原因';
    }
    if (str_contains($msg, 'php-fpm:') || str_contains($msg, 'php-fpm -t')) {
        return 'PHP-FPM 配置校验未通过，可点击「详细错误」查看原因';
    }
    if (mb_strlen($msg, 'UTF-8') > 120) {
        return '操作失败，可点击「详细错误」查看原因';
    }
    return $msg;
};

$auth->start();

// 随机入口路径二次校验：仅 Nginx 反代注入的头部匹配才放行
if (!hash_equals($config->get('entry'), (string) ($_SERVER['HTTP_X_LIGHTPANEL_ENTRY'] ?? ''))) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

$path = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

if (isset($_GET['api']) || str_ends_with(rtrim($path, '/'), '/api') || str_ends_with($path, '/api.php')) {
    $body = Http::body();
    $action = (string) ($body['action'] ?? '');
    $ok = true;
    $err = '';
    $detail = '';
    $data = null;

    try {
        if ($action === 'login') {
            $locked = $auth->lockedUntil();
            if ($locked > time()) {
                throw new \RuntimeException('失败次数过多，IP 已锁定至 ' . date('H:i:s', $locked));
            }
            if (!$auth->login((string) ($body['username'] ?? ''), (string) ($body['password'] ?? ''), (string) ($body['code'] ?? ''))) {
                throw new \RuntimeException('用户名、密码或动态验证码错误');
            }
            $audit->log('admin', 'login', 'panel', true);
            $data = ['authenticated' => true];
        } else {
            $auth->requireAuth();
            if (!$auth->checkCsrf((string) ($body['csrf'] ?? ''))) {
                throw new \RuntimeException('CSRF 校验失败，请刷新页面');
            }
            $data = match ($action) {
                'bootstrap' => [
                    'csrf'     => $auth->csrfToken(),
                    'username' => $auth->username(),
                    'version'  => $config->get('version', '0.1.1'),
                    'entry'   => $config->get('entry'),
                    'sites'   => $state->read()['sites'] ?? [],
                    'deleted' => $state->read()['deleted'] ?? [],
                    'waf'     => $waf->enabled(),
                ],
                'site.add' => $sites->add(
                    (string) ($body['domain'] ?? ''),
                    (bool) ($body['with_db'] ?? true),
                    (bool) ($body['ssl'] ?? false),
                    isset($body['db_pass']) && $body['db_pass'] !== '' ? (string) $body['db_pass'] : null,
                ),
                'site.delete' => (function () use ($sites, $body) {
                    $sites->delete((string) ($body['domain'] ?? ''), (bool) ($body['purge'] ?? false));
                    return ['deleted' => true];
                })(),
                'site.restore' => (function () use ($sites, $body) {
                    $sites->restore((string) ($body['domain'] ?? ''));
                    return ['restored' => true];
                })(),
                'site.toggle' => (function () use ($sites, $body) {
                    $sites->toggle((string) ($body['domain'] ?? ''), (bool) ($body['up'] ?? true));
                    return ['ok' => true];
                })(),
                'site.logs' => [
                    'content' => $sites->logs(
                        (string) ($body['domain'] ?? ''),
                        (string) ($body['type'] ?? 'access'),
                        (int) ($body['lines'] ?? 100),
                    ),
                ],
                'site.clearLogs' => (function () use ($sites, $body) {
                    $sites->clearLogs((string) ($body['domain'] ?? ''));
                    return ['ok' => true];
                })(),
                'site.runIdentity' => $sites->setRunIdentity(
                    (string) ($body['domain'] ?? ''),
                    (string) ($body['user'] ?? 'www'),
                    (string) ($body['group'] ?? 'www'),
                ),
                'db.list' => ['databases' => $db->listDatabases(), 'credentials' => $db->credentials()],
                'db.resetPassword' => (function () use ($db, $body) {
                    $db->resetPassword((string) ($body['user'] ?? ''), (string) ($body['password'] ?? ''));
                    return ['ok' => true];
                })(),
                'cert.status' => (function () use ($certs, $state, $body) {
                    $domain = (string) ($body['domain'] ?? '');
                    if ($domain !== '') {
                        return ['cert' => $certs->status($domain)];
                    }
                    $out = [];
                    foreach (array_keys($state->read()['sites'] ?? []) as $d) {
                        $out[] = $certs->status($d);
                    }
                    return ['certs' => $out];
                })(),
                'cert.acmeStatus' => ['account' => $certs->acmeStatus()],
                'cert.acmeAccount' => [
                    'output' => $certs->saveAcmeAccount(
                        (string) ($body['email'] ?? ''),
                        (string) ($body['server'] ?? 'letsencrypt'),
                        (string) ($body['eab_kid'] ?? ''),
                        (string) ($body['eab_hmac'] ?? ''),
                    ),
                ],
                'cert.dnsStatus' => ['providers' => $certs->dnsProviders()],
                'cert.dnsSave' => ['output' => $certs->saveDnsCredentials(
                    (string) ($body['provider'] ?? ''),
                    is_array($body['fields'] ?? null) ? $body['fields'] : [],
                )],
                'cert.issue' => [
                    'output' => $certs->issue(
                        (string) ($body['domain'] ?? ''),
                        (string) ($body['provider'] ?? ''),
                        (string) ($body['email'] ?? ''),
                    ),
                ],
                'cert.install' => (function () use ($certs, $body) {
                    $certs->install(
                        (string) ($body['domain'] ?? ''),
                        (string) ($body['key_pem'] ?? ''),
                        (string) ($body['chain_pem'] ?? ''),
                    );
                    return ['ok' => true];
                })(),
                'waf.toggle' => (function () use ($waf, $body) {
                    $waf->toggle((bool) ($body['on'] ?? true));
                    return ['enabled' => $waf->enabled()];
                })(),
                'waf.iplist' => (function () use ($waf, $body) {
                    $raw = preg_split('/\R|[,;]+/', (string) ($body['entries'] ?? '')) ?: [];
                    $waf->setIpList((string) ($body['kind'] ?? ''), $raw);
                    return ['ok' => true];
                })(),
                'service.list' => ['services' => $services->statusAll()],
                'service.run' => [
                    'output' => $services->run((string) ($body['service'] ?? ''), (string) ($body['op'] ?? 'status')),
                ],
                'audit.list' => ['logs' => $audit->tail((int) ($body['limit'] ?? 100))],
                'auth.changePassword' => (function () use ($auth, $body) {
                    $auth->changePassword((string) ($body['current'] ?? ''), (string) ($body['new'] ?? ''));
                    return ['ok' => true];
                })(),
                'auth.changeUsername' => (function () use ($auth, $body) {
                    $auth->changeUsername((string) ($body['current'] ?? ''), (string) ($body['username'] ?? ''));
                    return ['ok' => true];
                })(),
                'account.totp' => [
                    'enabled' => $auth->totpEnabled(),
                    'uri'     => $auth->totpUri(),
                    'secret'  => $auth->totpSecret(),
                ],
                'account.totpToggle' => (function () use ($auth, $body) {
                    $current = (string) ($body['current'] ?? '');
                    if ((bool) ($body['enable'] ?? false)) {
                        return ['enabled' => true, 'uri' => $auth->enableTotp($current)];
                    }
                    $auth->disableTotp($current);
                    return ['enabled' => false, 'uri' => ''];
                })(),
                'auth.logout' => (function () use ($auth) {
                    $auth->logout();
                    return ['ok' => true];
                })(),
                default => throw new \InvalidArgumentException('未知操作: ' . $action),
            };
            if ($action !== 'auth.logout') {
                $audit->log('admin', $action, (string) ($body['domain'] ?? $body['service'] ?? ''), true);
            }
        }
    } catch (\Throwable $e) {
        $ok = false;
        $raw = $e->getMessage();
        $err = $friendlyError($raw);
        $detail = $raw !== $err ? $raw : '';
        $audit->log('admin', $action, (string) ($body['domain'] ?? ''), false, $raw);
    }

    Http::json(['ok' => $ok, 'data' => $data, 'error' => $err, 'detail' => $detail], $ok ? 200 : 400);
}

// 静态资源带文件修改时间版本号，避免面板 vhost 的 expires 7d 导致升级后仍加载旧缓存
$assetVer = static function (string $file): string {
    $path = __DIR__ . '/' . $file;
    return (string) (is_file($path) ? filemtime($path) : '1');
};
?><!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>LightPanel · 轻量 LNMP 面板</title>
<script>
(function () {
  var t;
  try { t = localStorage.getItem('lp-theme'); } catch (e) {}
  if (t !== 'light' && t !== 'dark') {
    t = (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) ? 'light' : 'dark';
  }
  document.documentElement.dataset.theme = t;
  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.theme-toggle').forEach(function (b) {
      b.addEventListener('click', function () {
        var next = document.documentElement.dataset.theme === 'light' ? 'dark' : 'light';
        document.documentElement.dataset.theme = next;
        try { localStorage.setItem('lp-theme', next); } catch (e) {}
      });
    });
  });
})();
</script>
<link rel="stylesheet" href="assets/style.css?v=<?= $assetVer('assets/style.css') ?>">
</head>
<body>
<?php if (!$auth->isLoggedIn()): ?>
<div class="login-wrap">
  <button class="icon-btn theme-toggle login-theme" type="button" aria-label="切换明暗主题" title="切换明暗主题">
    <svg class="icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
    <svg class="icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
  </button>
  <form class="card login" id="login-form">
    <div class="brand"><span class="brand-mark">LP</span>LightPanel</div>
    <h1>登录控制台</h1>
    <p class="sub">轻量级 LNMP 站点管理面板</p>
    <label>用户名<input type="text" name="username" required autocomplete="username" autofocus></label>
    <label>管理员密码<input type="password" name="password" required autocomplete="current-password"></label>
    <?php if ($auth->totpSecret() !== ''): ?>
    <label>2FA 动态码（6 位）<input type="text" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code"></label>
    <?php endif; ?>
    <button type="submit" class="btn">登录</button>
    <p class="msg" id="login-msg"></p>
    <p class="lp-credit login-credit" title="署名链：<?= htmlspecialchars($credit['full'], ENT_QUOTES) ?>">LightPanel <?= htmlspecialchars($credit['short'], ENT_QUOTES) ?> · <a href="https://github.com/thriken" target="_blank" rel="noopener noreferrer">GitHub</a></p>
  </form>
</div>
<script>
document.getElementById('login-form').addEventListener('submit', async e => {
  e.preventDefault();
  const f = new FormData(e.target);
  const msg = document.getElementById('login-msg');
  msg.textContent = '';
  const r = await fetch('index.php?api=1', {method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({action:'login', username:f.get('username'), password:f.get('password'), code:f.get('code')})});
  const j = await r.json();
  if (j.ok) location.reload(); else msg.textContent = j.error || '登录失败';
});
</script>
<?php else: ?>
<div id="app" class="layout">
  <aside class="sidebar">
    <div class="brand"><span class="brand-mark">LP</span>LightPanel <span>v<?= htmlspecialchars($config->get('version', '0.1.1'), ENT_QUOTES) ?></span></div>
    <nav id="nav">
      <button data-tab="sites" class="active"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M8 4v16"/></svg>站点</button>
      <button data-tab="files"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg>文件</button>
      <button data-tab="db"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/></svg>数据库</button>
      <button data-tab="cert"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg>证书</button>
      <button data-tab="waf"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M12 3l8 4v5c0 5-3.5 8-8 9-4.5-1-8-4-8-9V7l8-4z"/><path d="M12 8v8M8 12h8"/></svg>WAF</button>
      <button data-tab="service"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>服务</button>
      <button data-tab="audit"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 3h9l4 4v14H6z"/><path d="M15 3v5h4M9 12h6M9 16h6"/></svg>审计</button>
      <button data-tab="account"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-6 8-6s8 2 8 6"/></svg>账户</button>
    </nav>
    <button id="logout" class="logout">退出登录</button>
    <div class="lp-credit sidebar-credit" title="署名链：<?= htmlspecialchars($credit['full'], ENT_QUOTES) ?>">
      LightPanel <?= htmlspecialchars($credit['short'], ENT_QUOTES) ?><br>
      <a href="https://github.com/thriken" target="_blank" rel="noopener noreferrer">github.com/thriken</a>
    </div>
  </aside>
  <main>
    <header class="topbar">
      <h2 id="title">站点管理</h2>
      <div class="topbar-right">
        <span class="badge" id="status">就绪</span>
        <button class="icon-btn theme-toggle" type="button" aria-label="切换明暗主题" title="切换明暗主题">
          <svg class="icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
          <svg class="icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
        </button>
      </div>
    </header>
    <section id="panel-content"><p class="muted">加载中...</p></section>
  </main>
</div>
<script>window.LP_BOOT = {csrf: <?= json_encode($auth->csrfToken()) ?>, entry: <?= json_encode($config->get('entry')) ?>};</script>
<script src="assets/vendor/qrcode.js"></script>
<script src="assets/app.js?v=<?= $assetVer('assets/app.js') ?>"></script>
<?php endif; ?>
</body>
</html>
