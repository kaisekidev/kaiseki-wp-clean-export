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
     * Empties the database, imports a verified dump, checks the result. When a step fails or is interrupted, the database ends up
     * empty. When even that is not possible (a hard kill), the marker stays and "check" refuses the database.
     *
     * @param Database $database
     * @param string   $file
     * @param Rules    $rules
     */
    public static function import(Database $database, string $file, Rules $rules): LeakCheck
    {
        $info = Dump::verify($file);
        $database->refuseWrongTarget();
        if ($database->identity($info['run']) === $info['source']) {
            throw new Wpce_Error('the local database is the one that the dump was made of');
        }

        $check = null;

        try {
            $database->mark();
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
                throw new Wpce_Error('the leak check failed');
            }
            $database->unmark();

            return $check;
        } catch (Throwable $e) {
            try {
                $database->reconnect(); // the old connection can be in the middle of an answer
                $database->empty();
                $database->unmark();
                $state = 'The database is empty now.';
            } catch (Throwable) {
                $state = 'The database could NOT be emptied: do it by hand.';
            }
            $check?->print(); // only now: nobody may read the output any more
            if ($e instanceof Interrupted) {
                throw new Interrupted($e->getMessage() . ". $state");
            }
            // A database error can quote a value, so only its code is shown.
            $reason = $e instanceof Wpce_Error ? $e->getMessage() : 'the import failed (database error ' . $e->getCode() . ')';

            throw new Wpce_Error("$reason. $state");
        }
    }
}
