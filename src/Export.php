<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\CleanExport;

use Wpce_Error;

use function base64_encode;
use function bin2hex;
use function chmod;
use function escapeshellarg;
use function feof;
use function fgets;
use function file_get_contents;
use function fopen;
use function fwrite;
use function is_file;
use function json_encode;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function rewind;
use function str_replace;
use function str_starts_with;
use function stream_select;
use function substr;
use function tmpfile;
use function umask;

use const JSON_THROW_ON_ERROR;
use const STDERR;

/**
 * Sends the exporter to the server and receives the clean dump.
 */
final class Export
{
    private const EXPORTER = __DIR__ . '/../server/export.php';

    /**
     * @param array<string, string> $options
     */
    public static function sshCommand(array $options): string
    {
        if (!isset($options['ssh'], $options['path'])) {
            throw new Wpce_Error('no source: use --ssh and --path, or --command');
        }
        // "~/" must reach the remote shell without quotes.
        $path = str_starts_with($options['path'], '~/')
            ? '~/' . escapeshellarg(substr($options['path'], 2))
            : escapeshellarg($options['path']);
        $remote = "cd $path && " . ($options['wp'] ?? 'wp') . ' eval-file - --skip-wordpress --skip-packages';
        // "exec": ssh takes the place of the shell, so that a stop ends it and not only the shell.
        $port = isset($options['port']) ? ' -p ' . escapeshellarg($options['port']) : '';

        return "exec ssh -C$port -- " . escapeshellarg($options['ssh']) . ' ' . escapeshellarg($remote);
    }

    /**
     * Runs the exporter with the given shell command and leaves a verified dump in $file.
     *
     * @param string      $command
     * @param Rules       $rules
     * @param string      $file
     * @param string|null $report
     *
     * @return array{prefix: string, tables: int, rows: int, run: string, source: string}
     */
    public static function fetch(string $command, Rules $rules, string $file, string|null $report): array
    {
        $run = bin2hex(random_bytes(8));
        $payload = base64_encode(json_encode(['rules' => $rules->all(), 'run' => $run], JSON_THROW_ON_ERROR));
        $script = tmpfile();
        $old = umask(0077); // only this user may read the dump
        $dump = fopen($file, 'w');
        $log = $report !== null ? fopen($report, 'w') : null;
        umask($old);
        if ($script === false || $dump === false || $log === false) {
            throw new Wpce_Error('a local file could not be written');
        }
        chmod($file, 0600);
        if ($report !== null && is_file($report)) {
            chmod($report, 0600);
        }
        fwrite($script, str_replace('@@WPCE_PAYLOAD@@', $payload, (string)file_get_contents(self::EXPORTER)));
        rewind($script);
        $process = proc_open($command, [$script, $dump, ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new Wpce_Error('the export could not be started');
        }

        try {
            while (!feof($pipes[2])) {
                // fgets() alone would hold back a signal until the server says something.
                $ready = [$pipes[2]];
                $none = null;
                if (@stream_select($ready, $none, $none, 1) < 1 || ($line = fgets($pipes[2])) === false) {
                    continue;
                }
                fwrite(STDERR, $line);
                if ($log !== null) {
                    fwrite($log, $line);
                }
            }
        } catch (Interrupted $e) {
            proc_terminate($process); // or PHP waits for the end of the export

            throw $e;
        }
        $exit = proc_close($process);
        if ($exit !== 0) {
            throw new Wpce_Error("the export failed (exit code $exit)");
        }

        return Dump::verify($file, $run);
    }
}
