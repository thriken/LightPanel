/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
/* LightPanel 前端：无框架，单页切换 */
const LP = window.LP_BOOT || {csrf: '', entry: ''};
let boot = null;
let currentTab = 'sites';
let certSub = 'main';

const $ = s => document.querySelector(s);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

async function api(action, extra = {}) {
  const r = await fetch('index.php?api=1', {
    method: 'POST',
    headers: {'Content-Type': 'application/json'},
    body: JSON.stringify({action, csrf: LP.csrf, ...extra})
  });
  return r.json();
}

function toast(text, bad = false, detail = '') {
  const t = $('#toast') || Object.assign(document.createElement('div'), {id: 'toast', className: 'toast'});
  if (!t.parentNode) document.body.appendChild(t);
  t.innerHTML = '';
  const msg = document.createElement('span');
  msg.textContent = text;
  t.appendChild(msg);
  if (bad && detail) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'ghost sm';
    btn.style.marginLeft = '10px';
    btn.textContent = '详细错误';
    const pre = document.createElement('pre');
    pre.textContent = detail;
    pre.style.display = 'none';
    pre.style.marginTop = '8px';
    pre.style.maxHeight = '220px';
    btn.onclick = () => {
      const open = pre.style.display === 'none';
      pre.style.display = open ? 'block' : 'none';
      btn.textContent = open ? '收起' : '详细错误';
      clearTimeout(t._timer);
      if (open) t.style.display = 'block';
    };
    t.appendChild(btn);
    t.appendChild(pre);
  }
  t.style.borderColor = bad ? 'var(--err)' : 'var(--acc)';
  t.style.display = 'block';
  clearTimeout(t._timer);
  if (!detail) t._timer = setTimeout(() => t.style.display = 'none', 5000);
}

async function copyText(text, label = '内容') {
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(text);
    } else {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      if (!document.execCommand('copy')) throw new Error('copy failed');
      ta.remove();
    }
    toast(`已复制${label}`);
  } catch (e) {
    toast('复制失败，请手动选中复制', true);
  }
}

async function run(action, extra = {}, okMsg = '操作成功') {
  const res = await api(action, extra);
  if (!res.ok) { toast(res.error || '操作失败', true, res.detail || ''); return null; }
  toast(okMsg);
  return res.data;
}

const TITLES = {sites:'站点管理', files:'文件管理', db:'数据库', cert:'SSL 证书', waf:'WAF 防护', service:'服务控制', audit:'审计日志', account:'账户安全'};
const DNS_FIELDS = {
  ali: [['Ali_Key', 'AccessKey ID'], ['Ali_Secret', 'AccessKey Secret']],
  dp:  [['DP_Id', 'DP_Id'], ['DP_Key', 'DP_Key']],
  cf:  [['CF_Token', 'API Token'], ['CF_Account_ID', 'Account ID']],
};

$('#nav').addEventListener('click', async e => {
  const btn = e.target.closest('button[data-tab]');
  if (!btn) return;
  document.querySelectorAll('#nav button').forEach(b => b.classList.toggle('active', b === btn));
  currentTab = btn.dataset.tab;
  $('#title').textContent = TITLES[currentTab];
  await render();
});

$('#logout').addEventListener('click', async () => {
  await api('auth.logout');
  location.reload();
});

async function render() {
  const box = $('#panel-content');
  if (currentTab === 'sites') return renderSites(box);
  if (currentTab === 'files') return renderFiles(box);
  if (currentTab === 'db') return renderDb(box);
  if (currentTab === 'cert') return renderCert(box);
  if (currentTab === 'waf') return renderWaf(box);
  if (currentTab === 'service') return renderService(box);
  if (currentTab === 'audit') return renderAudit(box);
  if (currentTab === 'account') return renderAccount(box);
}

async function refreshBoot() {
  const r = await api('bootstrap');
  if (r.ok) boot = r.data; else toast(r.error, true);
}

