<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Payroll;
use App\Models\ThirteenthMonthRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThirteenthMonthRun>
 */
class ThirteenthMonthRunFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'year' => 2026,
            'employee_group' => Payroll::GROUP_REGULAR,
            'pay_date' => '2026-12-15',
            'status' => Payroll::STATUS_DRAFT,
            'created_by' => User::factory(),
            'finalized_by' => null,
            'finalized_at' => null,
        ];
    }

    public function finalized(): static
    {
        return $this->state(fn (): array => ['status' => Payroll::STATUS_FINALIZED, 'finalized_at' => now()]);
    }
}
