# LightPanel 开发文档

LightPanel 是面向 **LNMP 2.4** 的轻量级 Web 管理层：以 LNMP 官方安装/卸载脚本和服务控制为底座，站点、数据库、证书、SSL/WAF、备份与状态由面板自管。程序安装到 `/opt/lightpanel`（仿 1Panel 目录约定），面板 Web 根目录为 `/home/www/panel`，运行在独立的 `lpuser` 用户、独立 PHP-FPM pool 与专用公网端口上，80 端口完全留给业务站点。

## 一、与 LNMP 官方脚本的边界

| 类别 | 是否使用 LNMP 官方脚本 | 说明 |
| --- | --- | --- |
| 环境安装 | 用 | `install/install-lnmp.sh` 下载 LNMP 2.4 Slim 包并校验 SHA256，写入定制 `lnmp.conf`（`Enable_Nginx_Lua=y`、`Default_Website_Dir=/home/www`）后执行官方 `./install.sh lnmp`，不魔改官方脚本；已有合规 LNMP 时直接复用 |
| 环境卸载 | 用 | `uninstall.sh` 在用户确认后调用官方 `./uninstall.sh`，执行前后暂存/还原 `ssl/`、`vhost/`、`acme.sh`，保护客户 webroot 与证书 |
| 服务控制 | 用 | `lnmp nginx/php-fpm/mysql/mariadb <start\|stop\|restart\|reload\|status>`（无 `lnmp` 时回落 `systemctl`），以及 acme.sh 的 `reloadcmd` |
| 证书引擎 | 用 | `acme.sh` 由 LNMP 2.4 按需安装在 `/usr/local/acme.sh`；面板引导检测到缺失时以 LNMP 官方源补装，不重复 `curl https://get.acme.sh \| sh` |
| 站点/数据库/证书管理 | 不用 | 不使用 `lnmp vhost add/del/list`、`lnmp ssl add`、`lnmp database`、`lnmp ftp add`；改由 PHP 模板化生成 vhost/pool，经 `lightpanel-ctl` 白名单动作落盘，状态记入 `state.json` |

**权威状态**：`/home/www/panel/data/state.json`。不要直接用 `lnmp vhost del` 等命令修改站点，否则会与面板状态不一致。

## 二、核心特点与安全措施

- **专用公网端口 + 双层入口校验**：安装时 `LP_PORT` 自定义或随机（10000-65535），另分配随机内部后端端口（仅监听 `127.0.0.1`）；公网 vhost 注入 `X-LightPanel-Entry` 头部做二次校验，80 端口完全交给业务站点，因此创建与面板同 IP 的站点也不会顶掉面板
- **root 操作白名单化**：PHP 以独立用户 `lpuser` 运行，仅能通过 sudoers 允许的固定动作调用 `/opt/lightpanel/bin/lightpanel-ctl`；所有文件内容先由 PHP 写入 stage 目录，由 root 辅助脚本校验后落盘，不开放任意 shell
- **每站隔离**：独立 Nginx vhost、独立 PHP-FPM pool 与 Unix socket、`open_basedir` 限定 `webroot`、上传目录禁 PHP、隐藏文件拒绝访问、慢日志 2s；新站自动放入带项目特点与版权署名的默认起始页（显示站点域名、PHP 版本、隔离特性与后续指引），支持按站点设置 PHP-FPM 运行用户/组并一键修复目录权限
- **安全变更**：配置写入前执行 `nginx -t` / `php-fpm -t`，失败自动回滚；站点软删除 + 回收站 + 物理删除；所有 API 操作写入审计日志
- **认证与会话**：管理员用户名 + bcrypt 密码 + 默认关闭的 TOTP 2FA，5 次失败锁 IP 1 小时，会话 8 小时，所有写操作需 CSRF；登录页与控制台均支持明暗主题
- **开箱能力**：acme.sh DNS API 一键签发（含通配符）、证书导入并自动绑定站点、Tiny File Manager 文件管理、ngx_lua_waf WAF 与 IP 黑白名单、数据库账号密码保险库、全量/单站点/仅数据库备份与安全卸载

**界面预览**：[登录页](docs/screenshots/01-login.png) · [站点管理](docs/screenshots/02-sites.png) · [文件管理](docs/screenshots/03-files.png) · [证书签发与管理](docs/screenshots/04-cert-issue.png) · [DNS API 凭据配置](docs/screenshots/05-cert-settings.png) · [账户安全](docs/screenshots/06-account.png) · [新站点默认起始页](docs/screenshots/07-default-page.png) · [运行用户/组与权限修复](docs/screenshots/08-site-perms.png)（详见 `how-to.md`）。

