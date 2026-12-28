<?php

namespace Tests\Feature;

use App\Enums\TokenAccess;
use App\Models\AccessToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TokenLevelsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_tick_for_the_api_becomes_a_level_and_back(): void
    {
        $user = User::factory()->create();
        AccessToken::issue($user, 'laptop');
        AccessToken::issue($user, 'cipi', access: TokenAccess::Api);
        $migration = require database_path('migrations/2026_12_29_000001_add_token_access_and_webhook_branch.php');

        $migration->down();
        $this->assertEquals(['laptop' => 0, 'cipi' => 1], DB::table('access_tokens')->pluck('api', 'name')->all());

        $migration->up();
        $this->assertSame(['laptop' => 'git', 'cipi' => 'api'], DB::table('access_tokens')->pluck('access', 'name')->all());
    }
}
