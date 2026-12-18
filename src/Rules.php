<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\CleanExport;

use Wpce_Error;
use Wpce_Parts;

use function array_diff;
use function array_filter;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_merge;
use function array_replace;
use function array_values;
use function dirname;
use function fwrite;
use function implode;
use function in_array;
use function is_array;
use function is_file;
use function json_encode;
use function preg_match;
use function realpath;
use function register_shutdown_function;
use function str_contains;
use function trim;

use const STDERR;

/**
 * The built-in rules together with those of the site.
 *
 * A mistake in the file of the site stops the run: a rule that is silently ignored would look like a rule that works.
 */
final class Rules
{
    /** The parts of a site file and their form: a plain list, names with a rule, or lists per post type or taxonomy. */
    private const PARTS = [
        'keep_accounts' => 'list',
        'tables' => 'map',
        'post_types' => 'map',
        'post_statuses' => 'list',
        'postmeta' => 'groups',
        'postmeta_parts' => 'map',
        'usermeta' => 'list',
        'public_authors' => 'map',
        'comment_types' => 'list',
        'commentmeta' => 'list',
        'taxonomies' => 'map',
        'termmeta' => 'groups',
        'options' => 'list',
        'disable_plugins' => 'list',
        'emails_allowed' => 'list',
    ];

    private const CORE_TABLES = [
        'users', 'usermeta', 'posts', 'postmeta', 'comments', 'commentmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'options',
    ];

    /** A domain, or a whole address. A "*" is allowed in an address, but here it would look like a wildcard. */
    private const ACCOUNT = '/\A(?:[a-z0-9.!#$%&\'+\/=?^_`{|}~\-]+@)?(?:[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?\.)+[a-z](?:[a-z0-9\-]*[a-z0-9])\z/i';

    private const COLUMNS = '/\A(?:!|post:)?[\w\-]+~?(?: (?:!|post:)?[\w\-]+~?)*\z/';

    private static bool $isLoading = false;

    /**
     * @param array<string, array<array-key, mixed>> $rules
     */
    private function __construct(private readonly array $rules)
    {
    }

    public static function load(string|null $siteFile): self
    {
        if ($siteFile === null) {
            return self::builtIn();
        }
        $path = realpath($siteFile);
        if ($path === false || !is_file($path)) {
            throw new Wpce_Error("site file not found: $siteFile");
        }
        // A file with the usual "if (!defined('ABSPATH')) { exit; }" would end this command without an error.
        self::$isLoading = true;
        register_shutdown_function(static function (): void {
            if (self::$isLoading) {
                fwrite(STDERR, "wp-clean-export: STOPPED: the site file ended the command, remove \"exit\" from it\n");
                exit(1);
            }
        });

        try {
            $site = require $path;
        } finally {
            self::$isLoading = false;
        }
        if (!is_array($site)) {
            throw new Wpce_Error('the site file must return an array');
        }

        return self::builtIn()->with($site);
    }

    public static function builtIn(): self
    {
        /** @var array<string, array<array-key, mixed>> $rules */
        $rules = require dirname(__DIR__) . '/resources/rules.php';

        return new self($rules);
    }

    /**
     * Adds the rules of a site. The later rule wins, so the site wins over the built-in rules.
     *
     * @param array<array-key, mixed> $site
     */
    public function with(array $site): self
    {
        $rules = $this->rules;
        foreach ($site as $part => $value) {
            $part = (string)$part;
            $form = self::PARTS[$part] ?? throw new Wpce_Error("unknown part in the site file: $part");
            if (!is_array($value)) {
                throw new Wpce_Error("$part: write an array");
            }
            if ($form === 'list') {
                $value = self::names($part, $value);
            } elseif ($form === 'groups') {
                foreach ($value as $group => $patterns) {
                    if (!is_array($patterns)) {
                        throw new Wpce_Error("$part: write the keys per group, '*' => [...] for all");
                    }
                    $known = $rules[$part][$group] ?? [];
                    $value[$group] = array_merge(is_array($known) ? $known : [], self::names("$part, $group", $patterns));
                }
            }
            // array_merge() would give a new number to a name like "404".
            $rules[$part] = $form === 'list' ? array_merge($rules[$part] ?? [], $value) : array_replace($rules[$part] ?? [], $value);
        }
        $merged = new self($rules);
        $merged->check($site);

        return $merged;
    }

    /**
     * @return array<string, array<array-key, mixed>>
     */
    public function all(): array
    {
        return $this->rules;
    }

    /**
     * @param string $part
     *
     * @return list<string>
     */
    public function list(string $part): array
    {
        return array_values(array_filter($this->rules[$part] ?? [], is_string(...)));
    }

    /**
     * What happens to a post type: content, settings or skip. Null when no rule names it.
     *
     * @param string $type
     */
    public function postType(string $type): string|null
    {
        $rule = $this->rules['post_types'][$type] ?? null;

        return \is_string($rule) ? $rule : null;
    }

    /**
     * @return list<string>
     */
    public function settingsPostTypes(): array
    {
        return array_map(strval(...), array_keys($this->rules['post_types'] ?? [], 'settings', true));
    }

