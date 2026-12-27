<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class Nginx
{
    public function __construct(private Config $config, private Runner $runner)
    {
    }

    public function apply(string $domain, string $content): void
    {
        $domain = Validator::siteHost($domain);
        $name = $this->runner->stage('vhost_' . str_replace('.', '_', $domain) . '_' . bin2hex(random_bytes(3)), $content);
        $this->runner->ctlOrFail('write-vhost', [$domain, $name]);
    }

    public function remove(string $domain): void
    {
        $this->runner->ctlOrFail('remove-vhost', [Validator::siteHost($domain)]);
    }

    public function toggle(string $domain, bool $up): void
    {
        $this->runner->ctlOrFail('site-toggle', [Validator::siteHost($domain), $up ? 'up' : 'down']);
    }

    public function backup(string $domain): void
    {
        $this->runner->ctlOrFail('backup-site', [Validator::siteHost($domain)]);
    }
}
