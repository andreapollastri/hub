<?php

namespace App\Services\Webhooks;

use RuntimeException;

/**
 * An address Hub does not call. The message is for whoever wrote it.
 */
class WebhookException extends RuntimeException {}
