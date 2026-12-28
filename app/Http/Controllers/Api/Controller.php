<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller as BaseController;
use Illuminate\Http\Request;

abstract class Controller extends BaseController
{
    /** What a list holds when nobody asks for pages: everything, on nearly every server. */
    protected const ALL = 1000;

    /** Items in a page of a list: ?per_page=, 100 at most. */
    protected function perPage(Request $request, int $default = 50): int
    {
        return $request->validate(['per_page' => ['integer', 'min:1', 'max:100']])['per_page'] ?? $default;
    }
}
