<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * What people write in a pull request, as HTML that cannot do anything: tags
 * they write are shown as text, and a link goes to a page or to an address.
 */
final class Markdown
{
    public static function html(?string $text): string
    {
        return $text === null || trim($text) === '' ? '' : trim((string) Str::markdown($text, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
            'renderer' => ['soft_break' => "<br>\n"],
        ]));
    }
}
