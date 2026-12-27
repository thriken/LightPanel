<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class WafService
{
    public function __construct(private Config $config, private State $state, private Runner $runner)
    {
    }

    public function enabled(): bool
    {
        return (bool) ($this->state->read()['waf'] ?? false);
    }

    public function toggle(bool $on): void
    {
        $this->runner->ctlOrFail('waf-toggle', [$on ? 'on' : 'off']);
        $this->state->modify(static function (array $s) use ($on): array {
            $s['waf'] = $on;
            return $s;
        });
    }

    /** @param string[] $entries IP 或 CIDR */
    public function setIpList(string $kind, array $entries): void
    {
        if ($kind !== 'whitelist' && $kind !== 'blacklist') {
            throw new \InvalidArgumentException('非法名单类型');
        }
        $lines = [];
        foreach ($entries as $ip) {
            $ip = trim((string) $ip);
            if ($ip === '' || $ip[0] === '#') {
                continue;
            }
            if (!self::validIpCidr($ip)) {
                throw new \InvalidArgumentException('非法 IP/CIDR: ' . $ip);
            }
            $lines[] = $ip;
        }
        $stage = $this->runner->stage('waf_iplist_' . $kind . '_' . bin2hex(random_bytes(3)), implode("\n", $lines) . "\n");
        $this->runner->ctlOrFail('waf-iplist', [$kind, $stage]);
    }

    public static function validIpCidr(string $v): bool
    {
        $parts = explode('/', $v, 2);
        if (count($parts) === 2 && (!ctype_digit($parts[1]) || (int) $parts[1] > 32)) {
            return false;
        }
        return filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }
}
