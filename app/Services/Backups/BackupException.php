<?php

namespace App\Services\Backups;

use RuntimeException;

/**
 * Something a backup or a restore cannot go on with, in words for whoever
 * looks after the server.
 */
class BackupException extends RuntimeException {}
