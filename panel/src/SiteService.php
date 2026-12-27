<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class SiteService
{
    public function __construct(
        private Config $config,
        private State $state,
        private Runner $runner,
        private Nginx $nginx,
        private PhpFpm $fpm,
        private Database $db,
    ) {
    }

    /** @return array{domain:string,db:string,db_user:string,db_pass:?string} */
    public function add(string $domain, bool $withDb = true, bool $ssl = false, ?string $dbPass = null): array
    {
        $domain = Validator::siteHost($domain);
        $state = $this->state->read();
        if (isset($state['sites'][$domain])) {
            throw new \InvalidArgumentException('站点已存在');
        }
        if ($ssl) {
            $cert = $this->config->get('site_root', '/home/www') . '/' . $domain . '/ssl/fullchain.pem';
            if (!is_file($cert)) {
                throw new \InvalidArgumentException('该站点尚未签发或导入 SSL 证书，无法启用证书模板；请先在「证书」页完成签发/导入，或取消勾选「启用证书模板」');
            }
        }
        $db = $this->dbName($domain);
        $dbPass = $dbPass !== null ? Validator::password($dbPass) : self::randomPassword();

        $this->runner->ctlOrFail('mkdir-site', [$domain]);
        $this->fpm->apply($domain, Templates::pool($domain, $this->config));
        $this->nginx->apply($domain, Templates::vhost($domain, $this->config, $ssl));
        if ($withDb) {
            $this->db->create($db, $db, $dbPass);
        }

        $this->state->modify(static function (array $s) use ($domain, $db, $withDb, $ssl): array {
            $s['sites'][$domain] = [
                'domain'   => $domain,
                'enabled'  => true,
                'ssl'      => $ssl,
                'db'       => $withDb ? $db : null,
                'db_user'  => $withDb ? $db : null,
                'created'  => date('c'),
            ];
            return $s;
        });

        return ['domain' => $domain, 'db' => $withDb ? $db : '', 'db_user' => $withDb ? $db : '', 'db_pass' => $withDb ? $dbPass : null];
    }

    /** 软删除：先备份 vhost/pool/站点目录，再下线；purge=true 时物理删除 */
    public function delete(string $domain, bool $purge = false): void
    {
        $domain = Validator::siteHost($domain);
        $state = $this->state->read();
        if (!isset($state['sites'][$domain])) {
            throw new \InvalidArgumentException('站点不存在');
        }
        $site = $state['sites'][$domain];
        $this->nginx->backup($domain);
        $this->nginx->remove($domain);
        $this->fpm->remove($domain);

        if ($purge) {
            if (!empty($site['db'])) {
                $this->db->drop((string) $site['db'], (string) ($site['db_user'] ?? $site['db']));
            }
            $this->runner->ctlOrFail('remove-site-dir', [$domain]);
        }

        $this->state->modify(static function (array $s) use ($domain, $site, $purge): array {
            unset($s['sites'][$domain], $s['certs'][$domain]);
            if (!$purge) {
                $s['deleted'][$domain] = $site + ['deleted_at' => date('c')];
            }
            return $s;
        });
    }

    /** 恢复软删除站点 */
    public function restore(string $domain): void
    {
        $domain = Validator::siteHost($domain);
        $state = $this->state->read();
        if (!isset($state['deleted'][$domain])) {
            throw new \InvalidArgumentException('未找到软删除记录');
        }
        $site = $state['deleted'][$domain];
        $this->runner->ctlOrFail('mkdir-site', [$domain]);
        $this->fpm->apply($domain, Templates::pool($domain, $this->config));
        $this->nginx->apply($domain, Templates::vhost($domain, $this->config, (bool) ($site['ssl'] ?? false)));
        $this->state->modify(static function (array $s) use ($domain, $site): array {
            unset($s['deleted'][$domain]);
            $s['sites'][$domain] = $site;
            return $s;
        });
    }

    public function toggle(string $domain, bool $up): void
    {
        $domain = Validator::siteHost($domain);
        $this->nginx->toggle($domain, $up);
        $this->state->modify(static function (array $s) use ($domain, $up): array {
            if (isset($s['sites'][$domain])) {
                $s['sites'][$domain]['enabled'] = $up;
            }
            return $s;
        });
    }

    public function logs(string $domain, string $type, int $lines = 100): string
    {
        $domain = Validator::siteHost($domain);
        $file = $this->config->get('site_root', '/home/www') . '/' . $domain
            . '/log/' . ($type === 'error' ? 'error.log' : 'access.log');
        if (!is_file($file)) {
            return '';
        }
        $fp = fopen($file, 'rb');
        if ($fp === false) {
            return '';
        }
        $size = filesize($file) ?: 0;
        $offset = max(0, $size - 65536);
        fseek($fp, $offset);
        $content = (string) stream_get_contents($fp);
        fclose($fp);
        $rows = preg_split('/\R/', trim($content)) ?: [];
        return implode("\n", array_slice($rows, -min(max($lines, 1), 500)));
    }

    public function clearLogs(string $domain): void
    {
        // 日志文件属主 www，面板 lpuser 无写权限，经白名单辅助脚本清空
        $this->runner->ctlOrFail('clear-logs', [Validator::siteHost($domain)]);
    }

    private function dbName(string $domain): string
    {
        return substr(str_replace(['.', '-'], '_', $domain), 0, 60);
    }

    public static function randomPassword(): string
    {
        return bin2hex(random_bytes(12)) . 'Aa9!';
    }
}
