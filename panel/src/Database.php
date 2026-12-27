<?php
/* LightPanel — Copyright (c) 2026 thriken <thriken@vip.qq.com> (https://github.com/thriken)
 * 许可：LICENSE（MIT + 署名链，修改再分发须保留并追加所有前序作者署名） */
declare(strict_types=1);

namespace LightPanel;

final class Database
{
    public function __construct(private Runner $runner, private ?State $vault = null)
    {
    }

    /** 账号密码保险库：仅面板用户与 root 可读（600） */
    private function vault(): State
    {
        if ($this->vault === null) {
            $path = '/home/www/panel/data/db-credentials.json';
            if (!is_file($path)) {
                $dir = dirname($path);
                if (!is_dir($dir)) {
                    mkdir($dir, 0750, true);
                }
                file_put_contents($path, json_encode(['credentials' => []], JSON_UNESCAPED_UNICODE));
                chmod($path, 0600);
            }
            $this->vault = new State($path);
        }
        return $this->vault;
    }

    /** @return array<int,array{db:string,user:string,password:string}> */
    public function credentials(): array
    {
        $list = array_values($this->vault()->read()['credentials'] ?? []);
        usort($list, static fn ($a, $b) => strcmp((string) ($a['user'] ?? ''), (string) ($b['user'] ?? '')));
        return $list;
    }

    private function saveCredential(string $db, string $user, string $pass): void
    {
        $this->vault()->modify(static function (array $s) use ($db, $user, $pass): array {
            $s['credentials'][$user] = ['db' => $db, 'user' => $user, 'password' => $pass];
            return $s;
        });
    }

    public function create(string $db, string $user, string $pass): void
    {
        $db = Validator::dbName($db);
        $user = Validator::dbUser($user);
        $pass = Validator::password($pass);
        $qDb = Validator::quoteIdent($db);
        $qUser = Validator::quoteIdent($user);
        $qPass = Validator::quoteString($pass);
        $sql = "CREATE DATABASE IF NOT EXISTS {$qDb} DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n"
            . "CREATE USER IF NOT EXISTS {$qUser}@'localhost' IDENTIFIED BY {$qPass};\n"
            . "GRANT ALL PRIVILEGES ON {$qDb}.* TO {$qUser}@'localhost';\n"
            . "FLUSH PRIVILEGES;\n";
        $this->exec($sql);
        $this->saveCredential($db, $user, $pass);
    }

    public function resetPassword(string $user, string $pass): void
    {
        $user = Validator::dbUser($user);
        $pass = Validator::password($pass);
        $sql = "ALTER USER " . Validator::quoteIdent($user) . "@'localhost' IDENTIFIED BY "
            . Validator::quoteString($pass) . ";\nFLUSH PRIVILEGES;\n";
        $this->exec($sql);
        $this->vault()->modify(static function (array $s) use ($user, $pass): array {
            if (isset($s['credentials'][$user])) {
                $s['credentials'][$user]['password'] = $pass;
            }
            return $s;
        });
    }

    public function drop(string $db, string $user): void
    {
        $db = Validator::dbName($db);
        $user = Validator::dbUser($user);
        $sql = "DROP DATABASE IF EXISTS " . Validator::quoteIdent($db) . ";\n"
            . "DROP USER IF EXISTS " . Validator::quoteIdent($user) . "@'localhost';\n"
            . "FLUSH PRIVILEGES;\n";
        $this->exec($sql);
        $this->vault()->modify(static function (array $s) use ($user): array {
            unset($s['credentials'][$user]);
            return $s;
        });
    }

    /** @return string[] */
    public function listDatabases(): array
    {
        $out = $this->exec("SHOW DATABASES;\n");
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $out) ?: []), static fn ($s) => $s !== ''));
    }

    public function exec(string $sql): string
    {
        if (trim($sql) === '') {
            throw new \InvalidArgumentException('SQL 不能为空');
        }
        $stage = $this->runner->stage('sql_' . bin2hex(random_bytes(6)) . '.sql', $sql);
        return $this->runner->ctlOrFail('db-sql', [$stage]);
    }
}
