<?php

namespace App\Services\Deployments;

use RuntimeException;

/**
 * What a server answered when it did not do what Hub asked, in words for the
 * person who reads the page.
 */
class CipiException extends RuntimeException
{
    /**
     * @param  int  $status  the HTTP status, 0 when no answer came
     */
    public function __construct(string $message, public readonly int $status = 0)
    {
        parent::__construct($message);
    }

    /** Worth asking again in a moment: nobody answered, or the server was busy. */
    public function isPassing(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 502;
    }
}
