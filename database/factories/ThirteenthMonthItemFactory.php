<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\ThirteenthMonthItem;
use App\Models\ThirteenthMonthRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThirteenthMonthItem>
 */
class ThirteenthMonthItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thirteenth_month_run_id' => ThirteenthMonthRun::factory(),
            'employee_id' => Employee::factory(),
            'employee_number' => fake()->unique()->bothify('EMP-####'),
            'employee_name' => fake()->name(),
            'department' => 'Operations',
            'job_title' => 'Staff',
            'employment_type' => Employee::EMPLOYMENT_REGULAR,
            'amount' => 0,
            'remarks' => null,
        ];
    }
}
