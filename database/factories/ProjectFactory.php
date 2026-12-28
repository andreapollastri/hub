<?php

namespace Database\Factories;

use App\Enums\ProjectStack;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    public function definition(): array
    {
        $name = ucfirst(fake()->unique()->words(2, true));

        return [
            'name' => $name,
            'slug' => Project::uniqueSlug($name),
            'description' => fake()->sentence(6),
            'stack' => ProjectStack::Laravel,
        ];
    }
}
