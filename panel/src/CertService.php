<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class CertService
{
    public function __construct(
        private Config $config,
        private State $state,
        private Runner $runner,
        private Nginx $nginx,
    ) {
    }

    public function status(string $domain): array
    {
        $domain = Validator::domain($domain);
        $cert = $this->certPath($domain);
        if (!is_file($cert)) {
            return ['domain' => $domain, 'installed' => false, 'days_left' => 0];
        }
        $info = @openssl_x509_parse((string) file_get_contents($cert));
        $expire = (int) ($info['validTo_time_t'] ?? 0);
        $days = (int) ceil(($expire - time()) / 86400);
        return [
            'domain'    => $domain,
            'installed' => true,
            'issuer'    => (string) ($info['issuer']['CN'] ?? ''),
            'expires'   => date('Y-m-d', $expire),
            'days_left' => $days,
            'expiring'  => $days <= 30,
        ];
    }

    /** DNS API 一键签发并安装；需在 /etc/lightpanel/dns.env 配置对应服务商凭据，支持 *.example.com */
    public function issue(string $domain, string $provider, string $email): string
    {
        $domain = Validator::certDomain($domain);
        if (!preg_match('/^[a-z0-9_]{2,24}$/', $provider)) {
            throw new \InvalidArgumentException('非法 DNS 服务商');
        }
        Validator::email($email);
        $out = $this->runner->ctlOrFail('cert-issue', [$domain, $provider, $email]);
        $this->markIssued($domain, 'dns_' . $provider);
        return $out;
    }

    /** @return array{email:string,server:string,eab:string,acme_sh:string} ACME 账户非敏感状态 */
    public function acmeStatus(): array
    {
        $out = $this->runner->ctl('acme-status');
        if ($out['code'] !== 0) {
            return ['email' => '', 'server' => '', 'eab' => 'no', 'acme_sh' => ''];
        }
        $data = json_decode(trim($out['out']), true);
        return is_array($data) ? $data : ['email' => '', 'server' => '', 'eab' => 'no', 'acme_sh' => ''];
    }

    /** 保存 ACME 账户邮箱、默认 CA 与 EAB TOKEN（密钥不回显） */
    public function saveAcmeAccount(string $email, string $server, string $eabKid = '', string $eabHmac = ''): string
    {
        Validator::email($email);
        if (!preg_match('/^[a-z0-9.-]{3,40}$/', $server)) {
            throw new \InvalidArgumentException('非法 CA 服务名');
        }
        $kid = $this->runner->stage('acme_kid_' . bin2hex(random_bytes(3)), $eabKid);
        $hmac = $this->runner->stage('acme_hmac_' . bin2hex(random_bytes(3)), $eabHmac);
        return $this->runner->ctlOrFail('acme-account', [$email, $server, $kid, $hmac]);
    }

    private const DNS_FIELDS = [
        'ali' => ['Ali_Key', 'Ali_Secret'],
        'dp'  => ['DP_Id', 'DP_Key'],
        'cf'  => ['CF_Token', 'CF_Account_ID'],
    ];

    /** 通过 Web 端保存 DNS API 凭据（root 600 文件，不向前端回显密钥） */
    public function saveDnsCredentials(string $provider, array $fields): string
    {
        $provider = strtolower(trim($provider));
        if (!isset(self::DNS_FIELDS[$provider])) {
            throw new \InvalidArgumentException('不支持的 DNS 服务商');
        }
        $lines = [];
        foreach (self::DNS_FIELDS[$provider] as $key) {
            $v = trim((string) ($fields[$key] ?? ''));
            if ($v === '' || !preg_match('/^[A-Za-z0-9._~+\/=-]+$/', $v)) {
                throw new \InvalidArgumentException("{$key} 不能为空或含非法字符");
            }
            $lines[] = $key . '=' . $v;
        }
        $stage = $this->runner->stage('dns_' . $provider . '_' . bin2hex(random_bytes(3)), implode("\n", $lines) . "\n");
        return trim($this->runner->ctlOrFail('dns-save', [$stage]));
    }

    /** @return string[] 已配置凭据的 DNS 服务商（不含密钥本身） */
    public function dnsProviders(): array
    {
        $out = $this->runner->ctl('dns-status');
        if ($out['code'] !== 0) {
            return [];
        }
        return array_values(array_filter(array_map('trim', preg_split('/\R+|,+/', trim($out['out'])) ?: [])));
    }

    private function markIssued(string $domain, string $method): void
    {
        $this->nginx->apply($domain, Templates::vhost($domain, $this->config, true));
        $this->state->modify(static function (array $s) use ($domain, $method): array {
            $s['certs'][$domain] = ['method' => $method, 'issued_at' => date('c')];
            if (isset($s['sites'][$domain])) {
                $s['sites'][$domain]['ssl'] = true;
            }
            return $s;
        });
    }

    public function install(string $domain, string $keyPem, string $chainPem): void
    {
        $domain = Validator::domain($domain);
        $key = $this->runner->stage('cert_key_' . bin2hex(random_bytes(3)), $keyPem);
        $chain = $this->runner->stage('cert_chain_' . bin2hex(random_bytes(3)), $chainPem);
        $this->runner->ctlOrFail('cert-install', [$domain, $key, $chain]);
        $this->nginx->apply($domain, Templates::vhost($domain, $this->config, true));
        $this->state->modify(static function (array $s) use ($domain): array {
            $s['certs'][$domain] = ['provider' => 'manual', 'issued_at' => date('c')];
            if (isset($s['sites'][$domain])) {
                $s['sites'][$domain]['ssl'] = true;
            }
            return $s;
        });
    }

    private function certPath(string $domain): string
    {
        return $this->config->get('site_root', '/home/www') . '/' . $domain . '/ssl/fullchain.pem';
    }
}
