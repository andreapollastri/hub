<?php

namespace App\Services\Webhooks;

use RuntimeException;

/** A webhook that cannot be delivered, with the reason in words for the people of the project. */
final class WebhookException extends RuntimeException {}