async function renderFiles(box) {
  box.innerHTML = `<div class="card" style="padding:0;overflow:hidden"><iframe class="fm-frame" src="tools/filemanager.php" title="文件管理"></iframe></div>`;
}

async function renderSites(box) {
  const sites = Object.values(boot?.sites || {});
  const deleted = Object.keys(boot?.deleted || {});
  box.innerHTML = `
    <div class="grid">
      <div class="card"><div class="muted">运行中站点</div><div class="stat">${sites.filter(s => s.enabled).length}</div></div>
      <div class="card"><div class="muted">站点总数</div><div class="stat">${sites.length}</div></div>
      <div class="card"><div class="muted">软删除可恢复</div><div class="stat">${deleted.length}</div></div>
    </div>
    <div class="card"><h3>新增站点</h3>
      <div class="row">
        <label>域名<input id="new-domain" placeholder="example.com" required></label>
        <label>数据库<label style="flex-direction:row;align-items:center;gap:6px"><input id="new-db" type="checkbox" checked style="width:auto"> 同时建库建用户</label></label>
        <label>SSL<label style="flex-direction:row;align-items:center;gap:6px"><input id="new-ssl" type="checkbox" style="width:auto"> 启用证书模板（需先签发/导入证书）</label></label>
        <button class="btn" id="btn-add">创建站点</button>
      </div>
    </div>
    <div class="card"><h3>站点列表</h3>
      ${sites.length ? `<table><thead><tr><th>域名</th><th>状态</th><th>运行用户/组</th><th>数据库</th><th>操作</th></tr></thead><tbody>
        ${sites.map(s => `<tr>
          <td>${esc(s.domain)}<br><small>${esc(s.created || '')}</small></td>
          <td><span class="tag ${s.enabled ? 'ok' : 'warn'}">${s.enabled ? '在线' : '已下线 503'}</span> ${s.ssl ? '<span class="tag">SSL</span>' : ''}</td>
          <td>${esc(s.run_user || 'www')}:${esc(s.run_group || 'www')}</td>
          <td>${s.db ? esc(s.db) : '<small>无</small>'}</td>
          <td style="white-space:nowrap">
            <button class="sm ghost" data-act="toggle" data-d="${esc(s.domain)}" data-up="${s.enabled ? 0 : 1}">${s.enabled ? '停用' : '启用'}</button>
            <button class="sm ghost" data-act="perms" data-d="${esc(s.domain)}">权限</button>
            <button class="sm ghost" data-act="logs" data-d="${esc(s.domain)}">日志</button>
            <button class="sm danger" data-act="del" data-d="${esc(s.domain)}">删除</button>
          </td></tr>`).join('')}
      </tbody></table>` : '<p class="muted">暂无站点</p>'}
    </div>
    ${deleted.length ? `<div class="card"><h3>回收站（软删除）</h3><div class="row">
      ${deleted.map(d => `<button class="sm ghost" data-act="restore" data-d="${esc(d)}">恢复 ${esc(d)}</button>`).join('')}
    </div></div>` : ''}
    <div id="perm-box"></div>
    <div id="log-box"></div>`;

  $('#btn-add').onclick = async () => {
    const d = await run('site.add', {
      domain: $('#new-domain').value.trim(),
      with_db: $('#new-db').checked,
      ssl: $('#new-ssl').checked
    }, '站点创建成功');
    if (d) {
      await refreshBoot(); await render();
      if (d.db_pass) toast(`一次性数据库密码（请立即保存）：${d.db_user} / ${d.db_pass}`, false);
    }
  };
  box.querySelectorAll('button[data-act]').forEach(btn => btn.onclick = async () => {
    const d = btn.dataset.d, act = btn.dataset.act;
    if (act === 'toggle') {
      if (await run('site.toggle', {domain: d, up: btn.dataset.up === '1'})) { await refreshBoot(); await render(); }
    } else if (act === 'del') {
      if (!confirm(`确认删除站点 ${d}？默认先备份并软删除，站点文件保留。`)) return;
      const purge = confirm('是否同时物理删除站点文件与数据库？（取消则仅软删除）');
      if (await run('site.delete', {domain: d, purge})) { await refreshBoot(); await render(); }
    } else if (act === 'restore') {
      if (await run('site.restore', {domain: d})) { await refreshBoot(); await render(); }
    } else if (act === 'perms') {
      showPerms(d, (boot?.sites || {})[d] || {});
    } else if (act === 'logs') {
      await showLogs(d);
    }
  });
}

