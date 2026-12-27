<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class State
{
    private string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
        if (!is_file($path)) {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            file_put_contents($path, json_encode(['sites' => [], 'deleted' => [], 'certs' => []], JSON_UNESCAPED_UNICODE));
        }
    }

    public function read(): array
    {
        $fp = fopen($this->path, 'c+');
        if ($fp === false) {
            throw new \RuntimeException('无法打开状态文件');
        }
        flock($fp, LOCK_SH);
        $raw = stream_get_contents($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        $data = json_decode((string) $raw, true);
        return is_array($data) ? $data : ['sites' => [], 'deleted' => [], 'certs' => []];
    }

    public function modify(callable $fn): array
    {
        $fp = fopen($this->path, 'c+');
        if ($fp === false) {
            throw new \RuntimeException('无法打开状态文件');
        }
        flock($fp, LOCK_EX);
        rewind($fp);
        $data = json_decode((string) stream_get_contents($fp), true);
        if (!is_array($data)) {
            $data = ['sites' => [], 'deleted' => [], 'certs' => []];
        }
        $data = $fn($data);
        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        return $data;
    }
}
