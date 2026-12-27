<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
$lpHost = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
$lpHost = htmlspecialchars($lpHost, ENT_QUOTES, 'UTF-8');
$lpPhp = htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="author" content="thriken <thriken@vip.qq.com> (https://github.com/thriken)">
<meta name="generator" content="LightPanel — https://github.com/thriken/LightPanel">
<title>站点已就绪 · <?= $lpHost ?></title>
<style>
  :root {
    --bg: #f6f8fc;
    --card: #ffffff;
    --txt: #1c2434;
    --mut: #64748b;
    --line: #e6ebf3;
    --acc: #3b5bdb;
    --acc2: #7048e8;
    --ok: #12b886;
    --shadow: 0 18px 48px rgba(30, 41, 59, .07), 0 2px 8px rgba(30, 41, 59, .04);
  }
  @media (prefers-color-scheme: dark) {
    :root {
      --bg: #0f1420;
      --card: #171f2e;
      --txt: #e9eef7;
      --mut: #94a3b8;
      --line: #273246;
      --acc: #748ffc;
      --acc2: #b197fc;
      --ok: #38d9a9;
      --shadow: 0 18px 48px rgba(0, 0, 0, .35), 0 2px 8px rgba(0, 0, 0, .2);
    }
  }
  * { box-sizing: border-box; }
  body {
    margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
    padding: 32px 20px; font: 15px/1.65 -apple-system, BlinkMacSystemFont, "Segoe UI",
      "PingFang SC", "Microsoft YaHei", sans-serif; color: var(--txt); background: var(--bg);
    position: relative; overflow-x: hidden;
  }
  body::before {
    content: ""; position: fixed; inset: -20% -10% auto -10%; height: 60vh; pointer-events: none;
    background: radial-gradient(60% 70% at 20% 20%, rgba(59, 91, 219, .14), transparent 70%),
                radial-gradient(55% 65% at 85% 10%, rgba(112, 72, 232, .12), transparent 70%);
  }
  .wrap { position: relative; width: min(860px, 100%); }
  .card {
    background: var(--card); border: 1px solid var(--line); border-radius: 20px;
    box-shadow: var(--shadow); overflow: hidden;
  }
  .top {
    height: 5px;
    background: linear-gradient(90deg, var(--acc), var(--acc2), var(--ok));
  }
  .inner { padding: 40px 44px 32px; }
  .brand { display: flex; align-items: center; gap: 12px; margin-bottom: 34px; }
  .logo {
    width: 38px; height: 38px; border-radius: 11px; flex: none;
    display: grid; place-items: center; color: #fff; font-weight: 800; font-size: 14px; letter-spacing: .5px;
    background: linear-gradient(135deg, var(--acc), var(--acc2));
    box-shadow: 0 6px 16px rgba(59, 91, 219, .28);
  }
  .brand-name { font-weight: 700; font-size: 17px; letter-spacing: -.2px; }
  .brand-tag {
    font-size: 11px; color: var(--mut); border: 1px solid var(--line);
    border-radius: 999px; padding: 2px 10px; margin-left: 2px;
  }
  .status {
    display: inline-flex; align-items: center; gap: 8px; font-size: 12px; font-weight: 600;
    color: var(--ok); background: color-mix(in srgb, var(--ok) 11%, transparent);
    border: 1px solid color-mix(in srgb, var(--ok) 26%, transparent);
    border-radius: 999px; padding: 5px 13px; margin-bottom: 16px;
  }
  .status::before {
    content: ""; width: 7px; height: 7px; border-radius: 50%; background: var(--ok);
    box-shadow: 0 0 0 3px color-mix(in srgb, var(--ok) 22%, transparent);
  }
  h1 { margin: 0 0 12px; font-size: clamp(28px, 4vw, 38px); line-height: 1.25; letter-spacing: -.6px; }
  .lead { margin: 0 0 28px; color: var(--mut); max-width: 620px; font-size: 15px; }
  .meta {
    display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 28px;
  }
  .meta-item {
    border: 1px solid var(--line); border-radius: 12px; padding: 13px 16px;
    background: color-mix(in srgb, var(--bg) 55%, var(--card));
  }
  .meta-k { font-size: 11px; color: var(--mut); letter-spacing: .4px; text-transform: uppercase; }
  .meta-v { font-size: 14px; font-weight: 600; margin-top: 3px; word-break: break-all; }
  .grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 28px; }
  .feat {
    border: 1px solid var(--line); border-radius: 12px; padding: 16px 18px;
    display: flex; gap: 13px; align-items: flex-start;
  }
  .feat svg {
    width: 20px; height: 20px; flex: none; margin-top: 2px; color: var(--acc);
  }
  .feat h2 { margin: 0 0 3px; font-size: 14px; font-weight: 650; }
  .feat p { margin: 0; font-size: 12.5px; color: var(--mut); line-height: 1.55; }
  .next {
    border-left: 3px solid var(--acc); border-radius: 0 10px 10px 0;
    background: color-mix(in srgb, var(--acc) 6%, transparent);
    padding: 14px 18px; font-size: 13px; color: var(--mut);
  }
  .next strong { color: var(--txt); }
  .next code {
    font: 12px/1.5 ui-monospace, SFMono-Regular, Consolas, monospace;
    background: color-mix(in srgb, var(--txt) 8%, transparent);
    border-radius: 5px; padding: 1px 6px;
  }
  footer {
    display: flex; flex-wrap: wrap; gap: 6px 16px; align-items: center; justify-content: space-between;
    padding: 18px 44px; border-top: 1px solid var(--line); font-size: 12px; color: var(--mut);
  }
  footer a { color: var(--acc); text-decoration: none; }
  footer a:hover { text-decoration: underline; }
  @media (max-width: 640px) {
    .inner { padding: 28px 22px 24px; }
    .meta, .grid { grid-template-columns: 1fr; }
    footer { padding: 16px 22px; }
    .brand { margin-bottom: 24px; }
  }