function showPerms(domain, site) {
  const u = site.run_user || 'www', g = site.run_group || 'www';
  $('#perm-box').innerHTML = `<div class="card"><h3>${esc(domain)} · 运行用户/组与目录权限修复</h3>
    <div class="row">
      <label>用户<input id="perm-user" value="${esc(u)}" placeholder="www 或 1000" required></label>
      <label>用户组<input id="perm-group" value="${esc(g)}" placeholder="www 或 1000" required></label>
      <button class="btn" id="perm-save">保存并修复权限</button>
      <button class="sm ghost" id="perm-reset">恢复 www:www</button>
    </div>
    <p class="muted" style="margin:10px 0 0;font-size:12px">填系统用户名或数字 UID/GID（如 <code>1000</code>），禁用 root。保存后自动调整 <code>webroot/</code> 属主与读写权限、同步 PHP-FPM 运行身份；<code>ssl/</code> 与 access/error 日志仍由 <code>www</code> 持有，slow.log 归运行用户。</p>
  </div>`;
  const submit = async () => {
    const data = await run('site.runIdentity', {
      domain, user: $('#perm-user').value.trim(), group: $('#perm-group').value.trim()
    }, '运行用户/组已保存，站点目录权限已修复');
    if (data) { await refreshBoot(); await render(); }
  };
  $('#perm-save').onclick = submit;
  $('#perm-reset').onclick = () => { $('#perm-user').value = 'www'; $('#perm-group').value = 'www'; submit(); };
}

async function showLogs(domain) {
  const data = await run('site.logs', {domain, type: 'access', lines: 120});
  if (!data) return;
  $('#log-box').innerHTML = `<div class="card"><h3>${esc(domain)} 访问日志 <button class="sm ghost" id="log-err">错误日志</button> <button class="sm ghost" id="log-clear">清空</button></h3>
    <pre id="log-pre">${esc(data.content || '(空)')}</pre></div>`;
  $('#log-err').onclick = async () => {
    const r = await run('site.logs', {domain, type: 'error', lines: 120});
    if (r) $('#log-pre').textContent = r.content || '(空)';
  };
  $('#log-clear').onclick = async () => {
    if (await run('site.clearLogs', {domain}, '日志已清空')) $('#log-pre').textContent = '(空)';
  };
}

async function renderDb(box) {
  const r = await api('db.list');
  const dbs = r.ok ? (r.data.databases || []) : [];
  const creds = r.ok ? (r.data.credentials || []) : [];
  const known = new Set(creds.map(c => c.db));
  const others = dbs.filter(d => !known.has(d));
  box.innerHTML = `
    <div class="card"><h3>数据库账号与密码</h3>
      ${creds.length ? `<div class="table-wrap"><table><thead><tr><th>数据库</th><th>账号</th><th>密码</th><th>操作</th></tr></thead><tbody>
        ${creds.map(c => `<tr>
          <td><code>${esc(c.db)}</code></td>
          <td><code>${esc(c.user)}</code></td>
          <td><code>${esc(c.password)}</code></td>
          <td><button class="ghost sm" data-copy="${esc(c.user)}" data-label="账号">复制账号</button>
              <button class="ghost sm" data-copy="${esc(c.password)}" data-label="密码">复制密码</button></td>
        </tr>`).join('')}
      </tbody></table></div>` : '<p class="muted">暂无面板托管的数据库账号。新建站点时勾选「同时建库建用户」即可自动生成。</p>'}
      <p class="muted" style="margin-top:12px">账号密码保存在服务器 <code>/home/www/panel/data/db-credentials.json</code>（权限 600），重置密码后自动同步。</p>
    </div>
    <div class="card"><h3>其他数据库</h3><pre>${esc(others.join('\n') || '(无)')}</pre></div>
    <div class="card"><h3>重置数据库用户密码</h3><div class="row">
      <label>用户名<input id="db-user" placeholder="example_com"></label>
      <label>新密码（≥12位）<input id="db-pass" type="password" autocomplete="new-password"></label>
      <button class="btn" id="db-reset">重置密码</button>
    </div></div>`;
  box.querySelectorAll('button[data-copy]').forEach(b => {
    b.onclick = () => copyText(b.dataset.copy, b.dataset.label);
  });
  $('#db-reset').onclick = async () => {
    if (await run('db.resetPassword', {user: $('#db-user').value.trim(), password: $('#db-pass').value})) {
      $('#db-pass').value = '';
      await renderDb(box);
    }
  };
}

