<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller as BaseController;
use Illuminate\Http\Request;

abstract class Controller extends BaseController
{
    /** Items in a page of a list: ?per_page=, 50 without it and 100 at most. */
    protected function perPage(Request $request): int
    {
        return $request->validate(['per_page' => ['integer', 'min:1', 'max:100']])['per_page'] ?? 50;
    }
}
