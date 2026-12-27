<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class Auth
{
    private const MAX_FAILS = 5;
    private const LOCK_SECONDS = 3600;
    private array $admin;

    public function __construct(private Config $config, private State $state)
    {
        $raw = is_file(ADMIN_PATH) ? file_get_contents(ADMIN_PATH) : false;
        $this->admin = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    }

    public function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        session_name('lp_sid');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => rtrim($this->config->get('entry', '/admin_'), '/') . '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();
    }

    public function isLoggedIn(): bool
    {
        return !empty($_SESSION['auth']) && ($_SESSION['login_at'] ?? 0) > time() - 8 * 3600;
    }

    public function requireAuth(): void
    {
        if (!$this->isLoggedIn()) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => '未登录或会话已过期'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    public function csrfToken(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
        }
        return (string) $_SESSION['csrf'];
    }

    public function checkCsrf(?string $token): bool
    {
        return is_string($token) && hash_equals($this->csrfToken(), $token);
    }

    public function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    }

    public function lockedUntil(?string $ip = null): int
    {
        $ip ??= $this->ip();
        $lockouts = $this->state->read()['lockouts'] ?? [];
        return (int) ($lockouts[$ip]['until'] ?? 0);
    }

    public function login(string $username, string $password, string $code): bool
    {
        $ip = $this->ip();
        if ($this->lockedUntil($ip) > time()) {
            return false;
        }
        $secret = (string) ($this->admin['totp_secret'] ?? '');
        $ok = isset($this->admin['username'], $this->admin['password_hash'])
            && hash_equals((string) $this->admin['username'], $username)
            && password_verify($password, (string) $this->admin['password_hash'])
            && ($secret === '' || self::verifyTotp($secret, $code));

        $this->state->modify(static function (array $data) use ($ip, $ok): array {
            $data['lockouts'] ??= [];
            if ($ok) {
                unset($data['lockouts'][$ip]);
            } else {
                $fails = (int) ($data['lockouts'][$ip]['fails'] ?? 0) + 1;
                $data['lockouts'][$ip] = [
                    'fails' => $fails,
                    'until' => $fails >= self::MAX_FAILS ? time() + self::LOCK_SECONDS : 0,
                ];
            }
            return $data;
        });

        if (!$ok) {
            return false;
        }
        session_regenerate_id(true);
        $_SESSION['auth'] = true;
        $_SESSION['login_at'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        return true;
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool) $p['secure'], (bool) $p['httponly']);
        }
        session_destroy();
    }

    public function username(): string
    {
        return (string) ($this->admin['username'] ?? '');
    }

    public function totpSecret(): string
    {
        return (string) ($this->admin['totp_secret'] ?? '');
    }

    public function totpEnabled(): bool
    {
        return $this->totpSecret() !== '';
    }

    public function totpUri(): string
    {
        $secret = $this->totpSecret();
        if ($secret === '') {
            return '';
        }
        return 'otpauth://totp/LightPanel:' . rawurlencode($this->username())
            . '?secret=' . rawurlencode($secret)
            . '&issuer=LightPanel&digits=6&period=30';
    }

    /** 开启 2FA 并生成新密钥，返回 otpauth URI */
    public function enableTotp(string $currentPassword): string
    {
        $this->assertCurrentPassword($currentPassword);
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = '';
        for ($i = 0; $i < 32; $i++) {
            $secret .= $alphabet[random_int(0, 31)];
        }
        $this->admin['totp_secret'] = $secret;
        $this->saveAdmin();
        return $this->totpUri();
    }

    public function disableTotp(string $currentPassword): void
    {
        $this->assertCurrentPassword($currentPassword);
        $this->admin['totp_secret'] = '';
        $this->saveAdmin();
    }

    private function assertCurrentPassword(string $current): void
    {
        if (!isset($this->admin['password_hash']) || !password_verify($current, (string) $this->admin['password_hash'])) {
            throw new \InvalidArgumentException('当前密码不正确');
        }
    }

    public function changePassword(string $current, string $new): void
    {
        if (!isset($this->admin['password_hash']) || !password_verify($current, (string) $this->admin['password_hash'])) {
            throw new \InvalidArgumentException('当前密码不正确');
        }
        Validator::password($new);
        $this->admin['password_hash'] = password_hash($new, PASSWORD_DEFAULT);
        $this->saveAdmin();
    }

    public function changeUsername(string $currentPassword, string $new): void
    {
        if (!isset($this->admin['password_hash']) || !password_verify($currentPassword, (string) $this->admin['password_hash'])) {
            throw new \InvalidArgumentException('当前密码不正确');
        }
        $this->admin['username'] = Validator::username($new);
        $this->saveAdmin();
    }

    /** 直接覆盖已有文件以保留 root:lpuser 660 权限；/etc/lightpanel 目录不可被 lpuser 写 */
    private function saveAdmin(): void
    {
        if (!is_writable(ADMIN_PATH)
            || file_put_contents(ADMIN_PATH, json_encode($this->admin, JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new \RuntimeException('无法写入管理员凭据，请检查 /etc/lightpanel/admin.json 权限（应为 root:lpuser 660）');
        }
    }

    public static function verifyTotp(string $secret, string $code, int $window = 1, ?int $now = null): bool
    {
        if (!preg_match('/^[A-Z2-7]{16,64}$/', $secret) || !preg_match('/^\d{6}$/', $code)) {
            return false;
        }
        $key = self::base32Decode($secret);
        $counter = intdiv($now ?? time(), 30);
        for ($i = -$window; $i <= $window; $i++) {
            $c = $counter + $i;
            if ($c < 0) {
                continue;
            }
            $msg = pack('N2', ($c >> 32) & 0xFFFFFFFF, $c & 0xFFFFFFFF);
            $hash = hash_hmac('sha1', $msg, $key, true);
            $offset = ord($hash[19]) & 0x0F;
            $bin = ((ord($hash[$offset]) & 0x7F) << 24)
                | ((ord($hash[$offset + 1]) & 0xFF) << 16)
                | ((ord($hash[$offset + 2]) & 0xFF) << 8)
                | (ord($hash[$offset + 3]) & 0xFF);
            if (hash_equals(str_pad((string) ($bin % 1000000), 6, '0', STR_PAD_LEFT), $code)) {
                return true;
            }
        }
        return false;
    }

    public static function base32Decode(string $s): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($s) as $ch) {
            $pos = strpos($alphabet, $ch);
            if ($pos === false) {
                return '';
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }
}
