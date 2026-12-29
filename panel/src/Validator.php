<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class Validator
{
    public static function domain(string $v): string
    {
        $v = strtolower(trim($v));
        if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $v) || strlen($v) > 253) {
            throw new \InvalidArgumentException('非法域名');
        }
        return $v;
    }

    /** DNS-01 证书域名：允许最左侧 *. 通配符，用于 acme.sh 通配符证书签发 */
    public static function certDomain(string $v): string
    {
        $v = strtolower(trim($v));
        if (str_starts_with($v, '*.')) {
            $base = substr($v, 2);
            if ($base === self::domain($base)) {
                return $v;
            }
        }
        return self::domain($v);
    }

    /**
     * 站点主机白名单：localhost、127.0.0.1、本机 hostname 与本机全部 IPv4，其余按普通域名校验
     * @return array<int,string>
     */
    public static function localHosts(): array
    {
        $hosts = ['localhost', '127.0.0.1'];
        $hostname = gethostname();
        if (is_string($hostname) && $hostname !== '') {
            $hosts[] = strtolower($hostname);
        }
        // 面板 FPM pool 禁用 exec 等函数，直接读 /proc/net/fib_trie 获取本机 IPv4
        $trie = @file_get_contents('/proc/net/fib_trie');
        if (is_string($trie)) {
            $lines = preg_split('/\R/', $trie) ?: [];
            $prevIp = '';
            foreach ($lines as $line) {
                if (preg_match('/(?:\||\+)--\s+([0-9.]+)/', $line, $m)) {
                    $prevIp = $m[1];
                }
                if (str_contains($line, '/32 host LOCAL') && filter_var($prevIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $hosts[] = $prevIp;
                }
            }
        }
        if (is_string($hostname) && $hostname !== '') {
            $resolved = gethostbyname($hostname);
            if (filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $hosts[] = $resolved;
            }
        }
        return array_values(array_unique(array_map('strtolower', $hosts)));
    }

    public static function siteHost(string $v): string
    {
        $v = strtolower(trim($v));
        if (in_array($v, self::localHosts(), true)) {
            return $v;
        }
        return self::domain($v);
    }

    public static function name(string $v): string
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $v)) {
            throw new \InvalidArgumentException('非法名称');
        }
        return $v;
    }

    public static function stageName(string $v): string
    {
        if (!preg_match('/^[a-zA-Z0-9_.-]{1,80}$/', $v) || str_contains($v, '..')) {
            throw new \InvalidArgumentException('非法暂存文件名');
        }
        return $v;
    }

    public static function dbName(string $v): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]{1,60}$/', $v)) {
            throw new \InvalidArgumentException('非法数据库名');
        }
        return $v;
    }

    public static function dbUser(string $v): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]{1,32}$/', $v)) {
            throw new \InvalidArgumentException('非法数据库用户名');
        }
        return $v;
    }

    /** 面板管理员用户名：5-15 位字母/数字/-/_，禁用通用高权限名 */
    public static function username(string $v): string
    {
        $v = trim($v);
        if (!preg_match('/^[a-zA-Z0-9_-]{5,15}$/', $v)) {
            throw new \InvalidArgumentException('用户名需 5-15 位字母/数字/-/_');
        }
        if (in_array(strtolower($v), ['root', 'admin', 'manager'], true)) {
            throw new \InvalidArgumentException('禁止使用 root、admin、manager 作为用户名');
        }
        return $v;
    }

    /** 站点运行用户/组：系统用户名或数字 UID/GID，禁用 root / 0 */
    public static function runIdentity(string $v): string
    {
        $v = trim($v);
        if (!preg_match('/^(?:[0-9]{1,10}|[a-zA-Z_][a-zA-Z0-9_.-]{0,31})$/', $v) || $v === '0' || strtolower($v) === 'root') {
            throw new \InvalidArgumentException('运行用户/组需为系统用户名或数字 UID/GID，且不能为 root');
        }
        return $v;
    }

    public static function password(string $v): string
    {
        if (strlen($v) < 12 || strlen($v) > 128 || str_contains($v, "'") || str_contains($v, '\\')) {
            throw new \InvalidArgumentException('密码需 12-128 位，且不含单引号或反斜杠');
        }
        return $v;
    }

    public static function email(string $v): string
    {
        if (!filter_var($v, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('非法邮箱');
        }
        return $v;
    }

    /** MySQL 标识符加反引号并转义内部反引号 */
    public static function quoteIdent(string $v): string
    {
        return '`' . str_replace('`', '``', $v) . '`';
    }

    /** MySQL 字符串字面量转义（仅用于已通过 password() 校验的强密码） */
    public static function quoteString(string $v): string
    {
        return "'" . str_replace(["\\", "'"], ["\\\\", "''"], $v) . "'";
    }
}
