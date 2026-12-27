<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class ServiceCtl
{
    private const BASE_SERVICES = ['nginx', 'php-fpm'];
    private const OPS = ['start', 'stop', 'restart', 'reload', 'status'];

    public function __construct(private Config $config, private Runner $runner)
    {
    }

    /** 只显示系统实际使用的数据库服务，不同时列 mysql 与 mariadb */
    public function allowedServices(): array
    {
        $db = $this->config->get('db_service', 'mysql');
        $list = self::BASE_SERVICES;
        if ($db !== '' && !in_array($db, $list, true)) {
            $list[] = $db;
        }
        return $list;
    }

    public function run(string $service, string $op): string
    {
        if (!in_array($service, $this->allowedServices(), true) || !in_array($op, self::OPS, true)) {
            throw new \InvalidArgumentException('非法服务或操作');
        }
        return $this->runner->ctlOrFail('service', [$service, $op]);
    }

    /** @return array<int,array{name:string,state:string,raw:string}> */
    public function statusAll(): array
    {
        $out = [];
        foreach ($this->allowedServices() as $name) {
            $res = $this->runner->ctl('service', [$name, 'status']);
            $raw = trim($res['out'] . "\n" . $res['err']);
            $state = 'unknown';
            if (preg_match('/is running|active \(running\)|\brunning\b/i', $raw)) {
                $state = 'running';
            } elseif (preg_match('/is not running|inactive|failed|not running/i', $raw)) {
                $state = 'stopped';
            }
            $out[] = ['name' => $name, 'state' => $state, 'raw' => $raw];
        }
        return $out;
    }
}
