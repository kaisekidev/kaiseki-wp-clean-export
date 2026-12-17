<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\CleanExport;

use Wpce_Error;
use Wpce_Exporter;

use function fgets;
use function fopen;
use function hash_equals;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_file;
use function preg_match;
use function preg_quote;
use function rtrim;
use function str_starts_with;

/**
 * The file format of a clean dump: a header, one statement per line, and an end line with a checksum.
 */
final class Dump
{
    /**
     * Checks header, end line, checksum and the form of every line.
     *
     * @param string           $file
     * @param string|null|null $run
     *
     * @return array{prefix: string, tables: int, rows: int, run: string, source: string}
     */
    public static function verify(string $file, string|null $run = null): array
    {
        $in = is_file($file) ? fopen($file, 'r') : false;
        if ($in === false) {
            throw new Wpce_Error("this file cannot be read: $file");
        }
        $first = (string)fgets($in);
        $header = '/\A' . preg_quote(Wpce_Exporter::HEADER, '/') . ' \| tool \S+ \| run ([0-9a-f]*) \| prefix (\w+) \| source ([0-9a-f]{64}) \| \S+\n\z/';
        if (preg_match($header, $first, $h) !== 1) {
            throw new Wpce_Error('this file was not made by wp-clean-export');
        }
        if ($run !== null && $h[1] !== $run) {
            throw new Wpce_Error('this dump belongs to another run');
        }
        $hash = hash_init('sha256');
        hash_update($hash, $first);
        while (($line = fgets($in)) !== false) {
            if (str_starts_with($line, Wpce_Exporter::TRAILER)) {
                if (preg_match('/ \| tables (\d+) \| rows (\d+) \| sha256 ([0-9a-f]{64})\n\z/', $line, $t) !== 1) {
                    break;
                }
                if (fgets($in) !== false) {
                    throw new Wpce_Error('there is data behind the end of the dump');
                }
                if (!hash_equals(hash_final($hash), $t[3])) {
                    throw new Wpce_Error('the checksum of the dump is wrong');
                }

                return ['prefix' => $h[2], 'tables' => (int)$t[1], 'rows' => (int)$t[2], 'run' => $h[1], 'source' => $h[3]];
            }
            if (preg_match('/\A(?:SET |CREATE TABLE |INSERT INTO ).*;\n\z/s', $line) !== 1) {
                break;
            }
            hash_update($hash, $line);
        }

        throw new Wpce_Error('the dump is cut off or damaged');
    }

    /**
     * The statements of a dump that was verified before.
     *
     * @param string $file
     *
     * @return iterable<string>
     */
    public static function statements(string $file): iterable
    {
        $in = fopen($file, 'r');
        if ($in === false) {
            throw new Wpce_Error("this file cannot be read: $file");
        }
        while (($line = fgets($in)) !== false) {
            if (!str_starts_with($line, '--')) {
                yield rtrim($line, ";\n");
            }
        }
    }
}
