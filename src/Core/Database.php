<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    private PDO $pdo;
    private string $driver;
    private array $config;

    public function __construct(array $dbConfig)
    {
        $this->config = $dbConfig;
        $this->driver = strtolower($dbConfig['driver'] ?? 'sqlite');
        $this->pdo = $this->connect($this->driver, false);
    }

    private function connect(string $driver, bool $readOnly): PDO
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if ($driver === 'mysql') {
            $m = $this->config['mysql'];
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $m['host'],
                $m['port'],
                $m['database'],
                $m['charset'] ?? 'utf8mb4'
            );
            $user = $readOnly && !empty($m['ro_username']) ? $m['ro_username'] : $m['username'];
            $pass = $readOnly && !empty($m['ro_username']) ? ($m['ro_password'] ?? '') : $m['password'];
            $pdo = new PDO($dsn, $user, $pass, $options);
            if ($readOnly) {
                $pdo->exec('SET SESSION TRANSACTION READ ONLY');
            }
            return $pdo;
        }

        if ($driver === 'sqlite') {
            $path = $this->config['sqlite_path'] ?? ':memory:';
            if ($path !== ':memory:') {
                $dir = dirname($path);
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
            }
            $pdo = new PDO('sqlite:' . $path, null, null, $options);
            $pdo->exec('PRAGMA foreign_keys = ON');
            if ($readOnly) {
                $pdo->exec('PRAGMA query_only = ON');
            } else {
                $pdo->exec('PRAGMA journal_mode = WAL');
            }
            return $pdo;
        }

        throw new RuntimeException('Unsupported DB driver: ' . $driver);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function driver(): string
    {
        return $this->driver;
    }

    /**
     * Returns an independent read-only PDO connection for the AI assistant.
     */
    public function readOnlyPdo(): PDO
    {
        if ($this->driver === 'sqlite' && ($this->config['sqlite_path'] ?? '') === ':memory:') {
            // In-memory SQLite shares only via same connection; wrap via query_only toggle cleanly in caller
            return $this->pdo;
        }
        return $this->connect($this->driver, true);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function fetchValue(string $sql, array $params = []): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public function insert(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$this->pdo->lastInsertId();
    }

    public function transaction(callable $fn): mixed
    {
        $alreadyInTx = $this->pdo->inTransaction();
        if (!$alreadyInTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $fn($this);
            if (!$alreadyInTx) {
                $this->pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if (!$alreadyInTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function migrate(string $migrationsDir): void
    {
        $file = $this->driver === 'mysql'
            ? $migrationsDir . '/001_schema_mysql.sql'
            : $migrationsDir . '/002_schema_sqlite.sql';

        if (!is_file($file)) {
            throw new RuntimeException("Migration file not found: {$file}");
        }

        $sql = file_get_contents($file);
        if ($this->driver === 'sqlite') {
            $this->pdo->exec($sql);
            return;
        }

        // MySQL: split statements cleanly
        $statements = array_filter(
            array_map('trim', explode(";\n", $sql)),
            static fn(string $s): bool => $s !== '' && !str_starts_with($s, '--')
        );
        foreach ($statements as $stmt) {
            $this->pdo->exec($stmt);
        }
    }
}
