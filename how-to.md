# LightPanel 使用指南

面向已部署或准备部署 LightPanel 的 Linux 主机（LNMP 2.4 / Nginx + PHP 8.2+ + MySQL/MariaDB）。设计目标：面板专用端口 + 自定义入口（80 端口完全留给站点）、独立运行用户、root 操作白名单化、低资源占用。

### 定位与特点

LightPanel 是 **LNMP 2.4 的 Web 管理层**，不是 `lnmp` 管理命令的图形外壳：

- **LNMP 官方脚本只用于底座**：`./install.sh lnmp` 安装环境（定制 `lnmp.conf` 开启 Lua 与 `/home/www` 站点根目录）、`./uninstall.sh` 安全卸载、`lnmp <服务> <操作>` 启停重载；已装合规 LNMP 可直接复用
- **站点资源由面板自管**：不使用 `lnmp vhost add/del/list`、`lnmp ssl add`、`lnmp database`、`lnmp ftp add`；vhost/pool 由模板生成、经 `lightpanel-ctl` 白名单落盘，状态记在 `/home/www/panel/data/state.json`。**不要用 `lnmp vhost del` 直接删站**，否则面板状态会不同步
- **安全隔离**：面板专用公网端口 + 自定义入口；独立 `lpuser` 运行、独立 FPM pool 与 socket、root 操作白名单化、每站 `open_basedir`；变更先 `nginx -t`/`php-fpm -t` 校验并回滚
- **开箱功能**：每站默认带项目特点与版权署名的起始页（含域名、PHP 版本与配置指引）、运行用户/组与目录权限修复、内嵌文件管理、软删除/回收站/备份、acme.sh DNS 证书、ngx_lua_waf WAF、数据库账号密码复制、审计日志、TOTP 双因素

---

## 一、安装与入口

### 1. 环境检测

```bash
sudo bash install.sh --check-only
```

输出 LNMP 是否存在、PHP 版本、必需扩展（`mysqli/pdo_mysql/curl/gd/openssl`）、Nginx Lua 模块与数据库状态。退出码：`0` 可复用 / `10` 已有但不合规 / `20` 未安装。

### 2. 一键部署

```bash
sudo bash install.sh                         # 交互：校验数据库密码 → 设置端口/入口/管理员用户名与密码
sudo DB_ROOT_PASSWORD='<数据库root密码>' LP_PORT='28888' LP_ENTRY='mypanel' LP_USER='myuser' LP_PASS='<密码>' bash install.sh
```

程序安装到 `/opt/lightpanel`，配置在 `/etc/lightpanel`。交互安装依次提示：数据库 root 密码（立即校验，错误可重输）、面板专用端口（10000-65535，留空随机）、入口路径（默认 `panel`）、管理员用户名（5-15 位，禁用 `root`/`admin`/`manager`，留空随机）、管理员密码（12-128 位，不含单引号/反斜杠，留空随机）、是否启用 2FA（默认否）。

| 参数 | 说明 |
| --- | --- |
| `DB_ROOT_PASSWORD` | LNMP 数据库 root 密码；输入/传入后立即校验，失败立即中止 |
| `LP_PORT` | 面板专用公网端口，10000-65535；留空随机，交互终端会提示输入 |
| `LP_ENTRY` | 自定义入口，3-32 位字母/数字/`-`/`_`，默认 `panel` |
| `LP_USER` | 管理员用户名，5-15 位字母/数字/`-`/`_`，禁用 `root`/`admin`/`manager`（不区分大小写）；留空随机生成 5 位字母 |
| `LP_PASS` | 管理员密码，12-128 位且不含单引号/反斜杠；留空随机生成 |
| `ENABLE_2FA=y` / `DISABLE_2FA=y` | 启用 / 关闭 TOTP 2FA（**默认关闭**；交互安装也会询问） |
| `LNMP_AUTO=y DB_SELECT=n PHP_SELECT=n` | 仅未安装 LNMP 时用于无人值守安装，序号以官方菜单为准 |

