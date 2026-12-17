<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\CleanExport;

use mysqli_sql_exception;
use Throwable;
use Wpce_Error;

use function array_slice;
use function count;
use function file_exists;
use function filesize;
use function function_exists;
use function fwrite;
use function getenv;
use function ignore_user_abort;
use function in_array;
use function ini_set;
use function is_file;
use function is_link;
use function pcntl_async_signals;
use function pcntl_signal;
use function preg_match;
use function register_shutdown_function;
use function rename;
use function round;
use function str_starts_with;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const SIG_IGN;
use const SIGHUP;
use const SIGINT;
use const SIGTERM;
use const STDERR;

/**
 * The command "wp-clean-export".
 */
final class Cli
{
    private const SITE_FILE = 'config/clean-export.php';

    private const USAGE = <<<'TXT'
wp-clean-export: a WordPress database without personal data

  wp-clean-export pull   [source] [target]   export, check, empty the local database, import, check again
  wp-clean-export export [source] --out=FILE only write the clean dump
  wp-clean-export import FILE [target]       empty the local database and import a clean dump
  wp-clean-export check  [target]            search the local database for addresses

source  --ssh=USER@HOST --path=DIR [--port=N] [--wp="COMMAND"]     DIR is the folder where "wp" works on the server
        --command="COMMAND"                                        or any command that runs: wp eval-file - --skip-wordpress
target  DB_HOST, DB_NAME, DB_USER, DB_PASSWORD from the environment, or --db-host, --db-name, --db-user
        --allow-remote-db                                          when the database host is not this machine
        WP_ENV or WP_ENVIRONMENT_TYPE must name a local site       local, development or dev
both    --site=FILE      the rules of this site; without it config/clean-export.php in the current folder
        --redact=DIR     also look for names in settings and forms, with the model in DIR (see README.md); a warning only
        --report=FILE    also write the messages of the exporter to FILE

TXT;

    /** A dump that must not stay on the disk: it is not finished, or it was only made for the import. */
    private string|null $temporary = null;

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        self::listenForSignals();
        ignore_user_abort(true); // or PHP ends without a clean-up when nobody reads the output any more

        try {
            $action = $argv[0] ?? '';
            [$options, $arguments] = self::options(array_slice($argv, 1));
            $known = in_array($action, ['pull', 'export', 'import', 'check'], true);
            if (!$known || count($arguments) !== ($action === 'import' ? 1 : 0)) {
                fwrite(STDERR, self::USAGE);

                return 2;
            }
            ini_set('memory_limit', '1G');
            $rules = self::rules($options['site'] ?? null);
            if ($action === 'export') {
                $out = $options['out'] ?? throw new Wpce_Error('where to? use --out=FILE');
                if (is_link($out) || (file_exists($out) && !is_file($out))) {
                    throw new Wpce_Error("--out must be a new or a normal file: $out"); // rename() would replace a link or a device
                }
                $this->fetch($options, $rules, "$out.part");
                // Only now: a dump that was there before stays when the export fails.
                if (!rename("$out.part", $out)) {
                    throw new Wpce_Error("this file cannot be written: $out");
                }
                $this->temporary = null;

                return 0;
            }
            $this->fill($action, $arguments[0] ?? null, $options, $rules);

            return 0;
        } catch (Interrupted $e) {
            fwrite(STDERR, 'wp-clean-export: ' . $e->getMessage() . "\n");

            return 130;
        } catch (Throwable $e) {
            // A database error can quote a value, so only its code is shown.
            $message = $e instanceof mysqli_sql_exception ? 'database error ' . $e->getCode() : $e->getMessage();
            fwrite(STDERR, "wp-clean-export: STOPPED: $message\n");

            return 1;
        }
    }

    /**
     * The actions that work on the local database: pull, import and check.
     *
     * @param string                $action
     * @param string|null           $file
     * @param array<string, string> $options
     * @param Rules                 $rules
     */
    private function fill(string $action, string|null $file, array $options, Rules $rules): void
    {
        // Connect first: a wrong password must not cost a long export.
        $database = Database::target($options);
        if ($action === 'pull') {
            $database->refuseWrongTarget();
            $file = tempnam(sys_get_temp_dir(), 'wpce');
            if ($file === false) {
                throw new Wpce_Error('no temporary file could be made');
            }
            $this->fetch($options, $rules, $file);
            $database->reconnect();
        }
        if ($file === null) {
            if ($database->isMarked()) {
                throw new Wpce_Error('the last import into this database was not finished and not checked: run it again');
            }
            $prefix = (string)getenv('DB_PREFIX');
            $prefix = $prefix === '' ? 'wp_' : $prefix;
            $check = LeakCheck::run($database, $prefix, $rules);
        } else {
            $prefix = Dump::verify($file)['prefix'];
            $check = Importer::import($database, $file, $rules);
            echo "import complete\n";
        }
        $check->print();
        if ($check->failed()) {
            throw new Wpce_Error('the leak check failed');
        }
        echo "leak check passed\n";
        if (isset($options['redact'])) {
            NameCheck::print($database, $prefix, $rules, $options['redact']);
        }
    }

    /**
     * @param array<string, string> $options
     * @param Rules                 $rules
     * @param string                $file
     */
    private function fetch(array $options, Rules $rules, string $file): void
    {
        $command = $options['command'] ?? Export::sshCommand($options);
        $this->temporary = $file;
        register_shutdown_function(function (): void {
            if ($this->temporary !== null && is_file($this->temporary)) {
                unlink($this->temporary);
            }
        });
        $info = Export::fetch($command, $rules, $file, $options['report'] ?? null);
        $size = round((int)filesize($file) / 1048576, 1);
        echo "dump complete: {$info['tables']} tables, {$info['rows']} rows, $size MB\n";
    }

    /**
     * A signal becomes an exception, so that every place can clean up. Without the extension pcntl, PHP stops at once: then the
     * marker in the database shows that the import was not finished.
     */
    private static function listenForSignals(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, static function (): void {
                // A second one must not stop the clean-up.
                foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
                    pcntl_signal($signal, SIG_IGN);
                }

                throw new Interrupted('STOPPED: interrupted');
            });
        }
    }

    private static function rules(string|null $file): Rules
    {
        if ($file === null && is_file(self::SITE_FILE)) {
            $file = self::SITE_FILE;
        }
        echo $file === null
            ? 'rules: only the built-in ones, there is no ' . self::SITE_FILE . " in this folder\n"
            : "rules: the built-in ones and $file\n";

        return Rules::load($file);
    }

    /**
     * @param list<string> $argv
     *
     * @return array{array<string, string>, list<string>}
     */
    private static function options(array $argv): array
    {
        $options = [];
        $arguments = [];
        $names = 'ssh|path|port|wp|command|db-host|db-name|db-user|site|report|out|redact';
        foreach ($argv as $argument) {
            if (preg_match("/\\A--($names)=(.+)\\z/s", $argument, $m) === 1) {
                $options[$m[1]] = $m[2];
            } elseif ($argument === '--allow-remote-db') {
                $options['allow-remote-db'] = '1';
            } elseif (str_starts_with($argument, '-')) {
                throw new Wpce_Error("unknown or empty option: $argument");
            } else {
                $arguments[] = $argument;
            }
        }

        return [$options, $arguments];
    }
}