## 三、安装与环境

### 3.1 环境要求

- LNMP 2.4（Nginx 1.30.x 且编译 `lua-nginx-module`，PHP >= 8.2，扩展 `mysqli`、`pdo_mysql`、`curl`、`gd`、`openssl`，MySQL 8.4 LTS 或 MariaDB 10.11+）
- `bash`、`awk`、`sed`、`coreutils`、`sudo`、`wget`、`sha256sum`、`git`（克隆 `ngx_lua_waf` 时使用）
- 面板引导会自动移除 `php.ini` 中的 `proc_open` 禁用并按需安装 `sudo`；业务站点 pool 仍单独禁用 `proc_open` 等危险函数

### 3.2 一键部署

```bash
sudo bash install.sh --check-only   # 仅检测环境（0=可复用 / 10=已有但不合规 / 20=未安装）
sudo bash install.sh                # 交互：校验数据库 root 密码 → 设置端口/入口/管理员用户名与密码
sudo DB_ROOT_PASSWORD='<root密码>' LP_PORT='28888' LP_ENTRY='mypanel' \
     LP_USER='myuser' LP_PASS='<12位以上密码>' bash install.sh
```

| 参数 | 说明 |
| --- | --- |
| `DB_ROOT_PASSWORD` | 数据库 root 密码；输入或传入后立即通过 socket 校验，错误可重输（非交互直接中止） |
| `LP_PORT` | 面板专用公网端口，10000-65535；交互可自定义，留空随机 |
| `LP_ENTRY` | 入口路径，3-32 位字母/数字/`-`/`_`，默认 `panel` |
| `LP_USER` | 管理员用户名，5-15 位字母/数字/`-`/`_`，禁用 `root`/`admin`/`manager`（不区分大小写）；留空随机 |
| `LP_PASS` | 管理员密码，12-128 位且不含单引号/反斜杠；留空随机 |
| `ENABLE_2FA=y` | 启用 TOTP 2FA（**默认关闭**，交互安装时询问） |
| `DISABLE_2FA=y` | 显式关闭 2FA，兼容旧脚本 |
| `LNMP_AUTO=y DB_SELECT=n PHP_SELECT=n` | 仅未安装 LNMP 时用于无人值守安装，序号以官方菜单为准 |
| `REINSTALL_PANEL=y` | 已有 `/etc/lightpanel/panel.conf` 时强制重新引导 |

安装结束打印访问地址 `http://<服务器IP>:<专用端口>/<入口>/`、管理员用户名与密码、2FA 状态（若开启则打印密钥与 `otpauth://` 链接）、专用端口与内部后端端口。

### 3.3 部署后目录

| 路径 | 权限/属主 | 用途 |
| --- | --- | --- |
| `/opt/lightpanel` | root | 程序代码、`bin/lightpanel-ctl`、`bin/lp-totp.php`、`backup.sh`、`uninstall.sh` |
| `/etc/lightpanel/panel.conf` | 640 root:lpuser | shell 与 PHP 共用的扁平配置 |
| `/etc/lightpanel/admin.json` | 660 root:lpuser | 管理员用户名、密码哈希、TOTP 密钥 |
| `/etc/lightpanel/db.cnf` | 600 root | 数据库 root 凭据（仅 root 辅助脚本使用） |
| `/etc/lightpanel/dns.env` | 600 root | DNS API 凭据（Web 配置，不向前端回显） |
| `/etc/lightpanel/acme.env` | 600 root | ACME 账户邮箱、默认 CA 与 EAB TOKEN |
| `/etc/sudoers.d/lightpanel` | 440 root | 仅允许 `lpuser` 调用白名单辅助脚本 |
| `/home/www/panel` | 750 lpuser:www | 面板 Web 根目录（Nginx 可读、FPM 可写） |
| `/home/www/panel/data/` | 700 lpuser | `state.json`、`audit.log`、`db-credentials.json`、`stage/` |
| `/home/www/<域名>/` | www:www | `ssl/`（700）、`webroot/`（755）、`log/`（755） |
| `/home/wwwlogs/` | — | 面板自身日志与 WAF 攻击日志 |
| `/home/wwwbackup/` | 700 root | 软删除备份包、全量备份与卸载留档 |

## 四、项目结构与数据流

