<?php

namespace Tests\Feature\Pipelines;

use App\Enums\ProjectRole;
use App\Models\Project;
use App\Models\Secret;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\WithPipelines;
use Tests\TestCase;

class SecretTest extends TestCase
{
    use RefreshDatabase, WithPipelines;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPipelines();
    }

    public function test_only_owners_and_maintainers_reach_the_secrets(): void
    {
        foreach ([ProjectRole::Developer, ProjectRole::Reporter] as $role) {
            $user = $this->member($role);

            $this->actingAs($user)->get('/projects/shop/secrets')->assertForbidden();
            $this->actingAs($user)->post('/projects/shop/secrets', ['name' => 'API_KEY', 'value' => 'x'])->assertForbidden();
        }

        $this->actingAs($this->member(ProjectRole::Maintainer))->get('/projects/shop/secrets')->assertOk();
        $this->assertSame(0, Secret::count());
    }

    public function test_a_secret_is_stored_encrypted_and_never_sent_back(): void
    {
        $owner = $this->member(ProjectRole::Owner);

        $this->actingAs($owner)->post('/projects/shop/secrets', ['name' => 'STRIPE_KEY', 'value' => 'the-first-value'])->assertRedirect()->assertSessionHasNoErrors();

        $stored = DB::table('secrets')->sole();
        $this->assertStringNotContainsString('the-first-value', $stored->value);
        $this->assertSame('the-first-value', Secret::sole()->value);

        $response = $this->actingAs($owner)->get('/projects/shop/secrets')->assertInertia(fn (Assert $page) => $page
            ->component('projects/secrets')
            ->has('secrets', 1)
            ->where('secrets.0.name', 'STRIPE_KEY')
            ->where('secrets.0.updated_by', $owner->name)
            ->missing('secrets.0.value'));

        $this->assertStringNotContainsString('the-first-value', $response->getContent());
    }

    public function test_setting_a_name_again_replaces_its_value(): void
    {
        $owner = $this->member(ProjectRole::Owner);
        $maintainer = $this->member(ProjectRole::Maintainer);

        $this->actingAs($owner)->post('/projects/shop/secrets', ['name' => 'STRIPE_KEY', 'value' => 'first']);
        $this->actingAs($maintainer)->post('/projects/shop/secrets', ['name' => 'STRIPE_KEY', 'value' => "second\nline"]);

        $secret = Secret::sole();
        $this->assertSame("second\nline", $secret->value);
        $this->assertSame($maintainer->id, $secret->updated_by);
    }

    public function test_names_are_checked(): void
    {
        $owner = $this->member(ProjectRole::Owner);

        foreach (['lower', '1ST', 'WITH-DASH', 'HUB_TOKEN', 'DOCKER_HOST', 'PATH', 'CI', ''] as $name) {
            $this->actingAs($owner)->post('/projects/shop/secrets', ['name' => $name, 'value' => 'x'])->assertSessionHasErrors('name');
        }

        $this->actingAs($owner)->post('/projects/shop/secrets', ['name' => 'OK_1', 'value' => ''])->assertSessionHasErrors('value');
        $this->assertSame(0, Secret::count());
    }

    public function test_a_secret_is_deleted_only_from_its_own_project(): void
    {
        $owner = $this->member(ProjectRole::Owner);
        $this->actingAs($owner)->post('/projects/shop/secrets', ['name' => 'STRIPE_KEY', 'value' => 'x']);
        $secret = Secret::sole();

        $other = Project::factory()->create(['slug' => 'other']);
        $other->addMember($owner, ProjectRole::Owner);

        $this->actingAs($owner)->delete('/projects/other/secrets/'.$secret->id)->assertNotFound();
        $this->actingAs($this->member(ProjectRole::Developer))->delete('/projects/shop/secrets/'.$secret->id)->assertForbidden();
        $this->assertSame(1, Secret::count());

        $this->actingAs($owner)->delete('/projects/shop/secrets/'.$secret->id)->assertRedirect();
        $this->assertSame(0, Secret::count());
    }

    public function test_a_repository_cannot_take_the_name_of_the_secrets_page(): void
    {
        $this->actingAs($this->member(ProjectRole::Owner))->post('/projects/shop/repositories', ['name' => 'secrets'])->assertSessionHasErrors('slug');
    }
}