若本机已有合规 LNMP（PHP 8.2+、扩展齐全、Nginx 已编译 Lua），**跳过 LNMP 安装**，仅幂等补齐 `ngx_lua_waf` 与 FPM pool 目录，然后直接部署面板；不合规时打印修复命令（如 `./upgrade.sh php`、`./addons.sh install ...`），不会重装覆盖现有环境。

安装结束打印：访问地址 `http://<服务器IP>:<专用端口>/<入口>/`、管理员用户名、管理员密码、2FA 状态（若开启则打印密钥与 `otpauth://` 链接）、专用端口与内部后端端口。内部后端端口仅监听 `127.0.0.1`；面板不占用 80 端口，因此即便站点绑定了与服务器相同的 IP/主机名，也不会影响面板访问。

### 3. 修改端口 / 入口 / 用户名 / 2FA

```bash
sudo LP_PORT='28888' LP_ENTRY='newpanel' DB_ROOT_PASSWORD='<数据库root密码>' bash install/bootstrap.sh
sudo php /opt/lightpanel/bin/lp-totp.php            # 打印当前 6 位动态码（无验证器时）
sudo php /opt/lightpanel/bin/lp-totp.php --disable  # 关闭 2FA
sudo php /opt/lightpanel/bin/lp-totp.php --enable   # 重新生成密钥并开启 2FA
sudo php /opt/lightpanel/bin/lp-totp.php --secret <KEY>  # 指定自有 Base32 密钥
sudo php /opt/lightpanel/bin/lp-totp.php --user 'myuser' # 修改管理员用户名
```

重新引导会重新生成端口、入口、管理员用户名与密码（可用 `LP_PORT`/`LP_ENTRY` 指定）。日常修改用户名/密码更推荐在面板「账户安全」页完成（需当前密码与 CSRF 令牌）。安全策略：登录失败 5 次锁定来源 IP 1 小时；会话 8 小时；所有写操作需 CSRF 令牌。

---

## 二、登录与界面

浏览器打开 `http://<服务器IP>:<专用端口>/<你的入口>/`，输入管理员用户名和密码（开启 2FA 时再填 6 位动态码）。用户名区分大小写，禁止使用 `root`、`admin`、`manager`。登录页与控制台右上角均有明暗主题切换按钮，首次跟随系统偏好，之后记住浏览器选择。

| 标签 | 用途 |
| --- | --- |
| 站点 | 新建/启停/日志/软删除/回收站恢复/物理删除 |
| 文件 | 基于 Tiny File Manager 的文件管理（上传/编辑/删除/压缩包） |
| 数据库 | 查看库列表与各库账号密码（一键复制账号/密码）、重置数据库用户密码 |
| 证书 | 分「签发与管理」「设置」两个子页：ACME 账户、DNS API 凭据、DNS-01 签发、导入证书 |
| WAF | 全局开关、IP 白名单与黑名单 |
| 服务 | Nginx / PHP-FPM 与当前在用的数据库服务状态（LED 指示灯）与启停重载 |
| 审计 | 最近 100 条操作日志（含成功/失败、IP、详情） |
| 账户 | 修改管理员用户名与密码、TOTP 2FA 开关与二维码 |

### 界面预览

以下截图取自运行中的面板（示例数据，域名与凭据请按实际环境填写）：

| 界面 | 截图 |
| --- | --- |
| 登录页 | ![登录页](docs/screenshots/01-login.png) |
| 站点管理 | ![站点管理](docs/screenshots/02-sites.png) |
| 文件管理 | ![文件管理](docs/screenshots/03-files.png) |
| SSL 证书 · 签发与管理 | ![SSL 证书签发与管理](docs/screenshots/04-cert-issue.png) |
| SSL 证书 · 设置（DNS API 凭据） | ![DNS API 凭据配置](docs/screenshots/05-cert-settings.png) |
| 账户安全（2FA 开关） | ![账户安全](docs/screenshots/06-account.png) |
| 新站点默认起始页 | ![新站点默认起始页](docs/screenshots/07-default-page.png) |
| 运行用户/组与权限修复 | ![运行用户/组与权限修复](docs/screenshots/08-site-perms.png) |

