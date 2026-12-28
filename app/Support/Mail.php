<?php

namespace App\Support;

/**
 * Whether this Hub can send email. A new one writes its messages in a log
 * nobody reads, and then a link has to be shown instead of sent.
 */
final class Mail
{
    public static function works(): bool
    {
        $mailer = (string) config('mail.default');

        return ! in_array(config("mail.mailers.{$mailer}.transport"), [null, 'log'], true);
    }
}