```text
install.sh                     统一入口（转发 install/setup.sh）
install/
  setup.sh                     环境检测 → 复用或安装 LNMP → 校验数据库密码 → bootstrap.sh
  detect-env.sh                LNMP/PHP/扩展/Lua/数据库检测（--json，退出码 0/10/20）
  install-lnmp.sh              下载 LNMP 2.4 Slim，SHA256 校验，执行官方 install.sh
  prepare-env.sh               幂等补齐 ngx_lua_waf、站点/备份目录与 php-fpm.d include
  lnmp.conf                    LNMP 2.4 定制配置
  bootstrap.sh                 部署 /opt/lightpanel、端口/入口/凭据、FPM pool、sudoers、acme.sh
bin/
  lightpanel-ctl               root 特权白名单辅助脚本
  lp-totp.php                  root 命令行 2FA/用户名管理工具
panel/
  src/                         PHP 核心类
  public/index.php             入口、API 路由、登录页与控制台
  public/tools/filemanager.php Tiny File Manager 安全 wrapper
  assets/                      前端 app.js、style.css 与离线 qrcode.js
  templates/site-index.php     新站点默认首页
vendor/tinyfilemanager.php     单文件 MIT 文件管理器（SHA256 见 vendor/README.md）
backup.sh / uninstall.sh       备份与安全卸载
tests/                         PHP 单元/冒烟测试、Shell 测试
```

PHP 核心类职责：

| 类 | 职责 |
| --- | --- |
| `Config` / `State` | 读取 `panel.conf`；文件锁（`flock`）原子读写 `state.json` 与凭据保险库 |
| `Validator` | 域名、证书通配符域名、本机站点白名单、数据库名/用户名、密码、用户名、IP/CIDR、stage 名与 SQL 转义 |
| `Auth` / `Audit` | 登录、失败锁 IP、CSRF、RFC 6238 TOTP、bcrypt 凭据读写；JSONL 审计日志 |
| `Runner` | 以数组参数调用 `/usr/bin/sudo -n <sudo_helper>`，不经 shell 解析；写入 stage 文件 |
| `Templates` | 生成站点 Nginx vhost 与 PHP-FPM pool 配置 |
| `Nginx` / `PhpFpm` | 调用白名单动作写/删/停用 vhost 与 pool |
| `SiteService` | 建站、软删除/恢复、物理删除、启停、日志查看与清空 |
| `Database` | 建库建用户、重置密码、删库、读取账号密码保险库 |
| `CertService` | DNS API 凭据保存与状态、ACME 账户、DNS-01/通配符签发、证书导入与自动绑定 |
| `WafService` / `ServiceCtl` | WAF 开关与 IP 名单；服务状态与启停重载 |

**调用链**：浏览器 → `index.php?api=1`（入口头 + 会话 + CSRF）→ 服务类校验与组装 → `Runner::stage()` 写入 `/home/www/panel/data/stage/` → `sudo -n lightpanel-ctl <action>` → 校验并提交给 Nginx/PHP-FPM/MySQL/acme.sh → 成功返回 `ok/data`，异常返回简短 `error` 与可展开的完整 `detail`。

## 五、模块实现要点

### 5.1 站点与本机白名单

- 目录布局 `/home/www/<域名>/{ssl,webroot,log}`；`ssl` 700 存 `key.pem`/`fullchain.pem`，`webroot` 含默认 `index.php`，`log` 存 `access.log`/`error.log`/`slow.log`
- 站点运行用户/组可在「权限」中设置为系统用户名或数字 UID/GID（默认 `www:www`，禁用 root），`SiteService::setRunIdentity()` 经 `lightpanel-ctl site-perms` 修复 `webroot/` 归属与权限、同步 `Templates::pool()` 的 `user`/`group` 并校验 reload，失败自动回滚；`ssl/` 与 access/error 日志仍由 `www` 持有，slow.log 归运行用户
- `Validator::siteHost()` 允许普通域名及本机白名单：`localhost`、`127.0.0.1`、本机 `hostname`、从 `/proc/net/fib_trie` 读取的本机全部 IPv4；证书签发与导入仍强制 `Validator::domain()`（证书域名签发额外允许 `*.` 通配符）
- 勾选「启用证书模板」但证书文件不存在时，建站前置拦截并给出友好提示，避免 Nginx 原始报错
- 日志属主 `www`，清空日志经 `clear-logs` 白名单动作执行；启停通过 vhost `# lightpanel:503` + `return 503;` 实现
- 软删除先打包 vhost/pool/站点目录到 `/home/wwwbackup/<域名>/<时间戳>.tar.gz`，再移除 vhost/pool；物理删除额外删除站点目录与关联数据库

### 5.2 数据库与凭据

