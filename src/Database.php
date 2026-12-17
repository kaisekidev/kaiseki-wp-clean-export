<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\CleanExport;

use Closure;
use mysqli;
use mysqli_result;
use Throwable;
use Wpce_Connection;
use Wpce_Error;

use function array_filter;
use function array_map;
use function array_values;
use function getenv;
use function implode;
use function in_array;
use function is_array;
use function is_scalar;
use function preg_match;
use function str_ends_with;
use function str_replace;
use function strtolower;
use function substr;

use const MYSQLI_USE_RESULT;

/**
 * The local database that receives the copy.
 */
final class Database
{
    private const LOCAL_HOST = '/\A(?:(?:localhost|127\.0\.0\.1|db|ddev-[\w\-]+-db|\[::1\])(?::\d+)?|(?:localhost)?:\/[^:]*|::1)\z/';

    /** WordPress and Bedrock take a site without a setting for production, so one of these words has to be there. "test" can be a public server. */
    private const LOCAL_ENVIRONMENTS = ['local', 'development', 'dev'];

    /** A table that is there while an import is not finished and not checked. */
    private const MARKER = 'wpce_import_not_finished';
    private const OWN_TABLES = "TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> '" . self::MARKER . "'";

    /**
     * @param mysqli                   $db
     * @param (Closure(): mysqli)|null $connect opens the same connection again
     */
    public function __construct(private mysqli $db, private readonly Closure|null $connect = null)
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
        $environments = array_filter(['WP_ENV' => $env('WP_ENV'), 'WP_ENVIRONMENT_TYPE' => $env('WP_ENVIRONMENT_TYPE')], static fn(string $v): bool => $v !== '');
        foreach ($environments as $variable => $value) {
            if (!in_array(strtolower($value), self::LOCAL_ENVIRONMENTS, true)) {
                throw new Wpce_Error("$variable is $value: this command works only on a local site (" . implode(', ', self::LOCAL_ENVIRONMENTS) . ')');
            }
        }
        if ($environments === []) {
            throw new Wpce_Error('WP_ENV is not set: set WP_ENV=local when this is a local site');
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

        $connect = static function () use ($host, $options, $env, $name): mysqli {
            $db = Wpce_Connection::open($host, $options['db-user'] ?? $env('DB_USER'), $env('DB_PASSWORD'), $name);
            $db->set_charset('utf8mb4'); // the leak check cannot read texts in another one

            return $db;
        };

        return new self($connect(), $connect);
    }

    /**
     * Opens a new connection: the old one can be too old after a long export, or blocked by an answer that nobody read.
     */
    public function reconnect(): void
    {
        if ($this->connect === null) {
            throw new Wpce_Error('this connection cannot be opened again');
        }

        try {
            $this->db->close();
        } catch (Throwable) {
            // it was closed already
        }
        $this->db = ($this->connect)();
        $this->run('SET SESSION lock_wait_timeout=60'); // the server can need a moment to notice the end of the old one
    }

    /**
     * The same value as in the dump when this is the database that the dump was made of.
     *
     * @param string $run
     */
    public function identity(string $run): string
    {
        return Wpce_Connection::identity($this->db, $run);
    }

    /**
     * Only an empty database, a WordPress site or the rest of a stopped import may be emptied.
     */
    public function refuseWrongTarget(): void
    {
        $names = array_map(static fn(array $row): string => (string)$row[0], $this->all('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'));
        if ($names === [] || in_array(self::MARKER, $names, true)) {
            return;
        }
        foreach ($names as $name) {
            $prefix = str_ends_with($name, 'options') ? substr($name, 0, -7) : null;
            if ($prefix !== null && in_array($prefix . 'posts', $names, true) && in_array($prefix . 'users', $names, true)) {
                return;
            }
        }

        throw new Wpce_Error('the local database holds tables, but no WordPress site: empty it by hand when it is the right one');
    }

    public function mark(): void
    {
        $this->run('CREATE TABLE IF NOT EXISTS `' . self::MARKER . '` (id INT)');
    }

    public function unmark(): void
    {
        $this->run('DROP TABLE IF EXISTS `' . self::MARKER . '`');
    }

    public function isMarked(): bool
    {
        return $this->count("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . self::MARKER . "'") > 0;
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
     * Removes every table and view except the marker, so that nothing of an older copy survives.
     */
    public function empty(): void
    {
        $this->run('SET FOREIGN_KEY_CHECKS=0');
        foreach ($this->all('SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE ' . self::OWN_TABLES) as [$name, $type]) {
            $name = str_replace('`', '``', (string)$name);
            $this->run(($type === 'VIEW' ? 'DROP VIEW' : 'DROP TABLE') . " IF EXISTS `$name`");
        }
        if ($this->tables() !== 0) {
            throw new Wpce_Error('the database could not be emptied');
        }
    }

    public function tables(): int
    {
        return $this->count('SELECT COUNT(*) FROM information_schema.TABLES WHERE ' . self::OWN_TABLES);
    }
}
