<?php

namespace App\Services\Packages;

use RuntimeException;

/**
 * The registry will not serve what was asked. The message is written for the
 * person who reads the output of Composer or npm.
 */
class Refused extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