### TOTP 动态验证码（2FA）使用说明

TOTP（Time-based One-Time Password，RFC 6238）是基于时间的一次性密码：由服务器保存的 Base32 密钥与当前时间经 HMAC-SHA1 算出 6 位数字，每 30 秒刷新，无需短信或邮件，断网也能生成。

- **手机验证器（推荐）**：2FA 开启时，登录后台「账户安全」页会直接显示二维码与 Base32 密钥（由离线 `qrcode.js` 生成，不依赖外部 CDN）。用 Google Authenticator、Microsoft Authenticator、1Password、Authy 等 App「添加账户」扫描二维码，或手工输入密钥（发行者 LightPanel，30 秒 / 6 位）。以后登录时填 App 上当前显示的 6 位数字即可
- **不装 App 的临时办法**：SSH 登录服务器执行 `sudo php /opt/lightpanel/bin/lp-totp.php`，打印当前 6 位动态码，立即复制到登录页（30 秒内有效）
- **容错**：服务端允许前后各 1 个时间步（±30 秒）clock skew，一个码实际可用约 90 秒；连续 5 次登录失败锁定来源 IP 1 小时
- **开关与密钥管理**：2FA 默认关闭，登录页自动隐藏动态码输入框；「账户安全」页右上角开关可直接开启/关闭（需输入当前管理员密码，开启后自动生成新密钥并显示二维码）。命令行可用 `--enable` / `--disable` / `--secret <KEY>` 管理；安装时加 `ENABLE_2FA=y` 可直接启用（`DISABLE_2FA=y` 仍兼容）

---

## 三、站点管理

### 新建站点

在「站点 → 新增站点」填写域名（如 `example.com`），可选「同时建库建用户」和「启用证书模板」。创建流程：

1. 建立 `/home/www/<域名>/{ssl,webroot,log}`（属主 `www:www`，`ssl` 700、其余 755），并在 `webroot/index.php` 放入默认起始页（展示站点域名、PHP 版本、LightPanel 特点、版权署名与下一步指引，已存在则不覆盖；模板见 `panel/templates/site-index.php`）
2. 生成独立 PHP-FPM pool：`/usr/local/php/etc/php-fpm.d/<域名点转下划线>.conf`，独立 socket `/tmp/php-fcgi-<域名点转下划线>.sock`，慢日志阈值 2s，`open_basedir` 限定在站点 `webroot/`
3. 生成 Nginx vhost：`/usr/local/nginx/conf/vhost/<域名>.conf`
4. 建库建用户并授权（库名/用户名由域名点、横线转下划线生成），创建成功后页面提示一次性数据库密码；之后可在「数据库」页随时查看和复制
5. `nginx -t` / `php-fpm -t` 校验通过后才 reload，失败自动回滚

勾选「启用证书模板」时，若该站点尚无 `/home/www/<域名>/ssl/fullchain.pem`，会直接提示先签发/导入证书，避免弹出 Nginx 原始错误。

**本机白名单**：除普通域名外，站点名允许 `localhost`、`127.0.0.1`、本机 `hostname` 与本机全部 IPv4（如 `192.168.8.250`），便于内网直接按 IP 建站测试；其他外网 IP 与证书签发/导入仍强制真实域名。面板使用独立公网端口，80 端口站点不会抢占面板入口；正常网站访问仍依赖 80 端口的 Host 匹配。

### 运行用户/组与目录权限修复

站点列表的「权限」按钮可设置该站点的 PHP-FPM 运行用户与用户组，并一键修复目录权限（类似 1Panel 的运行用户/组）：

