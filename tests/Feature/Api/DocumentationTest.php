<?php

namespace Tests\Feature\Api;

use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * docs/api.md lists every address of the API, and none that is not there.
 */
class DocumentationTest extends TestCase
{
    public function test_the_page_about_the_api_has_all_of_it(): void
    {
        $page = str_replace('…', '/repositories/{}/{}', (string) preg_replace('/\{[^}"]*\}/', '{}', file_get_contents(base_path('docs/api.md'))));
        preg_match_all('/`(GET|POST|PUT|DELETE) ([^`?\s]+)[^`]*`/', $page, $written, PREG_SET_ORDER);
        $written = array_map(fn (array $match) => $match[1].' '.$match[2], $written);

        $there = collect(app('router')->getRoutes()->getRoutes())->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/v1/'))
            ->map(fn (Route $route) => $route->methods()[0].' '.preg_replace('/\{[^}]*\}/', '{}', substr($route->uri(), strlen('api/v1'))))->push('GET /user')->unique()->values()->all();

        $this->assertSame([], array_values(array_diff($there, $written, ['GET /user'])), 'Not in docs/api.md');
        $this->assertSame([], array_values(array_diff($written, $there)), 'In docs/api.md only');
        $this->assertSame(array_values(array_unique($written)), $written, 'Written twice');
    }
}
