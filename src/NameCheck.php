<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\CleanExport;

use Wpce_Error;
use Wpce_Serialized;
use Wpce_Text;

use function array_map;
use function array_push;
use function array_values;
use function array_walk_recursive;
use function explode;
use function fwrite;
use function html_entity_decode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_open;
use function rewind;
use function str_contains;
use function stream_get_contents;
use function strip_tags;
use function strtok;
use function tmpfile;
use function trim;

use const ENT_HTML5;
use const ENT_QUOTES;
use const JSON_INVALID_UTF8_SUBSTITUTE;

/**
 * The optional second look: names of people in the texts of settings and forms. Published content is full of public names, so it
 * is not read.
 */
final class NameCheck
{
    private const SCRIPT = __DIR__ . '/../resources/names.mjs';

    /** Table, column, and the name of the place as SQL. */
    private const SOURCES = [
        ['options', 'option_value', "CONCAT('options [', t.option_name, ']')"],
        ['gf_form', 'title', "'gf_form.title'"],
        ['gf_form_meta', 'display_meta', "'gf_form_meta.display_meta'"],
        ['gf_form_meta', 'confirmations', "'gf_form_meta.confirmations'"],
        ['gf_form_meta', 'notifications', "'gf_form_meta.notifications'"],
        ['nf3_action_meta', 'value', "CONCAT('nf3_action_meta [', t.`key`, ']')"],
        ['nf3_field_meta', 'value', "CONCAT('nf3_field_meta [', t.`key`, ']')"],
        ['hustle_modules_meta', 'meta_value', "CONCAT('hustle_modules_meta [', t.meta_key, ']')"],
    ];

    /**
     * Prints the places with a hit. A hit or a failure is only a warning: the database is clean by the checks that count.
     *
     * @param Database $database
     * @param string   $prefix
     * @param Rules    $rules
     * @param string   $folder
     */
    public static function print(Database $database, string $prefix, Rules $rules, string $folder): void
    {
        try {
            $found = self::run($database, $prefix, $rules, $folder);
        } catch (Wpce_Error $e) {
            echo 'WARNING: ' . $e->getMessage() . "\n";

            return;
        }
        echo 'name check: ' . ($found['done'] ?? 0) . " pieces of text\n";
        unset($found['done']);
        foreach ($found as $place => $count) {
            echo "maybe a name: $place ($count)\n";
        }
    }

    /**
     * @param Database $database
     * @param string   $prefix
     * @param Rules    $rules
     * @param string   $folder
     *
     * @return array<string, int> place => hits, and 'done' => number of checked pieces
     */
    private static function run(Database $database, string $prefix, Rules $rules, string $folder): array
    {
        $in = tmpfile();
        $out = tmpfile();
        $err = tmpfile();
        if ($in === false || $out === false || $err === false) {
            throw new Wpce_Error('the name check did not work: no temporary file');
        }
        foreach (self::queries($database, $prefix, $rules) as $sql) {
            foreach ($database->stream($sql) as $row) {
                [$place, $value] = array_values($row);
                foreach (self::texts((string)$value) as $text) {
                    fwrite($in, json_encode([Wpce_Text::mask((string)$place), $text], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
                }
            }
        }
        rewind($in);
        $process = proc_open(['node', self::SCRIPT, $folder], [$in, $out, $err], $pipes);
        $code = $process === false ? 1 : proc_close($process);
        rewind($out);
        $found = [];
        foreach (explode("\n", trim((string)stream_get_contents($out))) as $line) {
            if (str_contains($line, "\t")) {
                [$place, $count] = explode("\t", $line);
                $found[$place] = (int)$count;
            }
        }
        if ($code !== 0 || !isset($found['done'])) {
            rewind($err);
            $message = strtok((string)stream_get_contents($err), "\n");

            throw new Wpce_Error('the name check did not work: ' . ($message === false ? 'no message' : $message));
        }

        return $found;
    }

    /**
     * @param Database $database
     * @param string   $prefix
     * @param Rules    $rules
     *
     * @return list<string>
     */
    private static function queries(Database $database, string $prefix, Rules $rules): array
    {
        $types = implode(',', array_map($database->quote(...), ['', ...$rules->settingsPostTypes()]));
        $queries = ["SELECT CONCAT('postmeta (', p.post_type, ') [', t.meta_key, ']'), t.meta_value FROM `{$prefix}postmeta` t
            JOIN `{$prefix}posts` p ON p.ID = t.post_id WHERE p.post_type IN ($types)"];
        foreach (['post_title', 'post_content', 'post_excerpt'] as $column) {
            $queries[] = "SELECT CONCAT('posts.$column (', t.post_type, ')'), t.`$column` FROM `{$prefix}posts` t WHERE t.post_type IN ($types)";
        }
        $known = array_map(
            static fn(array $row): string => implode('.', $row),
            $database->all('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'),
        );
        foreach (self::SOURCES as [$table, $column, $place]) {
            if (in_array("$prefix$table.$column", $known, true)) { // not each site has these plugins
                $queries[] = "SELECT $place, t.`$column` FROM `$prefix$table` t";
            }
        }

        return $queries;
    }

    /**
     * The texts for people inside a value: no markup, no keys, no addresses of files.
     *
     * @param string $value
     *
     * @return list<string>
     */
    private static function texts(string $value): array
    {
        if (!Wpce_Serialized::looks_like($value)) {
            return self::plainTexts($value);
        }
        $texts = [];
        Wpce_Serialized::map($value, static function (string $s) use (&$texts): string {
            array_push($texts, ...self::plainTexts($s));

            return $s;
        });

        return $texts;
    }

    /**
     * @param string $value
     *
     * @return list<string>
     */
    private static function plainTexts(string $value): array
    {
        $tree = in_array($value[0] ?? '', ['{', '['], true) ? json_decode($value, true) : null;
        if (is_array($tree)) {
            $texts = [];
            array_walk_recursive($tree, static function (mixed $leaf) use (&$texts): void {
                if (is_string($leaf)) {
                    array_push($texts, ...self::plainTexts($leaf));
                }
            });

            return $texts;
        }
        $value = (string)preg_replace('#<(style|script)\b.*?</\1>|</(?:p|div|li|td|h\d)>|<br[^>]*>#is', "\n", $value);
        $value = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5));

        return preg_match('/\p{Lu}\p{Ll}/u', $value) === 1 ? [$value] : [];
    }
}
