<?php

namespace App\Support;

use Illuminate\Database\SQLiteConnection as BaseConnection;
use PDOException;

/**
 * SQLite with several processes that write: the pages, the worker and the
 * runners of the pipelines.
 *
 * A transaction that reads first and writes later is refused at once
 * ("database is locked") when another one does the same, whatever the time
 * it is ready to wait. One that says from the start that it will write waits
 * for its turn. Laravel can ask for that from PHP 8.4 ("transaction_mode");
 * here is the same for PHP 8.3, with a write that changes nothing.
 */
class SQLiteConnection extends BaseConnection
{
    protected function executeBeginTransactionStatement()
    {
        parent::executeBeginTransactionStatement();

        if (PHP_VERSION_ID >= 80400) {
            return;
        }

        try {
            $this->getPdo()->exec('DELETE FROM sqlite_sequence WHERE 0');
        } catch (PDOException $e) {
            // SQLite makes the table with the first one that counts its rows: a new database does not have it yet
            if (! str_contains($e->getMessage(), 'no such table')) {
                $this->getPdo()->rollBack();

                throw $e;
            }
        }
    }
}