- 建库/建用户/授权通过 `mysql --defaults-file=/etc/lightpanel/db.cnf` 经本地 socket 执行，SQL 全部经白名单校验与转义
- 账号密码写入 `/home/www/panel/data/db-credentials.json`（600），「数据库」页展示并支持一键复制账号/密码，重置密码同步更新，物理删站时清除记录；`backup.sh` 与卸载留档均包含该文件

### 5.3 证书

- `acme.sh` 在引导时按需安装（LNMP 官方源），路径写入 `panel.conf` 的 `acme_sh`
- 「证书」页分为「签发与管理」与「设置」两个子页；DNS API 凭据配置位于「设置」子页，支持 `ali`/`dp`/`cf`，经 `dns-save` 写入 `/etc/lightpanel/dns.env`（600 root），`dns-status` 仅回显已配置服务商名
- DNS-01 签发支持 `*.example.com` 通配符；签发成功后 `cert_install_from_acme()` 安装到站点 `ssl/` 并自动把 vhost 切换为 SSL 模板（80 跳转 443、TLSv1.2/1.3、`listen 443 ssl; http2 on;`），同步更新 `state.json` 的 `ssl=true`
- ACME 账户邮箱、默认 CA 与 EAB KID/HMAC Key 保存于 `/etc/lightpanel/acme.env`，签发时自动附带；手动导入证书同样自动绑定站点

### 5.4 文件管理

`vendor/tinyfilemanager.php`（2.6，MIT）由 `panel/public/tools/filemanager.php` 以 `FM_EMBED` 模式引入：禁用内置账号（`$use_auth=false`），仅认 `X-LightPanel-Entry` 与已登录会话；通过 `FM_ROOT_PATH` 固定根目录为 `site_root`、`FM_EXCLUDE_ITEMS` 排除 `panel`、`FM_DOC_VIEWER=false`；反代头部还原公网 Host 与入口前缀。

### 5.5 WAF

`install/prepare-env.sh` 克隆 `ngx_lua_waf` 到 `/usr/local/nginx/conf/waf` 并在 `nginx.conf` 的 `http` 段注入 `lua_package_path`、`lua_shared_dict limit 10m;`、`init_by_lua_file`（均带回滚）。「WAF」页全局增删 `access_by_lua_file`，并编辑 `config.lua` 的 `ipWhitelist`/`ipBlocklist`；规则改动均先 `nginx -t` 再 reload。上游项目已长期未维护，生产环境建议自行维护规则。

### 5.6 备份与卸载

- `backup.sh` 支持 `--all`、`--site <域名>`、`--db-only`、`--no-db`、`--out`、`--keep`、`--list`，输出 `config/`、`databases/`、`sites/<域名>/`、`manifest.txt`、`sha256sums.txt`
- `uninstall.sh` 先提示并支持立即备份数据库，再询问是否同时卸载 LNMP；卸载时把 `/etc/lightpanel/*` 留档到 `/home/wwwbackup/uninstall-<时间戳>/config/`（含 `dns.env`），随后删除 `/etc/lightpanel`、`/opt/lightpanel`、`/home/www/panel` 等面板自身文件；选「同时卸载 LNMP」时先暂存并还原 `/usr/local/nginx/conf/ssl`、`conf/vhost`、`/usr/local/acme.sh`，绝不删除客户 webroot 与证书

## 六、验证与测试

```bash
node --check panel/assets/app.js
for f in panel/src/*.php panel/public/index.php panel/public/tools/filemanager.php bin/lp-totp.php tests/*.php; do php -l "$f"; done
for f in *.sh install/*.sh bin/lightpanel-ctl tests/*.sh; do bash -n "$f"; done
php tests/run.php       # PHP 单元与静态断言（59 passed）
php tests/smoke.php     # 登录页渲染与入口头部门禁
bash tests/detect.sh    # 环境检测分支（5 passed）
sudo bash tests/backup.sh  # 备份/卸载隔离测试（需 root，使用 mock mysql）
```

第三方依赖的来源、许可与 SHA256 记录见 `vendor/README.md`；日常安装、操作与排障见 `how-to.md`。

## 七、版权与署名链

本项目采用「MIT + 署名链」许可（`LICENSE`，`SPDX-License-Identifier: LicenseRef-LightPanel-Attribution-Chain`）：允许任何人自由使用、修改与再分发；但再分发时必须完整保留 `AUTHORS` 与各源文件头部的全部前序作者署名，并在末尾追加自己的署名。基于他人衍生版本继续修改并分发的，需同时保留所有前序作者，使署名链逐级累积。Web 界面页脚会自动读取 `AUTHORS` 展示完整署名链。

当前署名链：`thriken <thriken@vip.qq.com> (https://github.com/thriken)` — 原始作者，2026。