- 用户/组可填系统用户名（如 `www`、`adminer`）或数字 UID/GID（如 `1000`），禁用 `root` / `0`；设置保存在 `state.json` 的 `run_user` / `run_group`，默认 `www:www`
- 保存时经 `lightpanel-ctl site-perms` 修复权限：`webroot/` 递归归属运行用户/组并补齐读写权限（保留原有可执行位），`ssl/` 保持 `www:www 700`（证书 `key.pem` 600、`fullchain.pem` 644），`log/` 与 `access.log`/`error.log` 保持 `www:www`，`slow.log` 归运行用户；随后更新 PHP-FPM pool 的 `user`/`group` 并 `php-fpm -t` 校验后 reload，失败自动回滚到原身份
- 典型用途：通过 SFTP/挂载以 UID 1000 上传框架程序时，把站点运行用户设为 `1000`，PHP 即可直接写入缓存与上传目录，无需手动 chown；「恢复 www:www」可一键还原

### 文件管理

「文件」标签内嵌单文件开源项目 **Tiny File Manager 2.6**（MIT，`vendor/tinyfilemanager.php`，SHA256 见 `vendor/README.md`）。安全边界：

- 经 `tools/filemanager.php` 以 `FM_EMBED` 模式引入，禁用其内置账号（`$use_auth=false`），只认 LightPanel 的入口头部 `X-LightPanel-Entry` 与已登录会话
- 根目录限定为 `/home/www`（面板 pool 的 `open_basedir` 已放行），排除 `panel` 目录；文件管理器不持有任何 root/sudo 权限

### 停用与启用

「停用」在 vhost 开头插入 `return 503;` 与 `# lightpanel:503` 标记，「启用」移除；均经 `nginx -t` 后 reload，不影响其他站点。

### 日志

点击「日志」查看访问日志（`/home/www/<域名>/log/access.log`），可切换错误日志（`error.log`）或一键清空这两个文件（经 root 白名单动作执行）。PHP 慢日志另存于 `/home/www/<域名>/log/slow.log`（阈值 2s），不受清空操作影响。

### 删除与恢复

- 默认**软删除**：先将 vhost、pool、站点目录打包到 `/home/wwwbackup/<域名>/<时间戳>.tar.gz`，再移除 vhost/pool，记录进入「回收站」，可一键恢复
- 勾选物理删除时，额外删除站点目录及关联数据库/用户（不可恢复，但上述备份包仍保留）
- 每次删除前均会先备份配置

---

## 四、数据库

- 建站时勾选「同时建库建用户」会自动创建数据库和用户，密码随机生成并存入 `/home/www/panel/data/db-credentials.json`（600）
- 「数据库」页展示面板托管的所有账号与密码，支持「复制账号」「复制密码」；「其他数据库」列出未托管的库
- 「重置数据库用户密码」要求 12-128 位且不含单引号与反斜杠，重置后保险库同步更新
- 面板通过 root 辅助脚本以本地 Unix Socket 连接数据库（`mysql --defaults-file=/etc/lightpanel/db.cnf`），凭据仅 root 可读，不对外暴露 3306
- 删除站点时若勾选物理删除，会同步 `DROP DATABASE` / `DROP USER` 并清理保险库记录

---

## 五、SSL 证书

证书由 acme.sh 签发（LNMP 2.4 位于 `/usr/local/acme.sh/acme.sh`，引导时按需安装），落盘到 `/home/www/<域名>/ssl/{key.pem,fullchain.pem}`（权限 600），签发或导入后自动把 vhost 切换为 SSL 模板（80 跳转 443、TLSv1.2/1.3、`listen 443 ssl; http2 on;`），并更新 `state.json` 的 `ssl=true`。acme.sh 自带定时任务续期并通过 `reloadcmd` 重载 Nginx。

「证书」页分为两个子页：

- **签发与管理**：ACME 账户与 TOKEN 配置、DNS API 自动签发、导入已有证书
- **设置**：DNS API 凭据配置

**ACME 账户与 TOKEN 配置**：设置注册邮箱、默认 CA（Let's Encrypt / ZeroSSL / Buypass）及 EAB KID / HMAC Key（需要 EAB 的 CA 填写）。密钥保存于 `/etc/lightpanel/acme.env`（600 root），仅显示「已配置/未配置」状态，不向前端回显。

