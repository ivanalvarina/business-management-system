<?php

namespace Database\Factories;

use App\Models\ApprovalWorkflow;
use App\Models\ApprovalWorkflowStep;
use Illuminate\Database\Eloquent\Factories\Factory;
use Spatie\Permission\Models\Role;

/**
 * @extends Factory<ApprovalWorkflowStep>
 */
class ApprovalWorkflowStepFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'approval_workflow_id' => ApprovalWorkflow::factory(),
            'sequence' => 1,
            'name' => fake()->jobTitle(),
            'role_id' => fn (): int => Role::findOrCreate(fake()->unique()->jobTitle(), 'web')->id,
        ];
    }
}
