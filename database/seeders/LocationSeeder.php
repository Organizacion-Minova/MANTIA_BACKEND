<?php

namespace Database\Seeders;

use App\Models\Location;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class LocationSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Location::firstOrCreate(
            ['name' => 'Almacén Central'],
            [
                'description' => 'Ubicación principal de almacenamiento de herramientas y equipos.',
                'status' => 'active',
                'location_category_id' => 1,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Taller de Reparación'],
            [
                'description' => 'Ubicación para la reparación y mantenimiento de herramientas y equipos.',
                'status' => 'active',
                'location_category_id' => 2,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Salón de Compresores'],
            [
                'description' => 'Ubicación donde están ubicados los compresores.',
                'status' => 'active',
                'location_category_id' => 2,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Túnel 1'],
            [
                'description' => 'Ubicación del Túnel 1.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Túnel 2'],
            [
                'description' => 'Ubicación del Túnel 2.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Túnel 3'],
            [
                'description' => 'Ubicación del Túnel 3.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Cruzada de galería 1'],
            [
                'description' => 'Ubicación de Cruzada de galería 1.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Galería 2 centro'],
            [
                'description' => 'Ubicación de Galería 2 centro.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Galería 2 norte'],
            [
                'description' => 'Ubicación de Galería 2 norte.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Galería 2 sur'],
            [
                'description' => 'Ubicación de Galería 2 sur.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Transversal norte'],
            [
                'description' => 'Ubicación de Transversal norte.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Transversal sur'],
            [
                'description' => 'Ubicación de Transversal sur.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Galería 3 centro'],
            [
                'description' => 'Ubicación de Galería 3 centro.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Galería 3 sur'],
            [
                'description' => 'Ubicación de Galería 3 sur.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Galería 3 norte'],
            [
                'description' => 'Ubicación de Galería 3 norte.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Cruzada de galería 33'],
            [
                'description' => 'Ubicación de Cruzada de galería 33.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Diagonal norte'],
            [
                'description' => 'Ubicación de Diagonal norte.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Diagonal sur'],
            [
                'description' => 'Ubicación de Diagonal sur.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Galería 4'],
            [
                'description' => 'Ubicación de Galería 4.',
                'status' => 'active',
                'location_category_id' => 3,
            ]
        );
        Location::firstOrCreate(
            ['name' => 'Patio mina'],
            [
                'description' => 'Zona abierta de la mina.',
                'status' => 'active',
                'location_category_id' => 1,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Bodega auxiliar norte'],
            [
                'description' => 'Bodega secundaria temporal actualmente inactiva.',
                'status' => 'inactive',
                'location_category_id' => 1,
            ]
        );

        Location::firstOrCreate(
            ['name' => 'Área de acopio externa'],
            [
                'description' => 'Área externa de acopio temporal actualmente inactiva.',
                'status' => 'inactive',
                'location_category_id' => 2,
            ]
        );
    }
}
