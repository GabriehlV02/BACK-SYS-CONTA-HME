<?php

namespace Database\Factories;

use App\Models\Consultorio;
use App\Models\SucursalInventario;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Consultorio>
 */
class ConsultorioFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'codigo' => 'CON-'.fake()->unique()->bothify('????########'),
            'nombre' => 'Consultorio '.fake()->unique()->numerify('####'),
            'sucursal_id' => SucursalInventario::factory(), 'ubicacion' => 'Planta baja', 'activo' => true,
        ];
    }
}
