<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class Config
{
    private array $values;

    public function __construct(string $path = CONF_PATH)
    {
        $values = is_file($path) ? parse_ini_file($path, false, INI_SCANNER_RAW) : false;
        if ($values === false) {
            $values = [];
        }
        $this->values = array_map(static fn ($v) => is_string($v) ? trim($v, "'\"") : $v, $values);
    }

    public function get(string $key, string $default = ''): string
    {
        return (string) ($this->values[$key] ?? $default);
    }

    public function int(string $key, int $default = 0): int
    {
        return (int) ($this->values[$key] ?? $default);
    }

    public function all(): array
    {
        return $this->values;
    }
}
