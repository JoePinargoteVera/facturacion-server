<?php

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    protected $model = Company::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'trade_name' => fake()->companySuffix(),
            'ruc' => fake()->unique()->numerify('179##########'),
            'email' => fake()->unique()->companyEmail(),
            'phone' => fake()->numerify('09########'),
            'address' => fake()->address(),
            'environment' => 'test',
            'allow_credit_sales' => false,
            'active' => true,
        ];
    }
}
