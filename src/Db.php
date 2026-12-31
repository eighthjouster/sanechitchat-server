<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

final class Db
{
    public readonly \PDO $pdo;

    /**
     * Put before every name in Schema::TABLES, so several communities can
     * share one database. '' (a single-community install) leaves SQL as is.
     */
    public readonly string $prefix;

    /** $options adds PDO attributes (setup passes a connect timeout); the API passes none. */
    public function __construct(string $dsn, string $user, string $password, array $options = [], string $prefix = '')
    {
        $this->pdo = new \PDO($dsn, $user, $password, array_replace([
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ], $options));
        $this->prefix = $prefix;
    }

    /** From config's dsn, user, password and table_prefix (missing means none). */
    public static function fromConfig(array $config, array $options = []): self
    {
        return new self((string) $config['dsn'], (string) $config['user'], (string) $config['password'],
            $options, (string) ($config['table_prefix'] ?? ''));
    }

    /** The same connection (and so the same transaction) with another prefix. */
    public function withPrefix(string $prefix): self
    {
        $db = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $db->pdo = $this->pdo;
        $db->prefix = $prefix;
        return $db;
    }

    public function table(string $name): string
    {
        return $this->prefix . $name;
    }

    /**
     * Prefixes a name only when it is one of Schema::TABLES right after
     * FROM, JOIN, INTO, UPDATE or TABLE [IF [NOT] EXISTS] (each name of a
     * comma list after FROM or TABLE). So "ON DUPLICATE KEY UPDATE k = k"
     * and information_schema.tables stay as they are.
     *
     * Not handled (no SQL here uses them; add support before you do):
     * a name after an alias in a FROM comma list ("FROM a x, users u"
     * leaves users), a comma list after UPDATE, and names passed as values
     * or inside string literals (use table() for those). SQL sent through
     * $this->pdo directly is not rewritten at all.
     */
    public function prefixed(string $sql): string
    {
        if ($this->prefix === '') {
            return $sql;
        }
        $name = '[A-Za-z0-9_]+(?![A-Za-z0-9_.])';
        return preg_replace_callback(
            "/\\b(?:(FROM|TABLE(?:\\s+IF\\s+(?:NOT\\s+)?EXISTS)?)\\s+($name(?:\\s*,\\s*$name)*)|(JOIN|INTO|UPDATE)\\s+($name))/i",
            function (array $m): string {
                $names = $m[1] !== '' ? $m[2] : $m[4];
                $out = preg_replace_callback('/[A-Za-z0-9_]+/',
                    fn (array $n): string => in_array($n[0], Schema::TABLES, true) ? $this->prefix . $n[0] : $n[0],
                    $names);
                return substr($m[0], 0, strlen($m[0]) - strlen($names)) . $out;
            },
            $sql);
    }

    public function run(string $sql, array $params = []): \PDOStatement
    {
        $st = $this->pdo->prepare($this->prefixed($sql));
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
