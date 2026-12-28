<?php

namespace App\Services\Packages;

use RuntimeException;

/**
 * The public registry could not be reached, or answered something unusable.
 */
class UpstreamException extends RuntimeException {}
