<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class Audit
{
    public function __construct(private string $logPath)
    {
    }

    public function log(string $actor, string $action, string $target, bool $ok, string $detail = ''): void
    {
        $dir = dirname($this->logPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $line = json_encode([
            'time'   => date('c'),
            'actor'  => $actor,
            'action' => $action,
            'target' => $target,
            'ok'     => $ok,
            'ip'     => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            'detail' => function_exists('mb_substr') ? mb_substr($detail, 0, 500) : substr($detail, 0, 500),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        file_put_contents($this->logPath, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    public function tail(int $limit = 100): array
    {
        if (!is_file($this->logPath)) {
            return [];
        }
        $lines = file($this->logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $limit = $limit > 0 ? min($limit, 1000) : 100;
        $out = [];
        foreach (array_slice($lines, -$limit) as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                $out[] = $row;
            }
        }
        return array_reverse($out);
    }
}