</style>
</head>
<body>
<div class="wrap">
  <div class="card">
    <div class="top"></div>
    <div class="inner">
      <div class="brand">
        <div class="logo">LP</div>
        <span class="brand-name">LightPanel</span>
        <span class="brand-tag">LNMP 2.4</span>
      </div>

      <div class="status">站点运行正常</div>
      <h1>站点已就绪</h1>
      <p class="lead">这是一个由 LightPanel 创建的全新站点。Nginx 虚拟主机、独立 PHP-FPM 进程池与站点目录均已自动配置完成，现在可以上传你的网站程序。</p>

      <div class="meta">
        <div class="meta-item"><div class="meta-k">当前站点</div><div class="meta-v"><?= $lpHost ?></div></div>
        <div class="meta-item"><div class="meta-k">PHP 版本</div><div class="meta-v"><?= $lpPhp ?></div></div>
        <div class="meta-item"><div class="meta-k">目录结构</div><div class="meta-v">ssl · webroot · log</div></div>
      </div>

      <div class="grid">
        <div class="feat">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/></svg>
          <div><h2>每站独立隔离</h2><p>独立 vhost、PHP-FPM pool 与 Unix socket，open_basedir 限定在本站 webroot。</p></div>
        </div>
        <div class="feat">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
          <div><h2>安全基线</h2><p>上传目录禁 PHP、隐藏文件拒绝访问、慢日志与操作审计，变更先校验再生效。</p></div>
        </div>
        <div class="feat">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/></svg>
          <div><h2>SSL 与 DNS-01 签发</h2><p>在面板「证书」页配置 DNS API 凭据即可签发（含通配符），成功后自动绑定本站。</p></div>
        </div>
        <div class="feat">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16M4 12h16M4 17h10"/><circle cx="18" cy="17" r="2"/></svg>
          <div><h2>面板一体化管理</h2><p>文件管理、数据库账号密码、WAF 黑白名单与备份，均可在 LightPanel 中完成。</p></div>
        </div>
      </div>

      <div class="next"><strong>下一步：</strong>将网站文件上传到本站 <code>webroot/</code> 目录并替换本 <code>index.php</code>；若需启用 HTTPS，请在 LightPanel 面板的「证书」页签发或导入证书，随后勾选「启用证书模板」。</div>
    </div>
    <footer>
      <span>LightPanel · Copyright © 2026 <a href="https://github.com/thriken" target="_blank" rel="noopener noreferrer">thriken</a> · MIT + 署名链许可（LICENSE）</span>
      <span><a href="https://github.com/thriken/LightPanel" target="_blank" rel="noopener noreferrer">github.com/thriken/LightPanel</a></span>
    </footer>
  </div>
</div>
</body>
</html>
