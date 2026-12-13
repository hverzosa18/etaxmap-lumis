<?php

namespace Database\Factories;

use App\Domain\Parcels\FakeNames;
use App\Models\Owner;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Owner> */
class OwnerFactory extends Factory
{
    public function definition(): array
    {
        return [
            'kind' => 'individual',
            'name' => FakeNames::person(),
            'tin' => null,
            'address' => FakeNames::address(),
            'contact_number' => '09'.fake()->numerify('#########'),
        ];
    }

    public function company(): static
    {
        return $this->state(fn () => ['kind' => 'company', 'name' => FakeNames::company()]);
    }
}
