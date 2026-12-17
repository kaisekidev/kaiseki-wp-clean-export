<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\CleanExport;

use Throwable;
use Wpce_Error;

/**
 * Fills the local database with a clean dump.
 */
final class Importer
{
    /**
     * Empties the database, imports a verified dump, checks the result. When a step fails, the database ends up empty.
     *
     * @param Database $database
     * @param string   $file
     * @param Rules    $rules
     */
    public static function import(Database $database, string $file, Rules $rules): LeakCheck
    {
        $info = Dump::verify($file);

        try {
            $database->empty();
            $database->run('SET autocommit=0');
            foreach (Dump::statements($file) as $statement) {
                $database->run($statement);
            }
            $database->run('COMMIT');
            $database->run('SET autocommit=1');
            $tables = $database->tables();
            if ($tables !== $info['tables']) {
                throw new Wpce_Error("expected {$info['tables']} tables after the import, found $tables");
            }
            $check = LeakCheck::run($database, $info['prefix'], $rules);
            if ($check->failed()) {
                $check->print();

                throw new Wpce_Error('the leak check failed');
            }

            return $check;
        } catch (Throwable $e) {
            try {
                $database->run('ROLLBACK');
                $database->empty();
                $state = 'The database is empty now.';
            } catch (Throwable) {
                $state = 'The database could NOT be emptied: do it by hand.';
            }
            // A database error can quote a value, so only its code is shown.
            $reason = $e instanceof Wpce_Error ? $e->getMessage() : 'the import failed (database error ' . $e->getCode() . ')';

            throw new Wpce_Error("$reason. $state");
        }
    }
}
