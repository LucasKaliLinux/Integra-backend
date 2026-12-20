<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Deputado>
 */
class DeputadoFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'titulo_eleitoral' => fake()->unique()->numerify('############'),
            'nome' => fake()->name(),
            'ativo' => true,
        ];
    }
}
