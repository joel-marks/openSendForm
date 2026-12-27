<?php

declare(strict_types=1);

namespace OpenSendForm\Storage;

use Closure;
use PDO;
use PDOStatement;

/**
 * Thin PDO wrapper.
 *
 * - Throws exceptions on error (PDO::ERRMODE_EXCEPTION).
 * - Only exposes prepared-statement execution; callers never build SQL
 *   with interpolated values.
 * - Supports sqlite and mysql DSNs.
 * - On sqlite, deleted data is overwritten (secure_delete).
 * - Can put off connecting until the first query (see lazy()).
 */
final class Database
{
    /**
     * @param PDO|Closure(): PDO $pdo A connection, or what makes it on first use.
     */
    public function __construct(private PDO|Closure $pdo)
    {
        if ($pdo instanceof PDO) {
            self::configure($pdo);
        }
    }

    private static function configure(PDO $pdo): PDO
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            // Overwrite what is deleted, so that it cannot be read from the file later.
            $pdo->exec('PRAGMA secure_delete = ON');
        }

        return $pdo;
    }

    /**
     * Connect using a DSN and optional credentials.
     *
     * For a file-backed sqlite DSN the containing directory is created if
     * it does not yet exist. An in-memory sqlite DSN is left untouched.
     */
    public static function connect(
        string $dsn,
        ?string $username = null,
        ?string $password = null
    ): self {
        return new self(self::open($dsn, $username, $password));
    }

    /**
     * Like connect(), but connects on first use. A database that cannot be
     * reached then fails the request that needs it, inside the app's error
     * handling, and never the installer's hosting check, which needs none.
     */
    public static function lazy(string $dsn, ?string $username = null, ?string $password = null): self
    {
        return new self(static fn (): PDO => self::open($dsn, $username, $password));
    }

    private static function open(string $dsn, ?string $username, ?string $password): PDO
    {
        self::ensureSqliteDirectory($dsn);

        return new PDO($dsn, $username, $password);
    }

    /**
     * Run a prepared statement and return it after execution.
     *
     * @param array<string|int, mixed> $params
     */
    public function execute(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    /**
     * Fetch all rows for a prepared query.
     *
     * @param array<string|int, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->execute($sql, $params)->fetchAll();
    }

    /**
     * Fetch a single row, or null if none.
     *
     * @param array<string|int, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->execute($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    public function pdo(): PDO
    {
        if ($this->pdo instanceof Closure) {
            $this->pdo = self::configure(($this->pdo)());
        }

        return $this->pdo;
    }

    /**
     * Identify the PDO driver in use (e.g. "sqlite", "mysql").
     */
    public function driver(): string
    {
        return (string) $this->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /**
     * Create the parent directory for a file-backed sqlite database.
     */
    private static function ensureSqliteDirectory(string $dsn): void
    {
        if (!str_starts_with($dsn, 'sqlite:')) {
            return;
        }

        $path = substr($dsn, strlen('sqlite:'));

        // In-memory or anonymous temporary databases need no directory.
        if ($path === '' || $path === ':memory:') {
            return;
        }

        $directory = dirname($path);
        if ($directory !== '' && !is_dir($directory)) {
            // Connecting reports the problem if this fails.
            @mkdir($directory, 0775, true);
        }
    }
}
