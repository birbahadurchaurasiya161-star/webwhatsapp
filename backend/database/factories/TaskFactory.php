<?php

namespace Database\Factories;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Task> */
class TaskFactory extends Factory
{
    protected $model = Task::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'title' => ucfirst(fake()->words(3, true)),
            'description' => fake()->optional()->sentence(),
            'priority' => TaskPriority::Medium,
            'status' => TaskStatus::Pending,
            'due_at' => null,
        ];
    }
}
