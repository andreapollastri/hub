<?php

namespace App\Services\Pipelines\Executors;

use RuntimeException;

/**
 * A job that could not be set up: no Docker, an image that does not build,
 * a service that never got ready. The message is shown in the log of the job.
 */
class ExecutorException extends RuntimeException {}
