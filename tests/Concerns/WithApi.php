<?php

namespace Tests\Concerns;

use App\Enums\TokenAccess;
use App\Models\AccessToken;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Asks the API as a person who sends a token.
 */
trait WithApi
{
    protected function api(User $as, string $method, string $path, array $data = [], TokenAccess $access = TokenAccess::Api): TestResponse
    {
        return $this->withToken(AccessToken::issue($as, 'test', null, $access)[1])->json($method, '/api/v1/'.ltrim($path, '/'), $data);
    }

    /** With a token that opens everything. */
    protected function fullApi(User $as, string $method, string $path, array $data = []): TestResponse
    {
        return $this->api($as, $method, $path, $data, TokenAccess::Full);
    }
}
