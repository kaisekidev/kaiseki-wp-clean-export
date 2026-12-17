<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\CleanExport;

use Wpce_Accounts;
use Wpce_Matcher;
use Wpce_Text;

use function array_map;
use function implode;
use function in_array;
use function ksort;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Looks at every text column for addresses, and at the users for anything that still opens an account.
 */
final class LeakCheck
{
    private const TEXT_COLUMNS = "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND DATA_TYPE IN ('char','varchar','tinytext','text','mediumtext','longtext','json','enum','set','binary','varbinary','tinyblob','blob','mediumblob','longblob')";

    /** @var array<string, int> place => hits that must not be there */
    private array $leaks = [];

    /** @var array<string, int> place => hits in published content, which may name addresses */
    private array $public = [];

    private readonly Wpce_Accounts $accounts;
    private readonly Wpce_Matcher $allowed;

    private function __construct(
        private readonly Database $database,
        private readonly string $prefix,
        private readonly Rules $rules,
    ) {
        $this->accounts = new Wpce_Accounts($rules->list('keep_accounts'));
        $this->allowed = new Wpce_Matcher($rules->list('emails_allowed'), $prefix);
    }

    public static function run(Database $database, string $prefix, Rules $rules): self
    {
        $check = new self($database, $prefix, $rules);
        $columns = [];
        foreach ($database->all(self::TEXT_COLUMNS) as [$table, $column]) {
            $columns[(string)$table][] = (string)$column;
        }
        foreach ($columns as $table => $list) {
            $check->table($table, $list);
        }
        $check->users();
        ksort($check->leaks);
        ksort($check->public);

        return $check;
    }

    public function failed(): bool
    {
        return $this->leaks !== [];
    }

    public function print(): void
    {
        foreach ($this->leaks as $place => $count) {
            echo "LEAK: $place ($count)\n";
        }
        foreach ($this->public as $place => $count) {
            echo "in published content: $place ($count)\n";
        }
    }

    /**
     * @param int|string   $table
     * @param list<string> $columns
     */
    private function table(int|string $table, array $columns): void
    {
        $table = (string)$table; // PHP turns the name "123" into a number when it is a key
        $name = str_starts_with($table, $this->prefix) ? substr($table, strlen($this->prefix)) : $table;
        $select = implode(',', array_map(static fn(string $c): string => "t.`$c`", $columns));
        $join = '';
        if ($name === 'postmeta') {
            $select .= ', p.post_type AS wpce_type';
            $join = "LEFT JOIN `{$this->prefix}posts` p ON p.ID = t.post_id";
        }
        foreach ($this->database->stream("SELECT $select FROM `$table` t $join") as $row) {
            $type = $name === 'posts' ? $row['post_type'] ?? null : $row['wpce_type'] ?? null;
            unset($row['wpce_type']);
            $public = $type !== null
                ? $this->rules->postType($type) === 'content'
                : in_array($name, ['terms', 'termmeta', 'term_taxonomy'], true);
            foreach ($row as $column => $value) {
                if ($this->isAccountPlace("$name.$column") && $this->accounts->keeps($value)) {
                    continue;
                }
                foreach (self::addresses((string)$value) as $address) {
                    if (!$this->isExpected("$name.$column", $address)) {
                        $this->hit(self::place($name, $column, $row), $public || $this->allowed->decide("$name.$column") === 'keep');
                    }
                }
            }
        }
    }

    /**
     * @param string $value
     *
     * @return list<string>
     */
    private static function addresses(string $value): array
    {
        // Cheap test first: an address needs one of these.
        if (preg_match('/@|%40|&#0?64;|&commat;/i', $value) !== 1) {
            return [];
        }
        if (preg_match_all(Wpce_Text::MAIL, $value, $m) === false) {
            preg_match_all('/[\w.%+\-]+@[\w\-]+(?:\.[\w\-]+)+/', $value, $m); // not valid UTF-8
        }

        return array_map(static fn(string $a): string => (string)preg_replace('/%40|&#0?64;|&commat;/i', '@', $a), $m[0]);
    }

    /**
     * A made-up address, or the address of an account that stays, in a place where accounts have their address.
     *
     * @param string $place
     * @param string $address
     */
    private function isExpected(string $place, string $address): bool
    {
        return preg_match('/@example\.invalid\z/i', $address) === 1
            || ($this->isAccountPlace($place) && $this->accounts->keeps($address));
    }

    private function isAccountPlace(string $place): bool
    {
        return preg_match('/\A(?:(?:users|usermeta)\..*|comments\.comment_author_email)\z/', $place) === 1;
    }

    /**
     * @param string                     $name
     * @param string                     $column
     * @param array<string, string|null> $row
     */
    private static function place(string $name, string $column, array $row): string
    {
        $key = match (true) {
            $name === 'postmeta' && $column === 'meta_value' => $row['meta_key'] ?? null,
            $name === 'options' => $row['option_name'] ?? null,
            default => null,
        };

        return "$name.$column" . ($key !== null ? ' [' . Wpce_Text::mask($key) . ']' : '');
    }

    private function users(): void
    {
        $sql = "SELECT ID, user_login, user_pass, user_email, user_activation_key FROM `{$this->prefix}users`";
        foreach ($this->database->all($sql) as [$id, $login, $password, $email, $key]) {
            $isMadeUp = $password === '!' && $email === "user$id@example.invalid" && $login === "user$id";
            if (!$isMadeUp && !$this->accounts->keeps($email)) {
                $this->hit('users: an account that is not made up and not in keep_accounts', false);
            }
            if ($key !== '') {
                $this->hit('users.user_activation_key', false);
            }
        }
        $secrets = "SELECT COUNT(*) FROM `{$this->prefix}usermeta` WHERE meta_key IN ('session_tokens', '_application_passwords')";
        for ($n = $this->database->count($secrets); $n > 0; $n--) {
            $this->hit('usermeta: login secrets', false);
        }
    }

    private function hit(string $place, bool $public): void
    {
        if ($public) {
            $this->public[$place] = ($this->public[$place] ?? 0) + 1;
        } else {
            $this->leaks[$place] = ($this->leaks[$place] ?? 0) + 1;
        }
    }
}
