<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

final class Db
{
    public readonly \PDO $pdo;

    /** $options adds PDO attributes (setup passes a connect timeout); the API passes none. */
    public function __construct(string $dsn, string $user, string $password, array $options = [])
    {
        $this->pdo = new \PDO($dsn, $user, $password, array_replace([
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ], $options));
    }

    public function run(string $sql, array $params = []): \PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st;
    }

    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** Nested calls join the outer transaction rather than failing. */
    public function transaction(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $fn($this);
        }
        $this->pdo->beginTransaction();
        try {
            $out = $fn($this);
            $this->pdo->commit();
            return $out;
        } catch (\Throwable $e) {
            // If the connection dropped mid-transaction (2006, common on
            // shared hosts with a short wait_timeout) rollBack() throws as
            // well, and would replace the real cause in the log with "There
            // is no active transaction" (audit L17). Log it, rethrow the original.
            try {
                $this->pdo->rollBack();
            } catch (\Throwable $rollback) {
                error_log('sanechat: rollback failed: ' . get_class($rollback) . ': ' . $rollback->getMessage());
            }
            throw $e;
        }
    }

    /**
     * The cursor. InnoDB keeps the row lock until commit, so callers inside a
     * transaction serialise here and seq values commit in order — see A2.
     */
    public function nextSeq(): int
    {
        $this->run("UPDATE settings SET value = LAST_INSERT_ID(value + 1) WHERE k = 'seq'");
        return (int) $this->pdo->lastInsertId();
    }

    public function setting(string $key): ?string
    {
        $row = $this->one('SELECT value FROM settings WHERE k = ?', [$key]);
        return $row['value'] ?? null;
    }

    public function setSetting(string $key, string $value): void
    {
        $this->run('INSERT INTO settings (k, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [$key, $value]);
    }
}
