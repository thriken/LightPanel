<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

// 2FA 管理小工具（root 执行）：
//   php bin/lp-totp.php                 打印当前 6 位动态码（无手机验证器时可用）
//   php bin/lp-totp.php --disable       关闭 2FA，仅密码登录
//   php bin/lp-totp.php --enable        重新生成 Base32 密钥并开启 2FA
//   php bin/lp-totp.php --secret <KEY>  设置指定 Base32 密钥
//   php bin/lp-totp.php --user <NAME>   修改管理员用户名（5-15 位，禁用 root/admin/manager）

if (PHP_SAPI !== 'cli' || (function_exists('posix_geteuid') && posix_geteuid() !== 0)) {
    fwrite(STDERR, "仅 root 在命令行执行\n");
    exit(1);
}

$path = '/etc/lightpanel/admin.json';
$data = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
if (!is_array($data)) {
    $data = [];
}

$cmd = $argv[1] ?? '';
$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

switch ($cmd) {
    case '--disable':
        $data['totp_secret'] = '';
        save($path, $data);
        echo "2FA 已关闭，登录只需管理员密码\n";
        exit(0);
    case '--enable':
        $secret = '';
        for ($i = 0; $i < 32; $i++) {
            $secret .= $alphabet[random_int(0, 31)];
        }
        $data['totp_secret'] = $secret;
        save($path, $data);
        echo "2FA 已开启，密钥: {$secret}\n";
        echo "当前动态码: " . code($secret) . "\n";
        echo "otpauth://totp/LightPanel:" . ($data['username'] ?? 'admin') . "?secret={$secret}&issuer=LightPanel&digits=6&period=30\n";
        exit(0);
    case '--secret':
        $secret = strtoupper(trim((string) ($argv[2] ?? '')));
        if (!preg_match('/^[A-Z2-7]{16,64}$/', $secret)) {
            fwrite(STDERR, "密钥必须是 16-64 位 Base32 字符（A-Z, 2-7）\n");
            exit(1);
        }
        $data['totp_secret'] = $secret;
        save($path, $data);
        echo "密钥已更新，当前动态码: " . code($secret) . "\n";
        exit(0);
    case '--user':
        $user = trim((string) ($argv[2] ?? ''));
        if (!preg_match('/^[a-zA-Z0-9_-]{5,15}$/', $user)
            || in_array(strtolower($user), ['root', 'admin', 'manager'], true)) {
            fwrite(STDERR, "用户名需 5-15 位字母/数字/-/_，且不能为 root/admin/manager\n");
            exit(1);
        }
        $data['username'] = $user;
        save($path, $data);
        echo "管理员用户名已更新: {$user}\n";
        exit(0);
    case '':
        $secret = (string) ($data['totp_secret'] ?? '');
        if ($secret === '') {
            echo "2FA 当前未开启\n";
            exit(0);
        }
        echo code($secret) . "\n";
        exit(0);
    default:
        fwrite(STDERR, "用法: php lp-totp.php [--disable|--enable|--secret <KEY>|--user <NAME>]\n");
        exit(1);
}

function save(string $path, array $data): void
{
    // 直接覆盖已有文件以保留 root:lpuser 0660 权限（LNMP 的 php.ini 禁用了 chown/chgrp）
    file_put_contents($path, json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function code(string $secret): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($secret) as $ch) {
        $bits .= str_pad(decbin((int) strpos($alphabet, $ch)), 5, '0', STR_PAD_LEFT);
    }
    $key = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $key .= chr(bindec($byte));
        }
    }
    $counter = intdiv(time(), 30);
    $msg = pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF);
    $hash = hash_hmac('sha1', $msg, $key, true);
    $offset = ord($hash[19]) & 0x0F;
    $bin = ((ord($hash[$offset]) & 0x7F) << 24)
        | ((ord($hash[$offset + 1]) & 0xFF) << 16)
        | ((ord($hash[$offset + 2]) & 0xFF) << 8)
        | (ord($hash[$offset + 3]) & 0xFF);
    return str_pad((string) ($bin % 1000000), 6, '0', STR_PAD_LEFT);
}
