<?php
declare(strict_types=1);

namespace App;

use PDO;

final class Database
{
    private PDO $db;

    public function __construct(?string $path = null)
    {
        $path ??= self::demoKey() ? self::demoPath() : __DIR__.'/../data/board.sqlite';
        $this->db = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000');
        $migrations = [1=>'schema', 2=>'roles', 3=>'delegation', 4=>'images', 5=>'drop_presets', 6=>'archives', 7=>'tags'];
        if ($this->value('PRAGMA user_version') < count($migrations)) {
            $this->db->exec('PRAGMA journal_mode=WAL');
            $this->atomic(function () use ($migrations) {
                $version = $this->value('PRAGMA user_version');
                foreach ($migrations as $num => $file) {
                    if ($version < $num) {
                        $this->db->exec(file_get_contents(__DIR__.'/../data/'.$file.'.sql'));
                    }
                }
            });
        }
    }

    public static function demoKey(): ?string
    {
        $key = getenv('DOSKA_DEMO_KEY') ?: getenv('TAKT_DEMO_KEY');
        if (PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1' && strlen((string)$key) >= 32) {
            return $key;
        }
        return null;
    }

    public static function demoPath(): string
    {
        $run = (string)getenv('DOSKA_TEST_RUN');
        $suffix = preg_match('/^[a-f0-9]{16}$/D', $run) ? '-'.$run : '';
        return __DIR__.'/../data/demo'.$suffix.'.sqlite';
    }

    public function atomic(callable $fn, bool $write = true): mixed
    {
        $this->db->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
        try {
            $result = $fn();
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function query(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function all(string $sql, mixed ...$params): array { return $this->query($sql, $params)->fetchAll(); }
    public function one(string $sql, mixed ...$params): ?array { return $this->query($sql, $params)->fetch() ?: null; }
    public function value(string $sql, mixed ...$params): mixed { return $this->query($sql, $params)->fetchColumn(); }
    public function run(string $sql, mixed ...$params): void { $this->query($sql, $params); }
    public function id(): int { return (int)$this->db->lastInsertId(); }
}
