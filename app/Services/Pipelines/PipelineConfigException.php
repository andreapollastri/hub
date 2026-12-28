<?php

namespace App\Services\Pipelines;

use RuntimeException;

/**
 * A .hub.yml that cannot be run, with every problem found in it.
 */
class PipelineConfigException extends RuntimeException
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode("\n", $problems));
    }
}
