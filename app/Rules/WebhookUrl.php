<?php

namespace App\Rules;

use App\Services\Webhooks\WebhookAddress;
use App\Services\Webhooks\WebhookException;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An address Hub may call. A name that does not resolve yet is accepted: the
 * DNS may come after, and every delivery checks again.
 */
class WebhookUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            app(WebhookAddress::class)->parse((string) $value);
        } catch (WebhookException $e) {
            $fail($e->getMessage());
        }
    }
}