两种证书方式：

1. **DNS API 自动签发（支持通配符及由公网 DNS API 托管的内网域名）**：
   - 先在「证书 → 设置 → DNS API 凭据配置」选择服务商、填入 API Key/Secret 并保存（经 root 白名单写入 `/etc/lightpanel/dns.env`，600 root，不向前端回显；页面显示已配置服务商，可随时覆盖更新）
   - 再回到「签发与管理」，在「DNS API 自动签发」填写域名（如 `example.com` 或 `*.example.com`）、服务商代号与 ACME 注册邮箱，点击「签发并安装」
   - 常见字段：

     | 服务商代号 | 需要的字段 |
     | --- | --- |
     | `ali`（阿里云） | `Ali_Key`、`Ali_Secret` |
     | `dp`（腾讯云 DNSPod） | `DP_Id`、`DP_Key` |
     | `cf`（Cloudflare） | `CF_Token`、`CF_Account_ID` |

   - 邮箱仅用于 ACME 账户注册与到期提醒，不是 API Key；服务商须能完成 DNS-01 验证
2. **导入已有证书**：直接粘贴私钥与证书链 PEM 内容安装，同样自动绑定到站点并切换 SSL 模板

先建站、后签发证书也能自动绑定：签发/导入成功后会同步更新站点 vhost 与状态。

---

## 六、WAF

基于 `ngx_lua_waf`（`/usr/local/nginx/conf/waf/`），全局注入在 `nginx.conf` 的 `http` 段（依赖 Nginx Lua 模块）。

- 「WAF → 全局开关」增删 `access_by_lua_file /usr/local/nginx/conf/waf/waf.lua;`，`nginx -t` 通过后 reload；失败自动回滚
- 「IP 白名单 / 黑名单」每行一个 IPv4 或 CIDR，写入 `config.lua` 的 `ipWhitelist` / `ipBlocklist`
- 规则目录 `/usr/local/nginx/conf/waf/wafconf/`；攻击日志目录以 `config.lua` 的 `logdir` 为准（默认 `/usr/local/nginx/logs/hack/`，安装时已创建 `/home/wwwlogs/hack/`）
- 上游 `ngx_lua_waf` 项目已长期未维护，生产环境建议自行维护规则或按需定制

---

## 七、服务与审计

- 「服务」标签根据系统检测**只显示当前在用的数据库服务**（`mysql` 或 `mariadb`，与 `nginx`、`php-fpm` 一起），不重复列出两套数据库；服务名与操作列之间用彩色圆形 LED 显示状态：绿色呼吸灯=运行中、红色=已停止、灰色=未知；操作为 `status/reload/restart/start/stop`，底层调用 `lnmp <服务> <操作>`，执行后自动刷新 LED
- 「审计」标签展示 `/home/www/panel/data/audit.log` 最近 100 条 JSONL 记录，包含时间、操作人、动作、对象、结果、IP、详情
- 所有特权动作由 root 拥有的 `/opt/lightpanel/bin/lightpanel-ctl` 执行，仅 `lpuser` 可通过 sudoers 白名单调用，参数与 stage 文件路径均做严格校验

---

## 八、关键文件与目录

