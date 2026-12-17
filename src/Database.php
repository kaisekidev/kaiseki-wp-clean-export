<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\CleanExport;

use mysqli;
use mysqli_result;
use Wpce_Connection;
use Wpce_Error;

use function array_values;
use function getenv;
use function in_array;
use function is_array;
use function is_scalar;
use function preg_match;
use function str_replace;

use const MYSQLI_USE_RESULT;

/**
 * The local database that receives the copy.
 */
final class Database
{
    private const LOCAL_HOST = '/\A(?:localhost|127\.0\.0\.1|\[?::1\]?|db|ddev-[\w\-]+-db)?(?::.*)?\z/';

    public function __construct(private readonly mysqli $db)
    {
    }

    /**
     * Connects to the database from the options or the environment. Refuses everything that does not look local.
     *
     * @param array<string, string> $options
     */
    public static function target(array $options): self
    {
        $env = static fn(string $name): string => (string)getenv($name);
        if (in_array($env('WP_ENV'), ['production', 'staging'], true)) {
            throw new Wpce_Error('WP_ENV is ' . $env('WP_ENV') . ': this command works only on a local site');
        }
        $host = $options['db-host'] ?? $env('DB_HOST');
        $host = $host === '' ? 'localhost' : $host;
        $name = $options['db-name'] ?? $env('DB_NAME');
        if ($name === '') {
            throw new Wpce_Error('no target database: set DB_NAME, DB_HOST, DB_USER and DB_PASSWORD or use --db-name');
        }
        if (!isset($options['allow-remote-db']) && preg_match(self::LOCAL_HOST, $host) !== 1) {
            throw new Wpce_Error("the database host $host is not local: add --allow-remote-db when you are sure");
        }

        return new self(Wpce_Connection::open($host, $options['db-user'] ?? $env('DB_USER'), $env('DB_PASSWORD'), $name));
    }

    public function close(): void
    {
        $this->db->close();
    }

    public function run(string $sql): void
    {
        $this->db->query($sql);
    }

    public function quote(string $value): string
    {
        return "'" . $this->db->real_escape_string($value) . "'";
    }

    /**
     * @param string $sql
     *
     * @return list<list<string|null>>
     */
    public function all(string $sql): array
    {
        $rows = [];
        foreach ($this->stream($sql) as $row) {
            $rows[] = array_values($row);
        }

        return $rows;
    }

    public function count(string $sql): int
    {
        return (int)($this->all($sql)[0][0] ?? 0);
    }

    /**
     * Reads row by row, so that a big table does not fill the memory.
     *
     * @param string $sql
     *
     * @return iterable<array<string, string|null>>
     */
    public function stream(string $sql): iterable
    {
        $result = $this->db->query($sql, MYSQLI_USE_RESULT);
        if (!$result instanceof mysqli_result) {
            return;
        }
        while (is_array($row = $result->fetch_assoc())) {
            $texts = [];
            foreach ($row as $column => $value) {
                $texts[(string)$column] = is_scalar($value) ? (string)$value : null;
            }
            yield $texts;
        }
        $result->free();
    }

    /**
     * Removes every table and view, so that nothing of an older copy survives.
     */
    public function empty(): void
    {
        $this->run('SET FOREIGN_KEY_CHECKS=0');
        foreach ($this->all('SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()') as [$name, $type]) {
            $name = str_replace('`', '``', (string)$name);
            $this->run(($type === 'VIEW' ? 'DROP VIEW' : 'DROP TABLE') . " IF EXISTS `$name`");
        }
        if ($this->tables() !== 0) {
            throw new Wpce_Error('the database could not be emptied');
        }
    }

    public function tables(): int
    {
        return $this->count('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
    }
}
