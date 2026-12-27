<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class Runner
{
    public function __construct(private Config $config)
    {
    }

    /**
     * 通过 sudo -n 调用白名单 root 辅助脚本；使用数组参数，不经过 shell 解析。
     *
     * @param string[] $args
     * @return array{code:int, out:string, err:string}
     */
    public function ctl(string $action, array $args = []): array
    {
        $helper = $this->config->get('sudo_helper', '/opt/lightpanel/bin/lightpanel-ctl');
        $cmd = array_merge(['/usr/bin/sudo', '-n', $helper, $action], $args);
        foreach ($cmd as $part) {
            if (!is_string($part) || str_contains($part, "\0")) {
                throw new \InvalidArgumentException('非法命令参数');
            }
        }
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException('无法启动特权辅助程序');
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return ['code' => $code, 'out' => (string) $out, 'err' => (string) $err];
    }

    public function ctlOrFail(string $action, array $args = []): string
    {
        $res = $this->ctl($action, $args);
        if ($res['code'] !== 0) {
            throw new \RuntimeException($action . ' 失败: ' . trim($res['err'] ?: $res['out']));
        }
        return $res['out'];
    }

    /** 将内容写入面板 stage 目录，供 root 辅助脚本读取 */
    public function stage(string $name, string $content): string
    {
        Validator::stageName($name);
        $dir = $this->config->get('data_dir', '/home/www/panel/data') . '/stage';
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $path = $dir . '/' . $name;
        if (file_put_contents($path, $content) === false) {
            throw new \RuntimeException('无法写入暂存文件');
        }
        return $name;
    }
}