async function renderCert(box) {
  const [acme, dns] = await Promise.all([api('cert.acmeStatus'), api('cert.dnsStatus')]);
  const acc = acme.ok ? acme.data.account : {};
  const providers = dns.ok ? dns.data.providers : [];
  const providerText = providers.length ? providers.map(esc).join('、') : '无';
  const settingsHtml = `
    <div class="card"><h3>DNS API 凭据配置</h3>
      <div class="row"><label>DNS 服务商<select id="dns-provider">
        <option value="ali">阿里云 DNS (ali)</option>
        <option value="dp">腾讯云 DNSPod (dp)</option>
        <option value="cf">Cloudflare (cf)</option>
      </select></label></div>
      <div class="row" id="dns-fields" style="margin-top:10px"></div>
      <div class="row" style="margin-top:10px"><button class="btn" id="dns-save">保存 DNS 凭据</button></div>
      <p class="muted" style="margin-top:10px">已配置服务商：<b>${providerText}</b>。凭据写入服务器 <code>/etc/lightpanel/dns.env</code>（root 600），不向前端回显，可在此随时覆盖更新。</p>
    </div>`;
  const mainHtml = `
    <div class="card"><h3>ACME 账户与 TOKEN 配置</h3>
      <p class="muted">当前 CA：<b>${esc(acc.server || 'letsencrypt')}</b>　注册邮箱：<b>${esc(acc.email || '未设置')}</b>　EAB TOKEN：<span class="tag ${acc.eab === 'yes' ? 'ok' : ''}">${acc.eab === 'yes' ? '已配置' : '未配置'}</span></p>
      <div class="row">
        <label>ACME 注册邮箱<input id="acme-email" value="${esc(acc.email || '')}" placeholder="admin@example.com"></label>
        <label>默认 CA<select id="acme-server">
          ${['letsencrypt', 'zerossl', 'buypass'].map(s => `<option value="${s}" ${(acc.server || 'letsencrypt') === s ? 'selected' : ''}>${s}</option>`).join('')}
        </select></label>
      </div>
      <div class="row" style="margin-top:10px">
        <label>EAB KID（ZeroSSL 等需要）<input id="acme-kid" placeholder="留空则不启用 EAB" autocomplete="off"></label>
        <label>EAB HMAC Key<input id="acme-hmac" type="password" placeholder="留空则不启用 EAB" autocomplete="off"></label>
        <button class="btn" id="acme-save">保存账户与 TOKEN</button>
      </div>
      <p class="muted">密钥保存于服务器 /etc/lightpanel/acme.env（root 600），不向前端回显；仅使用 ZeroSSL/Buypass 等需要 EAB 的 CA 时填写。</p>
    </div>
    <div class="card"><h3>DNS API 自动签发（通配符/内网域名）</h3><div class="row">
      <label>域名<input id="cert-domain" placeholder="example.com 或 *.example.com"></label>
      <label>DNS 服务商<input id="cert-provider" placeholder="ali / dp / cf"></label>
      <label>ACME 注册邮箱<input id="cert-email" placeholder="admin@example.com"></label>
      <button class="btn" id="cert-issue">签发并安装</button>
    </div><p class="muted">已配置凭据的服务商：<b>${providerText}</b>；在「设置」子页填写 API 凭据即可，无需登录终端。<button type="button" class="ghost sm" id="goto-dns-settings" style="margin-left:6px">去配置</button></p></div>
    <div class="card"><h3>导入已有证书</h3><div class="row">
      <label>域名<input id="imp-domain" placeholder="example.com"></label>
      <label>私钥(key.pem)<textarea id="imp-key" rows="3"></textarea></label>
      <label>证书链(fullchain.pem)<textarea id="imp-chain" rows="3"></textarea></label>
      <button class="btn" id="imp-btn">安装证书</button>
    </div></div>`;
  box.innerHTML = `
    <div class="subtabs" id="cert-subtabs">
      <button type="button" data-sub="main" class="${certSub === 'main' ? 'active' : ''}">签发与管理</button>
      <button type="button" data-sub="settings" class="${certSub === 'settings' ? 'active' : ''}">设置</button>
    </div>
    ${certSub === 'settings' ? settingsHtml : mainHtml}`;
  $('#cert-subtabs').onclick = e => {
    const b = e.target.closest('button[data-sub]');
    if (!b || b.dataset.sub === certSub) return;
    certSub = b.dataset.sub;
    renderCert(box);
  };
  if (certSub === 'settings') {
    const renderDnsFields = () => {
      $('#dns-fields').innerHTML = DNS_FIELDS[$('#dns-provider').value].map(([k, label]) =>
        `<label>${label}<input id="dns-${k}" type="password" autocomplete="off" placeholder="${label}"></label>`).join('');
    };
    renderDnsFields();
    $('#dns-provider').onchange = renderDnsFields;
    $('#dns-save').onclick = async () => {
      const provider = $('#dns-provider').value;
      const fields = {};
      for (const [k] of DNS_FIELDS[provider]) fields[k] = $(`#dns-${k}`).value.trim();
      if (await run('cert.dnsSave', {provider, fields}, 'DNS API 凭据已保存')) {
        await refreshBoot();
        await renderCert(box);
      }
    };
    return;
  }
  $('#goto-dns-settings').onclick = () => { certSub = 'settings'; renderCert(box); };
  $('#acme-save').onclick = async () => {
    const d = await run('cert.acmeAccount', {
      email: $('#acme-email').value.trim(),
      server: $('#acme-server').value,
      eab_kid: $('#acme-kid').value.trim(),
      eab_hmac: $('#acme-hmac').value.trim(),
    }, 'ACME 账户与 TOKEN 已保存');
    if (d) { $('#acme-kid').value = ''; $('#acme-hmac').value = ''; }
  };
  $('#cert-issue').onclick = async () => {
    const d = await run('cert.issue', {domain: $('#cert-domain').value.trim(), provider: $('#cert-provider').value.trim(), email: $('#cert-email').value.trim()}, '证书签发并已绑定到站点');
    if (d) { await refreshBoot(); toast(d.output.slice(-400)); }
  };
  $('#imp-btn').onclick = async () => {
    if (await run('cert.install', {domain: $('#imp-domain').value.trim(), key_pem: $('#imp-key').value, chain_pem: $('#imp-chain').value}, '证书已导入并绑定到站点')) {
      $('#imp-key').value = ''; $('#imp-chain').value = ''; await refreshBoot(); await render();
    }
  };
}

