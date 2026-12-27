<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class PhpFpm
{
    public function __construct(private Config $config, private Runner $runner)
    {
    }

    public function apply(string $domain, string $content): void
    {
        $domain = Validator::siteHost($domain);
        $pool = str_replace('.', '_', $domain);
        $name = $this->runner->stage('pool_' . $pool . '_' . bin2hex(random_bytes(3)), $content);
        $this->runner->ctlOrFail('write-pool', [$pool, $name]);
    }

    public function remove(string $domain): void
    {
        $pool = str_replace('.', '_', Validator::siteHost($domain));
        $this->runner->ctlOrFail('remove-pool', [$pool]);
    }
}
