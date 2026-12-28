<?php

namespace Tests\Feature;

use App\Enums\ProjectRole;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_sent_to_the_login_page(): void
    {
        $this->get('/projects')->assertRedirect('/login');
    }

    public function test_creating_a_project_makes_the_user_its_owner(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post('/projects', ['name' => 'Shop Platform', 'description' => 'Storefront API', 'stack' => 'laravel'])
            ->assertRedirect('/projects/shop-platform');

        $project = Project::firstWhere('slug', 'shop-platform');

        $this->assertSame(ProjectRole::Owner, $project->roleOf($user));
    }

    public function test_projects_with_the_same_name_get_different_addresses(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/projects', ['name' => 'Tools', 'stack' => 'other'])->assertRedirect('/projects/tools');
        $this->actingAs($user)->post('/projects', ['name' => 'Tools', 'stack' => 'other'])->assertRedirect('/projects/tools-2');
    }

    public function test_a_project_needs_a_name_and_a_known_stack(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/projects', ['name' => '', 'stack' => 'cobol'])
            ->assertSessionHasErrors(['name', 'stack']);
    }

    public function test_the_list_shows_only_projects_the_user_belongs_to(): void
    {
        $user = User::factory()->create();
        $mine = Project::factory()->create(['name' => 'Mine', 'slug' => 'mine']);
        $mine->addMember($user, ProjectRole::Developer);
        Project::factory()->create(['name' => 'Theirs', 'slug' => 'theirs']);

        $this->actingAs($user)->get('/projects')->assertInertia(fn (Assert $page) => $page
            ->component('projects/index')
            ->has('projects', 1)
            ->where('projects.0.slug', 'mine')
            ->where('projects.0.role', 'Developer'));
    }

    public function test_people_outside_a_project_get_a_404(): void
    {
        $project = Project::factory()->create();

        $this->actingAs(User::factory()->create())->get('/projects/'.$project->slug)->assertNotFound();
    }

    public function test_members_see_the_project_with_their_rights(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();
        $project->addMember($user, ProjectRole::Reporter);

        $this->actingAs($user)->get('/projects/'.$project->slug)->assertInertia(fn (Assert $page) => $page
            ->component('projects/show')
            ->where('project.slug', $project->slug)
            ->has('members', 1)
            ->where('can.manage', false)
            ->where('can.write', false));
    }
}