| 路径 | 说明 |
| --- | --- |
| `/etc/lightpanel/panel.conf` | 面板配置（640 root:lpuser，shell 与 PHP 共用） |
| `/etc/lightpanel/admin.json` | 管理员用户名、密码哈希与 TOTP 密钥（660 root:lpuser） |
| `/etc/lightpanel/db.cnf` | 数据库 root 凭据（600 root） |
| `/etc/lightpanel/dns.env` | DNS API 凭据（600 root，面板「证书 → 设置」可 Web 配置） |
| `/etc/lightpanel/acme.env` | ACME 账户邮箱、默认 CA 与 EAB TOKEN（600 root） |
| `/etc/sudoers.d/lightpanel` | 仅允许 `lpuser` 调用白名单辅助脚本 |
| `/home/www/panel/` | 面板 Web 根目录（750 lpuser:www） |
| `/home/www/panel/data/state.json` | 站点/证书/软删除/锁定状态 |
| `/home/www/panel/data/audit.log` | 审计日志 |
| `/home/www/panel/data/db-credentials.json` | 数据库账号密码保险库（600） |
| `/opt/lightpanel/` | 面板程序、`bin/lightpanel-ctl`、`bin/lp-totp.php`、`backup.sh`、`uninstall.sh` |
| `/home/www/<域名>/` | 站点根目录：`ssl/`（`key.pem`、`fullchain.pem`，700）、`webroot/`（含默认 `index.php`）、`log/`（访问/错误/慢日志） |
| `/home/wwwlogs/` | 面板自身日志与 WAF 攻击日志 |
| `/home/wwwbackup/` | 软删除备份包、全量备份与卸载留档 |

---

## 九、备份与卸载

### 1. 备份脚本 `backup.sh`（以站点为基准）

```bash
sudo bash /opt/lightpanel/backup.sh                     # 全量：配置 + 所有站点
sudo bash /opt/lightpanel/backup.sh --site example.com  # 单站点
sudo bash /opt/lightpanel/backup.sh --db-only           # 仅数据库（卸载前）
sudo bash /opt/lightpanel/backup.sh --all --no-db       # 跳过数据库
sudo bash /opt/lightpanel/backup.sh --keep 7            # 仅保留最近 7 份全量备份
sudo bash /opt/lightpanel/backup.sh --list              # 列出已有备份
```

输出目录默认为 `/home/wwwbackup/full-<时间戳>/`（`--out` 可指定，权限 700），结构：

- `config/config.tar.gz`、`config/wafconf.tar.gz`：`/etc/lightpanel/*`（含 `dns.env`、`acme.env`、`db.cnf`、`admin.json`）、sudoers、`nginx.conf`、`php-fpm.conf`、面板 vhost/pool、`state.json`、`db-credentials.json`、WAF 与 acme.sh 账户配置
- `databases/<库名>.sql.gz`：`mysqldump --single-transaction --quick --routines --events --triggers` 全库备份，自动跳过 `mysql`/`information_schema`/`performance_schema`/`sys`
- `sites/<域名>/`：`webroot.tar.gz`（站点目录）、`certs/`（站点 `ssl/`、Nginx `ssl/<域名>` 与 vhost 引用的证书文件）、`vhost.conf`、`pool.conf`、`db.sql.gz`（state.json 中关联的库）
- `manifest.txt`（文件清单与大小）、`sha256sums.txt`（校验和）

### 2. 卸载脚本 `uninstall.sh`

```bash
sudo bash /opt/lightpanel/uninstall.sh
```

按提示执行：

1. 确认卸载（默认否；仅删面板自身 vhost、FPM pool、sudoers、`/etc/lightpanel`、`/opt/lightpanel`、`/home/www/panel`、`/tmp/lightpanel.sock`、面板日志）
2. **提示并支持直接备份数据库**：默认立即执行 `backup.sh --db-only`，备份到 `/home/wwwbackup/uninstall-<时间戳>/pre-uninstall-db`；选 `n` 则跳过并提示风险
3. **询问是否同时卸载 LNMP**（默认否）：选 `y` 时先安全暂存 `/usr/local/nginx/conf/ssl`、`conf/vhost`、`/usr/local/acme.sh`，再执行 LNMP 官方卸载脚本，完成后还原证书与站点配置

**关于 DNS API 凭据**：`/etc/lightpanel/dns.env` 属于面板配置，卸载时会随 `/etc/lightpanel` 一起删除，但卸载前会 `cp -p` 留档到 `/home/wwwbackup/uninstall-<时间戳>/config/dns.env`（目录 700 root，保留 600 权限）。重装不会自动恢复该留档，如需继续使用可手动拷回 `/etc/lightpanel/dns.env` 并确认 `600 root:root`。日常全量备份 `backup.sh --all` 同样包含 `dns.env`；仅重装程序（不卸载）不会覆盖已有凭据。

