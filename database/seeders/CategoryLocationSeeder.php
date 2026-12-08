<?php

namespace Database\Seeders;

use App\Models\LocationCategory;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;


class CategoryLocationSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $categories = [
            [
                'name' => 'Almacén',
                'description' => 'Ubicación de almacenamiento de herramientas y equipos.',
                'status' => 'active',
            ],
            [
                'name' => 'Taller',
                'description' => 'Ubicación de reparación y mantenimiento de herramientas y equipos.',
                'status' => 'active',
            ],
            [
                'name' => 'Mina',
                'description' => 'Ubicación de la mina didáctica del SENA Centro Minero.',
                'status' => 'active',
            ],
            [
                'name' => 'Depósito temporal',
                'description' => 'Categoría para zonas de resguardo provisional actualmente inactivas.',
                'status' => 'inactive',
            ],
            [
                'name' => 'Área externa',
                'description' => 'Categoría para espacios exteriores inactivos de apoyo logístico.',
                'status' => 'inactive',
            ],
        ];

        foreach ($categories as $category) {
            LocationCategory::firstOrCreate(
                ['name' => $category['name']],
                [
                    'description' => $category['description'],
                    'status' => $category['status'],
                ]
            );
        }
    }
}