async function renderWaf(box) {
  const on = boot?.waf || false;
  box.innerHTML = `
    <div class="card"><h3>ngx_lua_waf 全局开关</h3>
      <p>当前状态：<span class="tag ${on ? 'ok' : 'err'}">${on ? '已开启' : '已关闭'}</span></p>
      <button class="btn" id="waf-toggle">${on ? '关闭 WAF' : '开启 WAF'}</button>
    </div>
    <div class="card"><h3>IP 白名单 / 黑名单（每行一个 IP 或 CIDR）</h3><div class="row">
      <label>白名单<textarea id="waf-white" rows="5" placeholder="127.0.0.1"></textarea></label>
      <label>黑名单<textarea id="waf-black" rows="5" placeholder="192.0.2.1/24"></textarea></label>
    </div>
    <div class="row" style="margin-top:10px">
      <button class="btn" id="waf-save-white">保存白名单</button>
      <button class="btn" id="waf-save-black">保存黑名单</button>
    </div></div>`;
  $('#waf-toggle').onclick = async () => {
    if (await run('waf.toggle', {on: !on})) { await refreshBoot(); await render(); }
  };
  $('#waf-save-white').onclick = () => run('waf.iplist', {kind: 'whitelist', entries: $('#waf-white').value});
  $('#waf-save-black').onclick = () => run('waf.iplist', {kind: 'blacklist', entries: $('#waf-black').value});
}