客户数据保护：`/home/www` 下所有站点 webroot、`/usr/local/nginx/conf/ssl`、`/usr/local/acme.sh`、`/home/wwwbackup` 与 `/home/wwwlogs` 客户日志均不删除。

非交互示例：`UNINSTALL_CONFIRM=y BACKUP_DB=y UNINSTALL_LNMP=n sudo bash /opt/lightpanel/uninstall.sh`。

---

## 十、常见问题排查

| 现象 | 排查方向 |
| --- | --- |
| 访问入口返回 403 | 检查是否带对自定义入口与专用端口（`http://<IP>:<port>/<entry>/`）；Nginx 反代头部 `X-LightPanel-Entry` 是否与 `panel.conf` 的 `entry` 一致；`/home/www/panel/index.php` 权限是否为 `lpuser:www 640` |
| 面板专用端口连不上 | 确认 `panel.conf` 的 `port` 与防火墙放行规则；`zz-lightpanel.conf` 应监听该端口；内部 `backend_port` 仅监听 `127.0.0.1`，不对外提供 |
| 新建站点报 502 | 查看 `/home/wwwlogs/lightpanel-backend.error.log` 与 PHP-FPM 日志；确认 `php.ini` 的 `disable_functions` 已放行 `proc_open`、已安装 `sudo` |
| 勾选 SSL 模板提示证书不存在 | 先在「证书」页签发或导入证书，签发/导入后会自动绑定到站点；或取消勾选「启用证书模板」 |
| 证书签发失败 | 确认「证书 → 设置 → DNS API 凭据配置」已保存对应服务商凭据且值正确；通配符域名需 `*.example.com` 格式；查看 `/home/wwwlogs/acme.sh.log` |
| WAF 开启后 Nginx 起不来 | 确认 Nginx 已编译 `lua-nginx-module`，`lua_package_path` 包含 `/usr/local/nginx/conf/waf/?.lua` 与 `/usr/local/nginx/lib/lua/?.lua`；配置备份在 `nginx.conf.lightpanel.waf.bak` |
| 忘记管理员用户名/密码 | 在服务器查看 `/etc/lightpanel/admin.json` 的 `username`；重置密码可执行 `php -r 'echo password_hash("新密码", PASSWORD_DEFAULT);'` 并替换 `password_hash`（保持 `root:lpuser 660`），或用 `php /opt/lightpanel/bin/lp-totp.php --user '新用户名'` 改用户名 |
| 用户名被提示禁用 | 用户名须 5-15 位字母/数字/`-`/`_`，且不能为 `root`、`admin`、`manager`（不区分大小写） |
| 2FA 动态码对不上 | 执行 `sudo php /opt/lightpanel/bin/lp-totp.php` 直接取当前码，或 `--disable` 关闭；检查服务器时间同步 |
| 登录失败被锁 | 5 次失败锁 IP 1 小时，等待解锁或删除 `/home/www/panel/data/state.json` 中的 `lockouts` 对应 IP 项 |
| 操作报错信息太笼统 | 点击 toast 上的「详细错误」展开完整 stderr，或查看 `/home/www/panel/data/audit.log` 的 `detail` 字段 |

---

## 十一、版权与署名

本项目采用「MIT + 署名链」许可（详见 `LICENSE`）：所有人都可以自由使用、修改和再分发，但对外分发修改版时须保留 `AUTHORS` 与源文件头部的全部前序作者署名，并在末尾追加自己的署名——基于原版修改要保留原作者，基于他人的修改版继续修改要保留所有前序作者。Web 界面页脚会自动读取 `AUTHORS` 展示完整署名链。

当前署名链：`thriken <thriken@vip.qq.com> (https://github.com/thriken)` — 原始作者，2026。