    /**
     * Checks what the site wrote. The rules of this object are the merged ones: a site can add keys to a built-in post type.
     *
     * @param array<array-key, mixed> $site
     */
    private function check(array $site): void
    {
        foreach (self::part($site, 'keep_accounts') as $entry) {
            if (!\is_string($entry) || preg_match(self::ACCOUNT, $entry) !== 1) {
                throw new Wpce_Error('keep_accounts: write a domain (agency.example) or a whole address (anna@client.example). Not allowed: ' . json_encode($entry));
            }
        }
        foreach (self::part($site, 'tables') as $name => $rule) {
            self::plainName('tables', $name);
            if (in_array($name, self::CORE_TABLES, true)) {
                throw new Wpce_Error("the table $name has fixed rules: use postmeta, usermeta, options, taxonomies and so on");
            }
            // One word alone is more likely a misspelled "structure" than a table with one known column.
            $isRule = \is_string($rule) && preg_match(self::COLUMNS, $rule) === 1
                && (str_contains($rule, ' ') || in_array($rule, ['structure', 'id', 'ID', 'meta_key', 'stopword'], true));
            if (!$isRule) {
                throw new Wpce_Error("table $name: write 'structure' or the list of columns, with one space between them");
            }
        }
        foreach (['post_types' => ['content', 'settings', 'skip'], 'taxonomies' => ['keep', 'fake', 'skip']] as $part => $allowed) {
            foreach (self::part($site, $part) as $name => $rule) {
                self::plainName($part, $name);
                if (!in_array($rule, $allowed, true)) {
                    throw new Wpce_Error("$part, $name: use one of " . implode(', ', $allowed));
                }
            }
        }
        foreach (array_keys(self::part($site, 'postmeta')) as $type) {
            if ($type !== '*') {
                $this->exportedType('postmeta', (string)$type);
            }
        }
        foreach (array_keys(self::part($site, 'termmeta')) as $taxonomy) {
            if ($taxonomy !== '*' && !in_array($this->rules['taxonomies'][$taxonomy] ?? null, ['keep', 'fake'], true)) {
                throw new Wpce_Error("termmeta, $taxonomy: no rule in taxonomies exports this taxonomy");
            }
        }
        if (isset($site['public_authors'])) {
            $this->checkAuthors(self::part($site, 'public_authors'));
        }
        foreach (self::part($site, 'postmeta_parts') as $key => $parts) {
            if (preg_match('#\A([^/]+)/[^*]+\z#s', (string)$key, $m) !== 1 || !is_array($parts) || !array_is_list($parts)) {
                throw new Wpce_Error("postmeta_parts: write 'post_type/key' => [parts to keep], without * in the key");
            }
            $this->exportedType('postmeta_parts', $m[1]);
            foreach ($parts as $part) {
                if (!\is_string($part) || !Wpce_Parts::valid($part)) {
                    throw new Wpce_Error("postmeta_parts, $key: cannot read the part " . json_encode($part));
                }
            }
        }
    }

    /**
     * The post types whose authors the site shows, and the user meta keys of these authors. A post type must be exported unchanged.
     *
     * @param array<array-key, mixed> $authors
     */
    private function checkAuthors(array $authors): void
    {
        $types = $authors['post_types'] ?? null;
        if (array_diff(array_keys($authors), ['post_types', 'usermeta']) !== [] || !is_array($types) || $types === []) {
            throw new Wpce_Error("public_authors: write 'post_types' => [the post types that show their author] and, when needed, 'usermeta' => [keys]");
        }
        foreach (self::names('public_authors, post_types', $types) as $type) {
            self::plainName('public_authors, post_types', $type);
            if ($this->postType($type) !== 'content') {
                throw new Wpce_Error("public_authors, $type: no rule in post_types exports this post type as content");
            }
        }
        $keys = $authors['usermeta'] ?? [];
        self::names('public_authors, usermeta', is_array($keys) ? $keys : throw new Wpce_Error('public_authors, usermeta: write a plain list'));
    }

    /**
     * @param array<array-key, mixed> $site
     * @param string                  $part
     *
     * @return array<array-key, mixed>
     */
    private static function part(array $site, string $part): array
    {
        $value = $site[$part] ?? [];

        return is_array($value) ? $value : [];
    }

    private function exportedType(string $part, string $type): void
    {
        if (!in_array($this->postType($type), ['content', 'settings'], true)) {
            throw new Wpce_Error("$part, $type: no rule in post_types exports this post type");
        }
    }

    /**
     * Tables, post types and taxonomies have no wildcard: a name with one would match nothing.
     *
     * @param string     $part
     * @param int|string $name
     */
    private static function plainName(string $part, int|string $name): void
    {
        if (preg_match('/[*!{\s]/', (string)$name) === 1) {
            throw new Wpce_Error("$part: write the whole name, not " . json_encode($name));
        }
    }

    /**
     * @param string                  $part
     * @param array<array-key, mixed> $names
     *
     * @return list<string>
     */
    private static function names(string $part, array $names): array
    {
        if (!array_is_list($names)) {
            throw new Wpce_Error("$part: write a plain list");
        }
        $list = [];
        foreach ($names as $name) {
            // "*" alone would keep everything, and "!*" would silence the report. Only a comment type can be empty.
            $isEmpty = \is_string($name) && trim($name, '*! ') === '';
            if (!\is_string($name) || ($isEmpty && !($name === '' && $part === 'comment_types'))) {
                throw new Wpce_Error("$part: not allowed: " . json_encode($name));
            }
            $list[] = $name;
        }

        return $list;
    }
}