async function renderService(box) {
  const r = await api('service.list');
  const list = r.ok ? r.data.services : [];
  const label = s => s === 'running' ? '运行中' : s === 'stopped' ? '已停止' : '未知';
  box.innerHTML = `<div class="card"><h3>系统服务 <button class="sm ghost" id="svc-refresh" style="float:right">刷新状态</button></h3>
    <table><thead><tr><th>服务</th><th>当前状态</th><th>操作</th></tr></thead><tbody>
    ${list.map(s => `<tr><td>${esc(s.name)}</td>
      <td><span class="led ${s.state === 'running' ? 'ok' : s.state === 'stopped' ? 'err' : 'idle'}"></span>${label(s.state)}</td>
      <td>${['status', 'reload', 'restart', 'start', 'stop'].map(op => `<button class="sm ghost" data-s="${esc(s.name)}" data-op="${op}">${op}</button>`).join(' ')}
    </td></tr>`).join('')}
  </tbody></table><pre id="svc-out" style="margin-top:12px"></pre></div>`;
  $('#svc-refresh').onclick = () => render();
  box.querySelectorAll('button[data-s]').forEach(btn => btn.onclick = async () => {
    const d = await run('service.run', {service: btn.dataset.s, op: btn.dataset.op});
    if (d) { $('#svc-out').textContent = d.output || '(无输出)'; await render(); }
  });
}

async function renderAudit(box) {
  const r = await api('audit.list', {limit: 100});
  const logs = r.ok ? r.data.logs : [];
  box.innerHTML = `<div class="card"><h3>最近审计记录</h3>
    <table><thead><tr><th>时间</th><th>操作</th><th>对象</th><th>结果</th><th>IP</th><th>详情</th></tr></thead><tbody>
    ${logs.map(l => `<tr><td>${esc(l.time)}</td><td>${esc(l.action)}</td><td>${esc(l.target)}</td>
      <td><span class="tag ${l.ok ? 'ok' : 'err'}">${l.ok ? '成功' : '失败'}</span></td>
      <td>${esc(l.ip)}</td><td><small>${esc(l.detail)}</small></td></tr>`).join('')}
    </tbody></table></div>`;
}

async function renderAccount(box) {
  const r = await api('account.totp');
  const t = r.ok ? r.data : {enabled: false};
  box.innerHTML = `<div class="card"><h3>管理员账户</h3>
    <p class="muted">当前用户名：<strong>${esc(boot?.username || '')}</strong>（5-15 位字母/数字/-/_，禁用 root、admin、manager）</p>
    <h4>修改用户名</h4><div class="row">
      <label>当前密码<input id="user-pass" type="password"></label>
      <label>新用户名<input id="new-user" type="text" autocomplete="username" placeholder="5-15 位"></label>
      <button class="btn" id="btn-user">更新</button>
    </div>
    <h4 style="margin-top:18px">修改管理员密码</h4><div class="row">
      <label>当前密码<input id="cur-pass" type="password"></label>
      <label>新密码（≥12位）<input id="new-pass" type="password" autocomplete="new-password"></label>
      <button class="btn" id="btn-pass">更新</button>
    </div></div>
    <div class="card"><h3>TOTP 双因素验证 <span class="tag ${t.enabled ? 'ok' : 'warn'}">${t.enabled ? '已开启' : '未开启'}</span>
      <label class="switch" title="开启或关闭 2FA"><input type="checkbox" id="totp-toggle" ${t.enabled ? 'checked' : ''}><span></span></label>
    </h3>
      <div id="totp-confirm" class="row" style="display:none;margin-bottom:14px">
        <label>当前密码<input id="totp-current" type="password" autocomplete="current-password" placeholder="输入当前管理员密码以确认"></label>
        <button class="btn" id="totp-confirm-btn">确认</button>
        <button class="ghost" id="totp-cancel-btn">取消</button>
      </div>
      ${t.enabled ? `<div class="row" style="align-items:flex-start;gap:24px">
        <div id="totp-qr" style="background:#fff;padding:10px;border-radius:10px;width:max-content"></div>
        <div style="flex:1 1 260px">
          <p class="muted">用 Google Authenticator、Microsoft Authenticator、1Password 等验证器 App 扫描左侧二维码，添加 LightPanel 账户；之后登录时填 App 显示的 6 位动态码（每 30 秒刷新）。</p>
          <h4>或手动输入密钥</h4>
          <div class="row"><code style="flex:1 1 220px;word-break:break-all">${esc(t.secret)}</code>
            <button class="ghost sm" id="totp-copy-secret">复制密钥</button></div>
        </div></div>` : '<p class="muted">当前未启用 2FA，登录只需用户名和密码。打开右上角开关即可开启并扫码绑定。</p>'}
    </div>`;
  if (t.enabled) {
    try {
      const qr = qrcode(0, 'M');
      qr.addData(t.uri);
      qr.make();
      $('#totp-qr').innerHTML = qr.createSvgTag({cellSize: 4, margin: 2});
    } catch (e) {
      $('#totp-qr').textContent = '二维码生成失败，请使用上方密钥手动添加';
    }
    $('#totp-copy-secret').onclick = () => copyText(t.secret, 'TOTP 密钥');
  }
  let pendingTotp = null;
  $('#totp-toggle').onchange = () => {
    pendingTotp = $('#totp-toggle').checked;
    $('#totp-toggle').checked = t.enabled;
    $('#totp-confirm').style.display = 'flex';
    $('#totp-confirm-btn').textContent = pendingTotp ? '确认开启' : '确认关闭';
    $('#totp-current').value = '';
    $('#totp-current').focus();
  };
  $('#totp-cancel-btn').onclick = () => { pendingTotp = null; $('#totp-confirm').style.display = 'none'; };
  $('#totp-confirm-btn').onclick = async () => {
    const current = $('#totp-current').value;
    if (!current) { toast('请输入当前密码', true); return; }
    const res = await run('account.totpToggle', {enable: pendingTotp, current},
      pendingTotp ? '2FA 已开启，请扫码绑定' : '2FA 已关闭');
    if (res) { pendingTotp = null; await renderAccount(box); }
  };
  $('#btn-user').onclick = async () => {
    if (await run('auth.changeUsername', {current: $('#user-pass').value, username: $('#new-user').value}, '用户名已更新')) {
      $('#user-pass').value = ''; $('#new-user').value = '';
      await refreshBoot();
      await renderAccount(box);
    }
  };
  $('#btn-pass').onclick = async () => {
    if (await run('auth.changePassword', {current: $('#cur-pass').value, new: $('#new-pass').value})) {
      $('#cur-pass').value = ''; $('#new-pass').value = '';
    }
  };
}

(async function init() {
  await refreshBoot();
  await render();
})();
